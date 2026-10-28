<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CreditTransaction;
use App\Models\Document;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Organization;
use App\Models\Purchase;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\AccountDeletion;
use App\Services\OrgPlanService;
use App\Services\ResourceExtractor;
use App\Support\ContentStats;
use App\Support\LocalTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class AdminController extends Controller
{
    public function stats(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json([
            'users' => User::count(),
            'sets' => QuestionSet::count(),
            'global_resources' => Document::where('is_global', true)->count(),
        ]);
    }

    /** Platform-wide overview powering the admin dashboard. */
    public function overview(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        // Own, test and friends' accounts don't count (users.exclude_from_stats).
        $counted = fn () => User::query()->where('exclude_from_stats', false);

        $byRole = $counted()
            ->selectRaw('role, count(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role');

        $premiumCount = TeacherProfile::where('premium_until', '>', now())->count();
        $price = (int) config('services.premium.price_azn', 5);

        return response()->json([
            'users' => [
                'total' => $counted()->count(),
                'teachers' => (int) ($byRole['teacher'] ?? 0),
                'staff' => (int) ($byRole['staff'] ?? 0),
                'students' => (int) ($byRole['student'] ?? 0),
                'admins' => User::where('is_admin', true)->count(),
                'new_this_week' => $counted()->where('created_at', '>=', now()->subDays(7))->count(),
            ],
            'orgs' => [
                'total' => Organization::count(),
                'active_plans' => Organization::where('plan_until', '>', now())->count(),
            ],
            // Exams are groups of variants; see ContentStats.
            'content' => ContentStats::for() + [
                'exams_7d' => ContentStats::examsSince(now()->subDays(7)),
                'quizzes' => Quiz::count(),
                'public_profiles' => TeacherProfile::where('is_public', true)
                    ->whereHas('user', fn ($u) => $u->where('exclude_from_stats', false))->count(),
                'global_resources' => Document::where('is_global', true)->count(),
            ],
            'jobs' => [
                'open' => JobPost::where('status', 'open')->count(),
                'total' => JobPost::count(),
                'applications' => JobApplication::count(),
            ],
            'premium' => [
                'active' => $premiumCount,
                'price_azn' => $price,
                'mrr_azn' => $premiumCount * $price,
            ],
            'revenue' => [
                'total_azn' => round((float) Purchase::sum('amount_azn'), 2),
                'this_month_azn' => round((float) Purchase::where('created_at', '>=', LocalTime::startOfMonth())->sum('amount_azn'), 2),
            ],
            'recent_users' => User::latest()->limit(6)->with('teacherProfile:id,user_id,slug,avatar_path')->get(['id', 'name', 'email', 'role', 'created_at'])
                ->map(fn (User $u) => [
                    'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role,
                    'created_at' => $u->created_at, 'avatar_slug' => $u->avatarSlug(),
                ]),
        ]);
    }

    /**
     * Revenue report: filterable by date range + kind. Returns a summary
     * (total AZN + count), a per-day breakdown, and the purchase rows.
     */
    public function revenue(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $query = Purchase::query()->with('user:id,name,email');

        // The picked dates are Baku days; created_at is UTC.
        if ($from = $request->query('from')) {
            $query->where('created_at', '>=', LocalTime::startOfDay($from));
        }
        if ($to = $request->query('to')) {
            $query->where('created_at', '<=', LocalTime::endOfDay($to));
        }
        if ($kind = $request->query('kind')) {
            $query->where('kind', $kind);
        }

        // Summary over the whole filtered set (before pagination).
        $summary = (clone $query)
            ->selectRaw('count(*) as count, coalesce(sum(amount_azn), 0) as total')
            ->first();

        // Per-day totals — newest first, cap 60 days. Bucketed in PHP by the
        // Baku day (SQL date() would cut days at UTC midnight, 04:00 Baku);
        // purchases are few, and it keeps the query portable.
        $byDay = (clone $query)
            ->without('user')
            ->get(['created_at', 'amount_azn'])
            ->groupBy(fn (Purchase $p) => LocalTime::day($p->created_at))
            ->sortKeysDesc()
            ->take(60)
            ->map(fn ($rows, $day) => [
                'day' => $day,
                'total_azn' => round((float) $rows->sum(fn (Purchase $p) => (float) $p->amount_azn), 2),
                'count' => $rows->count(),
            ])
            ->values();

        $page = $query->latest()->paginate(25);
        $page->getCollection()->transform(fn (Purchase $p) => [
            'id' => $p->id,
            'kind' => $p->kind,
            'reference' => $p->reference,
            'credits' => $p->credits,
            'amount_azn' => (float) $p->amount_azn,
            'description' => $p->description,
            'user' => $p->user ? ['name' => $p->user->name, 'email' => $p->user->email] : null,
            'created_at' => $p->created_at->toIso8601String(),
        ]);

        return response()->json([
            'summary' => [
                'total_azn' => round((float) $summary->total, 2),
                'count' => (int) $summary->count,
            ],
            'by_day' => $byDay,
            'purchases' => $page,
        ]);
    }

    /** Paginated user list with role filter + name/email search. */
    public function users(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $query = User::query()->withCount(['questionSets', 'jobPosts'])->with('teacherProfile:id,user_id,slug,avatar_path,is_public');

        if ($role = $request->query('role')) {
            $query->where('role', $role);
        }
        if ($q = trim((string) $request->query('q'))) {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])
                ->orWhereRaw('lower(email) like ?', [$like]));
        }

        // ?per_page=10|20|50|all; "all" is one page of everyone (capped).
        $perPage = $request->query('per_page') === 'all' ? 1000 : (int) $request->query('per_page', 20);
        $perPage = in_array($perPage, [10, 20, 50, 1000], true) ? $perPage : 20;

        // ?sort=last_seen: most recently active first, never-seen last.
        $page = ($request->query('sort') === 'last_seen'
            ? $query->orderByRaw('last_seen_at is null')->orderByDesc('last_seen_at')->orderByDesc('id')
            : $query->latest())->paginate($perPage)->withQueryString();
        $exams = ContentStats::examsByUser($page->getCollection()->pluck('id')->all());

        $page->getCollection()->transform(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'avatar_slug' => $u->avatarSlug(),
            // The teacher's profile is open to the public (listed, findable).
            'profile_public' => (bool) $u->teacherProfile?->is_public,
            'role' => $u->role,
            'is_admin' => $u->is_admin,
            'deactivated_at' => $u->deactivated_at?->toIso8601String(),
            'deletion_at' => AccountDeletion::purgeAt($u)?->toIso8601String(),
            'credits' => $u->credits,
            'last_seen_at' => $u->last_seen_at?->toIso8601String(),
            'exclude_from_stats' => (bool) $u->exclude_from_stats,
            // Exams, not variant rows: one exam in 5 variants is 1 here.
            'exams_count' => $exams[$u->id]['exams'] ?? 0,
            'variants_count' => $exams[$u->id]['variants'] ?? 0,
            'jobs_count' => $u->job_posts_count,
            'created_at' => $u->created_at->toIso8601String(),
        ]);

        return response()->json($page);
    }

    /**
     * The newest exams across every account: one row per exam (its variants
     * counted inside), with who made it and the sentence they typed.
     * ?q= searches the title, the sentence and the author; ?status=failed
     * narrows to the ones that broke; ?purpose=exam|homework.
     */
    public function exams(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $query = QuestionSet::query()
            ->with(['user:id,name,email,is_admin', 'user.teacherProfile:id,user_id,slug,avatar_path'])
            ->withCount('questions')
            // The first variant stands for the exam.
            ->where(fn ($w) => $w->whereNull('group_id')
                ->orWhereRaw('question_sets.id = (select min(v.id) from question_sets v where v.group_id = question_sets.group_id)'))
            ->selectRaw('question_sets.*, (select count(*) from question_sets v where v.group_id = question_sets.group_id) as variants_total');

        if (in_array($request->query('purpose'), [QuestionSet::PURPOSE_EXAM, QuestionSet::PURPOSE_HOMEWORK], true)) {
            $query->where('purpose', $request->query('purpose'));
        }
        if ($request->query('status') === QuestionSet::STATUS_FAILED) {
            $query->where('status', QuestionSet::STATUS_FAILED);
        }
        if ($q = trim((string) $request->query('q'))) {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(fn ($w) => $w->whereRaw('lower(title) like ?', [$like])
                ->orWhereRaw('lower(coalesce(instructions, \'\')) like ?', [$like])
                ->orWhereHas('user', fn ($u) => $u->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like])));
        }

        $page = $query->orderByDesc('question_sets.created_at')->orderByDesc('question_sets.id')->paginate(25);
        $page->getCollection()->transform(fn (QuestionSet $set) => [
            'id' => $set->id,
            'title' => $set->title,
            'instructions' => $set->instructions,
            'subject' => $set->subject,
            'grade' => $set->grade,
            'purpose' => $set->purpose,
            'status' => $set->status,
            'error_message' => $set->status === QuestionSet::STATUS_FAILED ? mb_substr((string) $set->error_message, 0, 200) : null,
            'questions' => $set->questions_count,
            'variants' => max(1, (int) $set->variants_total),
            'created_at' => $set->created_at->toIso8601String(),
            'user' => $set->user ? ['id' => $set->user->id, 'name' => $set->user->name, 'email' => $set->user->email, 'is_admin' => (bool) $set->user->is_admin, 'avatar_slug' => $set->user->avatarSlug()] : null,
        ]);

        return response()->json($page);
    }

    /**
     * One exam to read: every variant with its questions, keys and the answer
     * check's marks, read-only. Opened from the admin's exam list.
     */
    public function exam(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);
        $set = QuestionSet::with(['user:id,name,email,is_admin', 'user.teacherProfile:id,user_id,slug,avatar_path'])->findOrFail($id);
        $variants = $set->group_id
            ? QuestionSet::where('group_id', $set->group_id)->orderBy('variant_number')->orderBy('id')->get()
            : collect([$set]);
        $variants->load(['questions' => fn ($q) => $q->orderBy('position')]);

        return response()->json([
            'id' => $set->id,
            'title' => $set->title,
            'instructions' => $set->instructions,
            'subject' => $set->subject,
            'grade' => $set->grade,
            'purpose' => $set->purpose,
            'language' => $set->language,
            'created_at' => $set->created_at->toIso8601String(),
            'user' => $set->user ? ['id' => $set->user->id, 'name' => $set->user->name, 'email' => $set->user->email, 'avatar_slug' => $set->user->avatarSlug()] : null,
            'variants' => $variants->map(fn (QuestionSet $v) => [
                'id' => $v->id,
                'variant_number' => $v->variant_number,
                'status' => $v->status,
                'error_message' => $v->status === QuestionSet::STATUS_FAILED ? mb_substr((string) $v->error_message, 0, 300) : null,
                'refine_instruction' => $v->refine_instruction,
                'questions' => $v->questions->map(fn ($q) => [
                    'id' => $q->id,
                    'type' => $q->type,
                    'prompt' => $q->prompt,
                    'passage' => $q->passage,
                    'figure' => $q->figure,
                    'options' => $q->options ?? [],
                    'option_figures' => $q->option_figures,
                    'answer_figure' => $q->answer_figure,
                    'answer' => $q->answer,
                    'explanation' => $q->explanation,
                    'meta' => $q->meta,
                    'points' => $q->points,
                ])->values(),
            ])->values(),
        ]);
    }

    /**
     * Everything known about one account, for the admin user page.
     *
     * Deliberately explicit rather than a model dump: the payload is built
     * field by field so a column added later cannot leak by accident, and so
     * the password hash and raw google_id never appear at all — presence is
     * reported as a boolean instead.
     *
     * Teacher contact details ARE included here. They are hidden on the model
     * to keep them out of crawled HTML, but this route is admin-only and the
     * same values are handed to any visitor who clicks reveal, so withholding
     * them from staff would protect nothing.
     */
    public function showUser(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $user = User::query()
            ->withCount([
                'questionSets', 'quizzes', 'materials', 'lessons',
                'classrooms', 'rosterStudents', 'jobPosts', 'jobApplications', 'referrals',
            ])
            ->with(['referrer:id,name,email', 'teacherProfile:id,user_id,slug,avatar_path'])
            ->findOrFail($id);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar_slug' => $user->avatarSlug(),
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'role' => $user->role,
                'is_admin' => $user->is_admin,
                'exclude_from_stats' => (bool) $user->exclude_from_stats,
                'deactivated_at' => $user->deactivated_at?->toIso8601String(),
                'deletion_at' => AccountDeletion::purgeAt($user)?->toIso8601String(),
                'credits' => $user->credits,
                'school' => $user->school,
                'organization' => $user->organization,
                'referral_code' => $user->referral_code,
                'referrals_count' => $user->referrals_count,
                'referred_by' => $user->referrer ? [
                    'id' => $user->referrer->id,
                    'name' => $user->referrer->name,
                    'email' => $user->referrer->email,
                ] : null,
                // How they sign in, without echoing the credentials themselves.
                'google_linked' => filled($user->google_id),
                'has_password' => filled($user->password),
                'created_at' => $user->created_at->toIso8601String(),
                'updated_at' => $user->updated_at?->toIso8601String(),
                'founding_member_no' => $user->founding_member_no,
                'founding_member_at' => $user->founding_member_at?->toIso8601String(),
                'last_seen_at' => $user->last_seen_at?->toIso8601String(),
                'last_ip' => $user->last_ip,
                'last_user_agent' => $user->last_user_agent,
            ],
            // ContentStats: exams are variant groups; the rest kept for older clients.
            'counts' => ContentStats::for($user->id) + [
                'exams' => $user->question_sets_count,
                'quizzes' => $user->quizzes_count,
                'materials' => $user->materials_count,
                'lessons' => $user->lessons_count,
                'classrooms' => $user->classrooms_count,
                'roster_students' => $user->roster_students_count,
                'job_posts' => $user->job_posts_count,
                'job_applications' => $user->job_applications_count,
            ],
            'teacher_profile' => $this->teacherProfilePayload($user),
            'organizations' => $user->organizations->map(fn (Organization $org) => [
                'id' => $org->id,
                'name' => $org->name,
                'slug' => $org->slug,
                'org_role' => $org->pivot->org_role,
                'status' => $org->pivot->status,
                'joined_at' => $org->pivot->created_at?->toIso8601String(),
            ])->values(),
            'credit_transactions' => $user->creditTransactions()
                ->latest()
                ->limit(20)
                ->get()
                ->map(fn (CreditTransaction $tx) => [
                    'id' => $tx->id,
                    'amount' => $tx->amount,
                    'type' => $tx->type,
                    'description' => $tx->description,
                    'balance_after' => $tx->balance_after,
                    'created_at' => $tx->created_at?->toIso8601String(),
                ])->values(),
            'purchases' => $this->purchasesPayload($user),
        ]);
    }

    /** The teacher half of the detail page, or null for non-teachers. */
    private function teacherProfilePayload(User $user): ?array
    {
        $profile = $user->teacherProfile()->with('rates')->first();
        if (! $profile) {
            return null;
        }

        return [
            'id' => $profile->id,
            'slug' => $profile->slug,
            'headline' => $profile->headline,
            'bio' => $profile->bio,
            'city' => $profile->city,
            'district' => $profile->district,
            'is_public' => $profile->is_public,
            'is_premium' => $profile->isPremium(),
            'premium_until' => $profile->premium_until?->toIso8601String(),
            'listing_until' => $profile->listing_until?->toIso8601String(),
            'has_avatar' => filled($profile->avatar_path),
            'has_cv' => filled($profile->cv_path),
            'cv_original_name' => $profile->cv_original_name,
            'subjects' => $profile->subjectSlugs(),
            'grades' => $profile->gradeSlugs(),
            'languages' => $profile->languageSlugs(),
            'dayparts' => $profile->daypartSlugs(),
            'programs' => $profile->programSlugs(),
            'contacts' => collect(TeacherProfile::CONTACT_FIELDS)
                ->mapWithKeys(fn (string $f) => [$f => $profile->{$f}])
                ->filter(fn ($v) => filled($v))
                ->all(),
            'rates' => $profile->rates->map(fn ($rate) => [
                'mode' => $rate->mode,
                'unit' => $rate->unit,
                'price_azn' => $rate->price_azn,
                'duration_minutes' => $rate->duration_minutes,
                'lessons_per_month' => $rate->lessons_per_month,
                'hourly_azn' => $rate->hourly_azn,
            ])->values(),
        ];
    }

    /** What this account has paid, newest first. */
    private function purchasesPayload(User $user): array
    {
        $purchases = Purchase::where('user_id', $user->id)->latest()->limit(20)->get();

        return [
            'count' => $purchases->count(),
            'total_azn' => (string) $purchases->sum(fn ($p) => (float) $p->amount_azn),
            'recent' => $purchases->map(fn (Purchase $p) => [
                'id' => $p->id,
                'kind' => $p->kind,
                'reference' => $p->reference,
                'credits' => $p->credits,
                'amount_azn' => $p->amount_azn,
                'description' => $p->description,
                'created_at' => $p->created_at?->toIso8601String(),
            ])->values(),
        ];
    }

    /**
     * Edit an account's own fields from the admin user page.
     *
     * Partial: only the keys sent are touched, so the page can send just
     * what changed. A credit change goes through grant/spendCredits so the
     * balance keeps a ledger row explaining it; a new password signs the
     * user out everywhere, like a reset would. An admin cannot take their
     * own admin flag away, which would lock them out of this very page.
     */
    public function updateUser(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $user = User::findOrFail($id);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email:rfc,filter', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'email_verified' => ['sometimes', 'boolean'],
            'role' => ['sometimes', 'required', Rule::in(User::ROLES)],
            'is_admin' => ['sometimes', 'boolean'],
            'exclude_from_stats' => ['sometimes', 'boolean'],
            'credits' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000'],
            'school' => ['sometimes', 'nullable', 'string', 'max:255'],
            'organization' => ['sometimes', 'nullable', 'string', 'max:255'],
            'referral_code' => ['sometimes', 'nullable', 'string', 'max:12', Rule::unique('users', 'referral_code')->ignore($user->id)],
            'password' => ['sometimes', 'nullable', 'string', 'min:8'],
        ]);

        abort_if(
            $user->id === $request->user()->id && array_key_exists('is_admin', $data) && ! $data['is_admin'],
            422,
            'You cannot remove your own admin access.',
        );

        $current = $request->user()->currentAccessToken();

        DB::transaction(function () use ($user, $data, $current) {
            $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'role', 'is_admin', 'school', 'organization'])));
            if (array_key_exists('exclude_from_stats', $data)) {
                $user->exclude_from_stats = $data['exclude_from_stats'];
            }

            if (array_key_exists('referral_code', $data)) {
                $user->referral_code = filled($data['referral_code']) ? strtoupper(trim($data['referral_code'])) : null;
            }

            if (array_key_exists('email_verified', $data)) {
                $user->email_verified_at = $data['email_verified'] ? ($user->email_verified_at ?? now()) : null;
            } elseif ($user->isDirty('email')) {
                // A new address has not been confirmed by anyone yet.
                $user->email_verified_at = null;
            }

            if (filled($data['password'] ?? null)) {
                $user->password = $data['password'];
            }

            $passwordChanged = $user->isDirty('password');
            $user->save();

            if ($passwordChanged) {
                // Everyone else is signed out; an admin changing their own
                // password keeps the session they are making the change from.
                $user->tokens()
                    ->when($current instanceof PersonalAccessToken && $current->tokenable_id === $user->id, fn ($q) => $q->whereKeyNot($current->getKey()))
                    ->delete();
            }

            if (array_key_exists('credits', $data)) {
                $delta = $data['credits'] - $user->credits;
                if ($delta > 0) {
                    $user->grantCredits($delta, 'Admin adjustment');
                } elseif ($delta < 0) {
                    $user->spendCredits(-$delta, 'Admin adjustment');
                }
            }
        });

        return $this->showUser($request, $user->id);
    }

    /** Remove a user (cascades their content). Cannot delete self or admins. */
    public function destroyUser(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $user = User::findOrFail($id);
        abort_if($user->id === $request->user()->id, 422, 'You cannot delete your own account.');
        abort_if($user->is_admin, 422, 'Admin accounts cannot be deleted here.');

        // The same purge as a self-service deletion, so files go too.
        AccountDeletion::purge($user, notify: false);

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * Suspend or restore an account — the reversible alternative to deleting.
     *
     * Deactivating revokes every existing token, so an open session ends with
     * the next request rather than lingering until it expires. Nothing is
     * removed: the profile simply stops being served and both sign-in doors
     * refuse, and restoring is the same call with `active`.
     */
    public function setUserActive(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate(['active' => ['required', 'boolean']]);

        $user = User::findOrFail($id);
        abort_if($user->id === $request->user()->id, 422, 'You cannot deactivate your own account.');
        abort_if($user->is_admin, 422, 'Admin accounts cannot be deactivated here.');

        $user->deactivated_at = $data['active'] ? null : now();
        $user->save();

        if (! $data['active']) {
            $user->tokens()->delete();
        }

        return response()->json(['deactivated_at' => $user->deactivated_at?->toIso8601String()]);
    }

    /** All job posts across qurums, for moderation. */
    public function jobs(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $page = JobPost::query()
            ->with(['user:id,name,organization', 'organization:id,name,slug'])
            ->withCount('applications')
            ->latest()
            ->paginate(20);

        $page->getCollection()->transform(fn (JobPost $post) => [
            'id' => $post->id,
            'title' => $post->title,
            'organization' => $post->organizationLabel(),
            'status' => $post->status,
            'is_open' => $post->isOpen(),
            'applications_count' => $post->applications_count,
            'created_at' => $post->created_at->toIso8601String(),
        ]);

        return response()->json($page);
    }

    /** Paginated qurum list with plan state, for moderation + manual activation. */
    public function orgs(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $query = Organization::query()
            ->with('owner:id,name,email')
            ->withCount('members');

        if ($q = trim((string) $request->query('q'))) {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])
                ->orWhereRaw('lower(slug) like ?', [$like]));
        }

        $page = $query->latest()->paginate(20);

        $page->getCollection()->transform(fn (Organization $org) => [
            'id' => $org->id,
            'name' => $org->name,
            'slug' => $org->slug,
            'owner' => $org->owner ? ['name' => $org->owner->name, 'email' => $org->owner->email] : null,
            'members_count' => $org->members_count,
            'plan' => $org->plan,
            'plan_until' => $org->plan_until?->toIso8601String(),
            'plan_active' => $org->isPlanActive(),
            'created_at' => $org->created_at->toIso8601String(),
        ]);

        return response()->json($page);
    }

    /** Manually activate/extend a qurum plan (payment seam — logs revenue). */
    public function activateOrgPlan(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'months' => ['required', 'integer', 'min:1', 'max:36'],
        ]);

        $org = OrgPlanService::activate(Organization::findOrFail($id), $data['months']);

        return response()->json([
            'id' => $org->id,
            'plan' => $org->plan,
            'plan_until' => $org->plan_until?->toIso8601String(),
            'plan_active' => $org->isPlanActive(),
        ]);
    }

    public function destroyOrg(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        Organization::findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    public function destroyJob(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        JobPost::findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** Shared resources every teacher can pick from (the books-library). */
    public function resources(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json(
            Document::where('is_global', true)->latest()->get()->makeHidden('extracted_text'),
        );
    }

    public function storeResource(Request $request, ResourceExtractor $extractor): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'url', 'max:2000'],
            'file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif,pdf,docx,pptx', 'max:20480'],
        ]);

        if (empty($data['url']) && ! $request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => ['Upload a file or provide a URL.']]);
        }

        $userId = $request->user()->id;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $path = $file->store('documents/global', 'local');
            $document = Document::create([
                'user_id' => $userId,
                'title' => $data['title'] ?: $file->getClientOriginalName(),
                'kind' => 'file',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? $file->getClientMimeType(),
                'size' => $file->getSize(),
                'extracted_text' => $extractor->fromFile(
                    Storage::disk('local')->path($path),
                    $file->getClientOriginalName(),
                ),
                'is_global' => true,
            ]);
        } else {
            try {
                $text = $extractor->fromUrl($data['url']);
            } catch (Throwable $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            $document = Document::create([
                'user_id' => $userId,
                'title' => $data['title'] ?: $data['url'],
                'kind' => 'url',
                'source_url' => $data['url'],
                'path' => '',
                'original_name' => $data['url'],
                'mime_type' => 'text/html',
                'size' => mb_strlen($text),
                'extracted_text' => $text,
                'is_global' => true,
            ]);
        }

        return response()->json($document->makeHidden('extracted_text'), 201);
    }

    public function destroyResource(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $document = Document::where('is_global', true)->findOrFail($id);

        if ($document->path) {
            Storage::disk('local')->delete($document->path);
        }
        $document->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_admin, 403, 'Admins only.');
    }
}
