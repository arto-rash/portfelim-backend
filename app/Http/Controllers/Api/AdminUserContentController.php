<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AnalyticsEvent;
use App\Models\Classroom;
use App\Models\Document;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Lesson;
use App\Models\Material;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\RosterStudent;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Support\LocalTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The rest of the admin user page: everything the user has made, their
 * public profile's own fields, and "log in as this user".
 *
 * Every teacher endpoint is scoped to the signed-in user, so admin reads go
 * through these queries instead — and for editing the content itself, the
 * admin signs in as the user (impersonate) and uses the real editors.
 */
class AdminUserContentController extends Controller
{
    /** How long a "log in as" session lasts before the admin is sent back. */
    private const IMPERSONATION_HOURS = 2;

    public function content(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);
        $user = User::findOrFail($id);
        $at = fn ($date) => $date?->toIso8601String();

        // Variants of one exam share a group: one row per exam, its variants inside.
        $exams = QuestionSet::where('user_id', $user->id)
            ->withCount('questions')
            ->orderByDesc('created_at')
            ->orderBy('variant_number')
            ->get()
            ->groupBy(fn (QuestionSet $set) => $set->group_id ?? "set-{$set->id}")
            ->map(function ($variants) use ($at) {
                $first = $variants->sortBy('variant_number')->first();

                return [
                    'title' => $first->title,
                    'subject' => $first->subject,
                    'grade' => $first->grade,
                    'purpose' => $first->purpose,
                    'instructions' => $first->instructions,
                    'created_at' => $at($variants->min('created_at')),
                    'variants' => $variants->sortBy('variant_number')->map(fn (QuestionSet $set) => [
                        'id' => $set->id,
                        'variant_number' => $set->variant_number,
                        'status' => $set->status,
                        'questions' => $set->questions_count,
                        'credits_spent' => $set->credits_spent,
                        'refine_instruction' => $set->refine_instruction,
                        'updated_at' => $at($set->updated_at),
                    ])->values(),
                ];
            })
            ->values();

        $visits = AnalyticsEvent::query()
            ->where('user_id', $user->id)
            ->where('event', 'pageview')
            ->selectRaw('session_id, min(occurred_at) as started_at, count(*) as views')
            ->groupBy('session_id')
            ->orderByDesc('started_at')
            ->limit(20)
            ->get();
        $firstViews = AnalyticsEvent::whereIn('id', AnalyticsEvent::query()
            ->whereIn('session_id', $visits->pluck('session_id'))
            ->where('event', 'pageview')
            ->selectRaw('min(id)')
            ->groupBy('session_id')
            ->toBase())
            ->get()
            ->keyBy('session_id');

        return response()->json([
            'exams' => $exams,
            'materials' => Material::where('user_id', $user->id)->latest()->get()
                ->map(fn (Material $m) => [
                    'id' => $m->id, 'title' => $m->title, 'kind' => $m->kind, 'status' => $m->status,
                    'created_at' => $at($m->created_at), 'updated_at' => $at($m->updated_at),
                ])->values(),
            'quizzes' => Quiz::where('user_id', $user->id)->with('classroom:id,name')->withCount('submissions')->latest()->get()
                ->map(fn (Quiz $q) => [
                    'id' => $q->id, 'title' => $q->title, 'kind' => $q->kind, 'classroom' => $q->classroom?->name,
                    'is_open' => (bool) $q->is_open, 'opens_at' => $at($q->opens_at), 'expires_at' => $at($q->expires_at),
                    'submissions' => $q->submissions_count, 'created_at' => $at($q->created_at),
                ])->values(),
            'classrooms' => Classroom::where('user_id', $user->id)->withCount('students')->latest()->get()
                ->map(fn (Classroom $c) => [
                    'id' => $c->id, 'name' => $c->name, 'subject' => $c->subject,
                    'students' => $c->students_count, 'created_at' => $at($c->created_at),
                ])->values(),
            'roster' => RosterStudent::where('user_id', $user->id)->latest()->get()
                ->map(fn (RosterStudent $s) => [
                    'id' => $s->id, 'name' => $s->name, 'email' => $s->email, 'phone' => $s->phone,
                    'created_at' => $at($s->created_at),
                ])->values(),
            'lessons' => Lesson::where('user_id', $user->id)->with('student:id,name')->orderByDesc('starts_at')->limit(50)->get()
                ->map(fn (Lesson $l) => [
                    'id' => $l->id, 'title' => $l->title, 'student' => $l->student?->name,
                    'starts_at' => $at($l->starts_at), 'recurs_weekly' => (bool) $l->recurs_weekly,
                ])->values(),
            'documents' => Document::where('user_id', $user->id)->latest()->get()
                ->map(fn (Document $d) => [
                    'id' => $d->id, 'title' => $d->title, 'kind' => $d->kind, 'original_name' => $d->original_name,
                    'size' => $d->size, 'created_at' => $at($d->created_at),
                ])->values(),
            'job_applications' => JobApplication::where('user_id', $user->id)->with('jobPost:id,title')->latest()->get()
                ->map(fn (JobApplication $a) => [
                    'id' => $a->id, 'job' => $a->jobPost?->title, 'status' => $a->status, 'created_at' => $at($a->created_at),
                ])->values(),
            'job_posts' => JobPost::where('user_id', $user->id)->withCount('applications')->latest()->get()
                ->map(fn (JobPost $p) => [
                    'id' => $p->id, 'title' => $p->title, 'status' => $p->status,
                    'applications' => $p->applications_count, 'created_at' => $at($p->created_at),
                ])->values(),
            // Never the token itself — only that a session exists and when it was used.
            'sessions' => $user->tokens()->latest()->get()
                ->map(fn (PersonalAccessToken $t) => [
                    'id' => $t->id,
                    'impersonation' => str_starts_with($t->name, User::IMPERSONATION_TOKEN),
                    'created_at' => $at($t->created_at),
                    'last_used_at' => $at($t->last_used_at),
                    'expires_at' => $at($t->expires_at),
                ])->values(),
            'visits' => $visits->map(function ($visit) use ($firstViews) {
                $first = $firstViews->get($visit->session_id);

                return [
                    'started_at' => $first?->occurred_at->toIso8601String(),
                    'site' => $first?->site,
                    'landing' => $first?->path,
                    'views' => (int) $visit->views,
                    'utm_source' => $first?->utm_source,
                    'utm_medium' => $first?->utm_medium,
                    'referrer' => $first?->referrer_host,
                    'device' => $first?->device,
                    'city' => $first?->city,
                ];
            })->values(),
        ]);
    }

    /**
     * The public profile's own fields. Subjects, rates, photo, CV and the
     * rest are edited in the real profile editor, via "log in as".
     */
    public function updateTeacherProfile(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);
        $user = User::findOrFail($id);
        $profile = $user->teacherProfile()->firstOrCreate([], ['slug' => TeacherProfile::generateSlug($user)]);

        $phone = function (string $attribute, mixed $value, callable $fail) {
            $digits = strlen(preg_replace('/\D/', '', (string) $value));
            if ($digits < 8 || $digits > 15) {
                $fail(trans('profile.phone_incomplete'));
            }
        };

        $data = $request->validate([
            'slug' => ['sometimes', 'string', 'max:80', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('teacher_profiles', 'slug')->ignore($profile->id)],
            'headline' => ['sometimes', 'nullable', 'string', 'max:255'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'city' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', config('teaching.cities', []))],
            'district' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_public' => ['sometimes', 'boolean'],
            'premium_until' => ['sometimes', 'nullable', 'date'],
            'listing_until' => ['sometimes', 'nullable', 'date'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40', $phone],
            'whatsapp' => ['sometimes', 'nullable', 'string', 'max:40', $phone],
            'telegram' => ['sometimes', 'nullable', 'string', 'max:80'],
            'contact_email' => ['sometimes', 'nullable', 'email:rfc,filter', 'max:255'],
            'instagram' => ['sometimes', 'nullable', 'string', 'max:120'],
            'facebook' => ['sometimes', 'nullable', 'string', 'max:200'],
            'linkedin' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        // A picked date means "through that day" in Baku, not UTC midnight
        // (04:00 Baku, which would end premium the morning of the day shown).
        foreach (['premium_until', 'listing_until'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = LocalTime::until($data[$key]);
            }
        }

        // Same publish guard as the teacher's own editor: an admin can show a
        // profile, but not an empty one. Throwing inside rolls the save back.
        DB::transaction(function () use ($profile, $data) {
            $profile->forceFill($data)->save();
            $profile->load(['rates', 'subjectRows', 'gradeRows', 'languageRows', 'daypartRows']);

            if ($profile->is_public && ($errors = $profile->publishErrors()) !== []) {
                throw ValidationException::withMessages($errors);
            }
        });

        return app(AdminController::class)->showUser($request, $user->id);
    }

    /**
     * A short-lived session as this user, for seeing and fixing exactly what
     * they see. Named so the app can show a banner, and so nothing the admin
     * does in it counts as the user's activity (last seen, analytics).
     */
    public function impersonate(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);
        $user = User::findOrFail($id);

        abort_if($user->is_admin, 403, 'Admins cannot be impersonated.');
        abort_if($user->isDeactivated(), 422, 'The account is deactivated.');

        $admin = $request->user();
        $token = $user->createToken(
            User::IMPERSONATION_TOKEN.$admin->id,
            ['*'],
            now()->addHours(self::IMPERSONATION_HOURS),
        );

        Log::info('admin impersonation started', ['admin_id' => $admin->id, 'user_id' => $user->id]);

        return response()->json(['token' => $token->plainTextToken]);
    }

    /** End a "log in as" session: its token is deleted, the admin's own is untouched. */
    public function stopImpersonation(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && str_starts_with($token->name, User::IMPERSONATION_TOKEN), 422, 'Not an impersonation session.');

        $token->delete();

        return response()->json(['message' => 'Stopped.']);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_admin, 403, 'Admins only.');
    }
}
