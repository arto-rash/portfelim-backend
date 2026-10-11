<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomSubject;
use App\Models\TeacherProfile;
use App\Services\FoundingMembers;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public teacher directory + profile pages. No auth middleware — but a bearer
 * token, when present, lets an owner preview their unpublished profile.
 *
 * Contact details are deliberately absent from every payload here except
 * `contact()`, which is rate limited. That split is the whole point: the
 * numbers must not appear in server-rendered HTML that crawlers and scrapers
 * read, so the page ships booleans and the visitor clicks to reveal.
 */
class PublicTeacherController extends Controller
{
    private const PER_PAGE_DEFAULT = 12;

    private const PER_PAGE_MAX = 48;

    public function index(Request $request): JsonResponse
    {
        $filters = $this->validateFilters($request);

        $query = TeacherProfile::query()
            ->where('is_public', true)
            // A suspended teacher leaves the directory even though their
            // profile row still says published: deactivation is meant to be
            // undone, so it hides rather than rewrites their settings.
            ->whereNull('users.deactivated_at')
            ->whereNull('users.deletion_requested_at')
            ->join('users', 'users.id', '=', 'teacher_profiles.user_id')
            ->select('teacher_profiles.*', 'users.name')
            ->with(['rates', 'subjectRows', 'gradeRows', 'languageRows', 'daypartRows', 'programRows']);

        $this->applyFilters($query, $filters);
        $this->applySort($query, $filters['sort'] ?? null);

        $page = $query->paginate($filters['per_page'] ?? self::PER_PAGE_DEFAULT)
            ->appends($request->query());

        $page->getCollection()->transform(fn (TeacherProfile $p) => $this->card($p));

        return response()->json($page);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $profile = $this->visibleProfile($slug);
        $profile->load([
            'user:id,name,school', 'certificates', 'experiences', 'rates',
            'subjectRows', 'gradeRows', 'languageRows', 'daypartRows', 'programRows',
        ]);

        return response()->json([
            'slug' => $profile->slug,
            'name' => $profile->user->name,
            'school' => $profile->user->school,
            'headline' => $profile->headline,
            'bio' => $profile->bio,
            'subjects' => $profile->subjectSlugs(),
            'grades' => $profile->gradeSlugs(),
            'languages' => $profile->languageSlugs(),
            'dayparts' => $profile->daypartSlugs(),
            'programs' => $profile->programSlugs(),
            'city' => $profile->city,
            'district' => $profile->district,
            'rates' => $profile->rates->map(fn ($r) => [
                'mode' => $r->mode,
                'unit' => $r->unit,
                'price_azn' => (string) $r->price_azn,
                'duration_minutes' => $r->duration_minutes,
                'lessons_per_month' => $r->lessons_per_month,
                'hourly_azn' => (string) $r->hourly_azn,
            ])->values(),
            // Also sent flat, matching the directory card: consumers treat the
            // profile as a superset of the card, so omitting this silently
            // handed them an undefined array.
            'modes' => $profile->rates->pluck('mode')->all(),
            'min_price_azn' => $profile->minPrice(),
            'is_public' => $profile->is_public,
            'is_premium' => $profile->isPremium(),
            'has_avatar' => (bool) $profile->avatar_path,
            'has_cv' => (bool) $profile->cv_path,
            'cv_original_name' => $profile->cv_original_name,
            // Which channels exist — never their values. See contact() below.
            ...$profile->contactFlags(),
            'certificates' => $profile->certificates->map(fn ($c) => [
                'id' => $c->id,
                'title' => $c->title,
                'issuer' => $c->issuer,
                'issued_on' => $c->issued_on?->toDateString(),
                'has_file' => (bool) $c->file_path,
            ]),
            'experiences' => $profile->experiences,
        ]);
    }

    /**
     * The reveal. Rate limited in routes/api.php — this is the one endpoint a
     * scraper would walk to harvest every teacher's phone number.
     */
    public function contact(string $slug): JsonResponse
    {
        $profile = $this->visibleProfile($slug);

        $contacts = [];
        foreach (TeacherProfile::CONTACT_FIELDS as $field) {
            if (filled($profile->{$field})) {
                $contacts[$field] = $profile->{$field};
            }
        }

        return response()->json(['contacts' => $contacts])
            // Never let a shared cache hold a phone number.
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * The founding-teacher counter for the landing banner: how many of the
     * Teachers' Day spots are left. Cached briefly; it only moves when a
     * teacher publishes.
     */
    public function foundingSpots(): JsonResponse
    {
        return response()->json(
            Cache::remember('founding:spots', 60, fn () => FoundingMembers::spots()),
        );
    }

    /** Published slugs for the marketing site's sitemap.xml. */
    public function sitemap(): JsonResponse
    {
        $rows = TeacherProfile::query()
            ->where('is_public', true)
            ->whereHas('user', fn ($u) => $u->whereNull('deactivated_at')->whereNull('deletion_requested_at'))
            ->orderBy('slug')
            ->get(['slug', 'updated_at'])
            ->map(fn (TeacherProfile $p) => [
                'slug' => $p->slug,
                'updated_at' => $p->updated_at?->toAtomString(),
            ]);

        return response()->json(['teachers' => $rows])
            ->header('Cache-Control', 'public, max-age=900');
    }

    public function avatar(string $slug): StreamedResponse
    {
        // Avatars skip the is_public check: <img> tags can't send a bearer
        // token, so an owner previewing an unpublished profile needs this.
        $profile = TeacherProfile::where('slug', $slug)->firstOrFail();

        abort_unless($profile->avatar_path && Storage::disk('local')->exists($profile->avatar_path), 404);

        return Storage::disk('local')->response($profile->avatar_path);
    }

    public function cv(string $slug): StreamedResponse
    {
        $profile = $this->visibleProfile($slug);

        abort_unless($profile->cv_path && Storage::disk('local')->exists($profile->cv_path), 404);

        return Storage::disk('local')->response($profile->cv_path, $profile->cv_original_name);
    }

    public function certificateFile(string $slug, int $certificate): StreamedResponse
    {
        $profile = $this->visibleProfile($slug);
        $cert = $profile->certificates()->findOrFail($certificate);

        abort_unless($cert->file_path && Storage::disk('local')->exists($cert->file_path), 404);

        return Storage::disk('local')->response($cert->file_path, $cert->original_name);
    }

    // ---------------------------------------------------------------- filters

    private function validateFilters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            // Teacher-added subjects are filterable too, so the allowed set is
            // both vocabularies — otherwise adding a subject would create a
            // profile nobody could filter down to.
            'subject' => ['nullable', 'string', 'in:'.implode(',', [
                ...config('teaching.subjects', []),
                ...CustomSubject::pluck('slug')->all(),
            ])],
            'grade' => ['nullable', 'string', 'in:'.implode(',', config('teaching.grades', []))],
            'language' => ['nullable', 'string', 'in:'.implode(',', config('teaching.languages', []))],
            'daypart' => ['nullable', 'string', 'in:'.implode(',', config('teaching.dayparts', []))],
            'program' => ['nullable', 'string', 'in:'.implode(',', array_merge(...array_values(config('teaching.program_groups', []))))],
            'city' => ['nullable', 'string', 'in:'.implode(',', config('teaching.cities', []))],
            'district' => ['nullable', 'string'],
            'mode' => ['nullable', 'string', 'in:'.implode(',', config('teaching.modes', []))],
            'price_min' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'price_max' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'premium' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'in:premium,price_asc,price_desc,recent'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::PER_PAGE_MAX],
        ]);
    }

    private function applyFilters(Builder $query, array $f): void
    {
        if (filled($f['q'] ?? null)) {
            $like = '%'.mb_strtolower(trim($f['q'])).'%';
            $query->where(function ($w) use ($like) {
                $w->whereRaw('lower(users.name) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(teacher_profiles.headline, ?)) like ?', ['', $like])
                    ->orWhereRaw('lower(coalesce(teacher_profiles.bio, ?)) like ?', ['', $like]);
            });
        }

        // Indexed existence checks against the pivots — exact, unlike the old
        // LIKE against a JSON blob, which also matched the punctuation.
        if (filled($f['subject'] ?? null)) {
            $query->whereHas('subjectRows', fn (BuilderContract $w) => $w->where('subject', $f['subject']));
        }

        if (filled($f['grade'] ?? null)) {
            $query->whereHas('gradeRows', fn (BuilderContract $w) => $w->where('grade', $f['grade']));
        }

        if (filled($f['language'] ?? null)) {
            $query->whereHas('languageRows', fn (BuilderContract $w) => $w->where('language', $f['language']));
        }

        // A teacher who stated no dayparts is not excluded by mistake — they
        // simply have no rows, so they fall out of a daypart-filtered view.
        // That is the intended reading: the filter asks "who says they are free
        // then", and silence is not a yes.
        if (filled($f['daypart'] ?? null)) {
            $query->whereHas('daypartRows', fn (BuilderContract $w) => $w->where('daypart', $f['daypart']));
        }

        if (filled($f['program'] ?? null)) {
            $query->whereHas('programRows', fn (BuilderContract $w) => $w->where('program', $f['program']));
        }

        if (filled($f['city'] ?? null)) {
            $query->where('teacher_profiles.city', $f['city']);
        }

        // District is only meaningful within its city, so it's validated
        // against that city's list rather than a global one.
        if (filled($f['district'] ?? null) && filled($f['city'] ?? null)) {
            $allowed = config('teaching.districts.'.$f['city'], []);
            if (in_array($f['district'], $allowed, true)) {
                $query->where('teacher_profiles.district', $f['district']);
            }
        }

        if (filled($f['mode'] ?? null)) {
            $query->whereHas('rates', fn (BuilderContract $w) => $w->where('mode', $f['mode']));
        }

        // Price bounds apply to *any* rate the teacher offers: a teacher whose
        // online lesson is within budget is a match even if home visits aren't.
        // Compared on the hourly equivalent, so an abonement and an hourly
        // rate answer the same question — what does an hour with this teacher
        // cost — instead of comparing raw numbers in different units.
        if (filled($f['price_min'] ?? null)) {
            $query->whereHas('rates', fn (BuilderContract $w) => $w->where('hourly_azn', '>=', $f['price_min']));
        }

        if (filled($f['price_max'] ?? null)) {
            $query->whereHas('rates', fn (BuilderContract $w) => $w->where('hourly_azn', '<=', $f['price_max']));
        }

        if (! empty($f['premium'])) {
            $query->where('teacher_profiles.premium_until', '>', now());
        }
    }

    private function applySort(Builder $query, ?string $sort): void
    {
        // Correlated sub-selects give one scalar per profile to order by.
        // COALESCE rather than "NULLS LAST": that syntax is Postgres-flavoured
        // and the test suite runs on sqlite. The sentinels push rate-less
        // profiles to the end of both directions.
        $min = '(select min(hourly_azn) from teacher_rates where teacher_rates.teacher_profile_id = teacher_profiles.id)';
        $max = '(select max(hourly_azn) from teacher_rates where teacher_rates.teacher_profile_id = teacher_profiles.id)';

        match ($sort) {
            'price_asc' => $query->orderByRaw("coalesce({$min}, 1000000) asc"),
            'price_desc' => $query->orderByRaw("coalesce({$max}, -1) desc"),
            'recent' => $query->latest('teacher_profiles.updated_at'),
            // Default: paid placement first, then recency.
            default => $query
                ->orderByRaw('CASE WHEN teacher_profiles.premium_until > ? THEN 0 ELSE 1 END', [now()])
                ->latest('teacher_profiles.updated_at'),
        };
    }

    private function card(TeacherProfile $p): array
    {
        return [
            'slug' => $p->slug,
            'name' => $p->name,
            'headline' => $p->headline,
            'subjects' => $p->subjectRows->pluck('subject')->all(),
            'grades' => TeacherProfile::sortedGrades($p->gradeRows->pluck('grade')->all()),
            'languages' => $p->languageRows->pluck('language')->all(),
            'dayparts' => $p->daypartRows->pluck('daypart')->all(),
            'programs' => $p->programRows->pluck('program')->all(),
            'city' => $p->city,
            'district' => $p->district,
            'modes' => $p->rates->pluck('mode')->all(),
            // Each mode with its own price, so the card can show what a lesson
            // actually costs rather than a single "from" figure that is only
            // true for the cheapest way of booking. Ordered by price, which is
            // how `rates` is defined on the model.
            'rates' => $p->rates->map(fn ($r) => [
                'mode' => $r->mode,
                'unit' => $r->unit,
                'price_azn' => (string) $r->price_azn,
                'duration_minutes' => $r->duration_minutes,
                'lessons_per_month' => $r->lessons_per_month,
                'hourly_azn' => (string) $r->hourly_azn,
            ])->all(),
            'min_price_azn' => $p->minPrice(),
            'has_avatar' => (bool) $p->avatar_path,
            'is_premium' => $p->isPremium(),
        ];
    }

    /** Profile by slug — 404 unless published or viewed by its owner. */
    private function visibleProfile(string $slug): TeacherProfile
    {
        $profile = TeacherProfile::where('slug', $slug)->firstOrFail();

        $owner = auth('sanctum')->user();
        $suspended = $profile->user?->isDeactivated() ?? false;

        abort_unless(
            (! $suspended && $profile->is_public) || $owner?->id === $profile->user_id,
            404,
        );

        return $profile;
    }
}
