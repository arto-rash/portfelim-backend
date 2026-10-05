<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomSubject;
use App\Models\TeacherProfile;
use App\Models\TeacherRate;
use App\Models\User;
use App\Services\FoundingMembers;
use App\Services\ListingService;
use App\Support\AvatarImage;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A teacher managing their own public profile (routes under role:teacher).
 */
class TeacherProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->payload($this->profileFor($request)));
    }

    public function update(Request $request): JsonResponse
    {
        // Both vocabularies: the curated list plus whatever teachers have
        // already added, so an existing custom subject is picked like any other.
        $subjects = [...config('teaching.subjects', []), ...CustomSubject::pluck('slug')->all()];
        $grades = config('teaching.grades', []);
        $languages = config('teaching.languages', []);
        $dayparts = config('teaching.dayparts', []);
        $programs = array_merge(...array_values(config('teaching.program_groups', [])));
        $modes = config('teaching.modes', []);

        // E.164 puts the ceiling at 15 digits; 8 is below every national number
        // in the countries this serves, so anything shorter is unfinished.
        $phoneDigits = function (string $attribute, mixed $value, callable $fail) {
            $digits = strlen(preg_replace('/\D/', '', (string) $value));

            if ($digits < 8 || $digits > 15) {
                $fail(trans('profile.phone_incomplete'));
            }
        };

        $data = $request->validate([
            'headline' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string', 'max:5000'],
            'city' => ['nullable', 'string', 'in:'.implode(',', config('teaching.cities', []))],
            'district' => ['nullable', 'string'],
            'is_public' => ['sometimes', 'boolean'],

            'subjects' => ['sometimes', 'array', 'max:20'],
            'subjects.*' => ['string', 'in:'.implode(',', $subjects)],
            // Free text for a subject that does not exist yet. Capped hard:
            // this writes to a shared vocabulary every visitor then sees.
            'new_subjects' => ['sometimes', 'array', 'max:5'],
            'new_subjects.*' => ['string', 'min:2', 'max:60'],
            'grades' => ['sometimes', 'array', 'max:'.count($grades)],
            'grades.*' => ['string', 'in:'.implode(',', $grades)],
            'languages' => ['sometimes', 'array', 'max:'.count($languages)],
            'languages.*' => ['string', 'in:'.implode(',', $languages)],
            'dayparts' => ['sometimes', 'array', 'max:'.count($dayparts)],
            'dayparts.*' => ['string', 'in:'.implode(',', $dayparts)],
            'programs' => ['sometimes', 'array', 'max:'.count($programs)],
            'programs.*' => ['string', 'in:'.implode(',', $programs)],

            // A rate's presence is what puts that mode on offer, so the array
            // replaces the whole set rather than patching one entry.
            'rates' => ['sometimes', 'array', 'max:'.count($modes)],
            'rates.*.mode' => ['required', 'string', 'in:'.implode(',', $modes)],
            'rates.*.price_azn' => ['required', 'numeric', 'min:0', 'max:100000'],
            // The unit the teacher sells in. A lesson needs its length; an
            // abonement needs the length and how many lessons the month buys —
            // without those the hourly equivalent (everything comparisons run
            // on) cannot be derived.
            'rates.*.unit' => ['sometimes', 'string', 'in:'.implode(',', TeacherRate::UNITS)],
            'rates.*.duration_minutes' => ['required_if:rates.*.unit,lesson,month', 'nullable', 'integer', 'min:15', 'max:300'],
            'rates.*.lessons_per_month' => ['required_if:rates.*.unit,month', 'nullable', 'integer', 'min:1', 'max:60'],

            // Digit count, not a format: the client owns the per-country
            // grouping, and duplicating that table here would give two versions
            // of the truth to keep in step. This is the floor and ceiling no
            // real number falls outside — enough that a half-typed number or a
            // pasted sentence cannot reach the database through the API.
            'phone' => ['nullable', 'string', 'max:40', $phoneDigits],
            'whatsapp' => ['nullable', 'string', 'max:40', $phoneDigits],
            'telegram' => ['nullable', 'string', 'max:80'],
            'contact_email' => ['nullable', 'email:rfc,filter', 'max:255'],
            'instagram' => ['nullable', 'string', 'max:120'],
            'facebook' => ['nullable', 'string', 'max:200'],
            'linkedin' => ['nullable', 'string', 'max:200'],
        ]);

        $profile = $this->profileFor($request);
        $profile->fill(Arr::except($data, [
            'subjects', 'new_subjects', 'grades', 'languages', 'dayparts', 'programs', 'rates',
        ]));

        // A district only exists inside its city; clear it when the city
        // changes to one that doesn't have that district (or has none).
        $allowedDistricts = config('teaching.districts.'.$profile->city, []);
        if (blank($profile->city) || ! in_array($profile->district, $allowedDistricts, true)) {
            $profile->district = null;
        }

        // Persist the relations first so the publish guard below judges the
        // profile as it will actually be, not as it was.
        DB::transaction(function () use ($profile, $data) {
            $profile->save();

            if (array_key_exists('subjects', $data) || array_key_exists('new_subjects', $data)) {
                // Anything typed is created (or matched to an existing slug)
                // first, then merged in, so one save both adds the subject to
                // the vocabulary and attaches it to this teacher.
                $created = array_filter(array_map(
                    fn (string $label) => CustomSubject::slugFor($label, $profile->user_id),
                    $data['new_subjects'] ?? [],
                ));

                $this->syncSlugs(
                    $profile->subjectRows(),
                    'subject',
                    array_values(array_unique([...($data['subjects'] ?? []), ...$created])),
                );
            }
            if (array_key_exists('grades', $data)) {
                $this->syncSlugs($profile->gradeRows(), 'grade', $data['grades']);
            }
            if (array_key_exists('languages', $data)) {
                $this->syncSlugs($profile->languageRows(), 'language', $data['languages']);
            }
            if (array_key_exists('dayparts', $data)) {
                $this->syncSlugs($profile->daypartRows(), 'daypart', $data['dayparts']);
            }
            if (array_key_exists('programs', $data)) {
                $this->syncSlugs($profile->programRows(), 'program', $data['programs']);
            }
            if (array_key_exists('rates', $data)) {
                $this->syncRates($profile, $data['rates']);
            }
        });

        $profile->load(['rates', 'subjectRows', 'gradeRows', 'languageRows', 'daypartRows']);

        if ($profile->is_public) {
            $this->assertPublishable($profile);

            // Free at launch, so publishing opens the listing window itself.
            // Once listing is paid this becomes a check, not a grant.
            if (! $profile->isListed()) {
                ListingService::activate($profile);
            }

            // The first teachers to publish become founding teachers (a no-op
            // for anyone who already is one, or once the spots are gone).
            FoundingMembers::claim($request->user());
        }

        return response()->json($this->payload($profile));
    }

    /**
     * A published profile has to be usable by someone looking for a teacher:
     * something to read, at least one subject and grade, a way to be contacted,
     * and a price for at least one mode of teaching. An in-person mode is
     * meaningless without a city.
     */
    private function assertPublishable(TeacherProfile $profile): void
    {
        $errors = [];

        if (blank($profile->headline) && blank($profile->bio)) {
            $errors['is_public'][] = trans('profile.publish_empty');
        }
        if (blank($profile->phone)) {
            $errors['phone'][] = trans('profile.publish_needs_phone');
        }
        if ($profile->subjectRows->isEmpty()) {
            $errors['subjects'][] = trans('profile.publish_needs_subject');
        }
        if ($profile->gradeRows->isEmpty()) {
            $errors['grades'][] = trans('profile.publish_needs_grade');
        }
        if ($profile->rates->isEmpty()) {
            $errors['rates'][] = trans('profile.publish_needs_rate');
        }

        $inPerson = array_intersect(
            $profile->rates->pluck('mode')->all(),
            config('teaching.in_person_modes', []),
        );
        if ($inPerson !== [] && blank($profile->city)) {
            $errors['city'][] = trans('profile.publish_needs_city');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Replace a pivot's whole slug set, ignoring duplicates in the input. */
    private function syncSlugs(HasMany $relation, string $column, array $slugs): void
    {
        $relation->delete();

        foreach (array_unique($slugs) as $slug) {
            $relation->create([$column => $slug]);
        }
    }

    /** Replace the rate set; last entry wins if a mode is sent twice. */
    private function syncRates(TeacherProfile $profile, array $rates): void
    {
        $profile->rates()->delete();

        $byMode = [];
        foreach ($rates as $rate) {
            $unit = $rate['unit'] ?? 'hour';
            $byMode[$rate['mode']] = [
                'mode' => $rate['mode'],
                'unit' => $unit,
                'price_azn' => $rate['price_azn'],
                // Fields that don't belong to the unit are dropped rather than
                // stored: a stale duration on an hourly rate would resurface
                // the moment the teacher switches units in the editor.
                'duration_minutes' => $unit === 'hour' ? null : ($rate['duration_minutes'] ?? null),
                'lessons_per_month' => $unit === 'month' ? ($rate['lessons_per_month'] ?? null) : null,
            ];
        }

        foreach ($byMode as $row) {
            $profile->rates()->create($row);
        }
    }

    /**
     * The owner's own view. Unlike the public payload this DOES include contact
     * values — it's their own data, behind auth, and they need to edit it.
     */
    private function payload(TeacherProfile $profile): array
    {
        $profile->load(['certificates', 'experiences', 'rates', 'subjectRows', 'gradeRows']);

        return [
            ...$profile->toArray(),
            // Read fresh: publishing may have claimed a number moments ago.
            'founding_member_no' => User::whereKey($profile->user_id)->value('founding_member_no'),
            'subjects' => $profile->subjectSlugs(),
            'grades' => $profile->gradeSlugs(),
            'languages' => $profile->languageSlugs(),
            'dayparts' => $profile->daypartSlugs(),
            'programs' => $profile->programSlugs(),
            'rates' => $profile->rates->map(fn ($r) => [
                'mode' => $r->mode,
                'unit' => $r->unit,
                'price_azn' => (string) $r->price_azn,
                'duration_minutes' => $r->duration_minutes,
                'lessons_per_month' => $r->lessons_per_month,
                'hourly_azn' => (string) $r->hourly_azn,
            ])->values(),
            'contacts' => collect(TeacherProfile::CONTACT_FIELDS)
                ->mapWithKeys(fn (string $f) => [$f => $profile->{$f}])
                ->all(),
            'listing' => [
                'is_free' => ListingService::isFree(),
                'price_azn' => (float) config('services.listing.price_azn', 0),
                'until' => $profile->listing_until?->toIso8601String(),
            ],
        ];
    }

    public function storeAvatar(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $profile = $this->profileFor($request);

        if ($profile->avatar_path) {
            Storage::disk('local')->delete($profile->avatar_path);
        }

        $path = 'profiles/'.$request->user()->id.'/'.Str::random(40).'.jpg';
        Storage::disk('local')->put($path, AvatarImage::normalize($request->file('file')->get()));

        $profile->avatar_path = $path;
        $profile->save();

        return response()->json($profile);
    }

    public function destroyAvatar(Request $request): JsonResponse
    {
        $profile = $this->profileFor($request);

        if ($profile->avatar_path) {
            Storage::disk('local')->delete($profile->avatar_path);
            $profile->avatar_path = null;
            $profile->save();
        }

        return response()->json($profile);
    }

    public function storeCv(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ]);

        $profile = $this->profileFor($request);

        if ($profile->cv_path) {
            Storage::disk('local')->delete($profile->cv_path);
        }

        $file = $request->file('file');
        $profile->cv_path = $file->store('profiles/'.$request->user()->id, 'local');
        $profile->cv_original_name = $file->getClientOriginalName();
        $profile->save();

        return response()->json($profile);
    }

    public function destroyCv(Request $request): JsonResponse
    {
        $profile = $this->profileFor($request);

        if ($profile->cv_path) {
            Storage::disk('local')->delete($profile->cv_path);
            $profile->cv_path = null;
            $profile->cv_original_name = null;
            $profile->save();
        }

        return response()->json($profile);
    }

    public function storeCertificate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'issuer' => ['nullable', 'string', 'max:255'],
            'issued_on' => ['nullable', 'date'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $profile = $this->profileFor($request);

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $data['file_path'] = $file->store('profiles/'.$request->user()->id, 'local');
            $data['original_name'] = $file->getClientOriginalName();
        }
        unset($data['file']);

        $certificate = $profile->certificates()->create($data);

        return response()->json($certificate, 201);
    }

    public function destroyCertificate(Request $request, int $id): JsonResponse
    {
        $certificate = $this->profileFor($request)->certificates()->findOrFail($id);

        if ($certificate->file_path) {
            Storage::disk('local')->delete($certificate->file_path);
        }
        $certificate->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    public function storeExperience(Request $request): JsonResponse
    {
        $experience = $this->profileFor($request)
            ->experiences()
            ->create($this->validateExperience($request));

        return response()->json($experience, 201);
    }

    public function updateExperience(Request $request, int $id): JsonResponse
    {
        $experience = $this->profileFor($request)->experiences()->findOrFail($id);
        $experience->update($this->validateExperience($request));

        return response()->json($experience);
    }

    public function destroyExperience(Request $request, int $id): JsonResponse
    {
        $this->profileFor($request)->experiences()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function validateExperience(Request $request): array
    {
        $data = $request->validate([
            'workplace' => ['required', 'string', 'max:255'],
            'position' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_current' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        // A current position has no end date.
        if (! empty($data['is_current'])) {
            $data['end_date'] = null;
        }

        return $data;
    }

    /** The teacher's profile, created (with a slug) on first access. */
    private function profileFor(Request $request): TeacherProfile
    {
        $user = $request->user();

        return TeacherProfile::firstOrCreate(
            ['user_id' => $user->id],
            ['slug' => TeacherProfile::generateSlug($user)],
        );
    }
}
