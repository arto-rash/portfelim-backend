<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use App\Models\Lesson;
use App\Models\QuestionSet;
use App\Models\QuizSubmission;
use App\Support\LocalTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One-call overview powering the teacher home page (routes under role:teacher).
 */
class TeacherDashboardController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $user->teacherProfile;

        // Schedule: today's occurrences + a 7-day count (recurrence expanded).
        // "Today" is the teacher's day in Baku, not the UTC day.
        $today = LocalTime::today();
        $todayLessons = Lesson::occurrencesBetween($user, LocalTime::startOfDay($today), LocalTime::endOfDay($today));
        $weekCount = count(Lesson::occurrencesBetween($user, LocalTime::startOfDay($today), now()->addDays(7)));

        // Recent work, split by purpose — homework must never show up under
        // "recent exams" (and vice versa). Newest groups with aggregate status.
        $recentByPurpose = function (string $purpose, int $take) use ($user) {
            return $user->questionSets()
                ->where('purpose', $purpose)
                ->latest()
                ->limit(24)
                ->get(['id', 'group_id', 'variant_number', 'title', 'language', 'status', 'created_at'])
                ->groupBy(fn (QuestionSet $set) => $set->group_id ?? "single-{$set->id}")
                ->take($take)
                ->map(function ($variants) {
                    $first = $variants->first();

                    return [
                        'id' => $first->id,
                        'group_id' => $first->group_id,
                        'title' => $first->title,
                        'language' => $first->language,
                        'variant_count' => $variants->count(),
                        'processing' => $variants->contains(fn ($s) => $s->status === 'processing'),
                        'failed' => $variants->every(fn ($s) => $s->status === 'failed'),
                        'created_at' => $first->created_at->toIso8601String(),
                    ];
                })
                ->values();
        };
        $recentExams = $recentByPurpose(QuestionSet::PURPOSE_EXAM, 4);
        $recentHomework = $recentByPurpose(QuestionSet::PURPOSE_HOMEWORK, 4);

        // Teachers think in exams, not variants: count groups (variant sets
        // share a group_id; legacy single sets have none and count as one each).
        $groupCount = fn (string $purpose): int => $user->questionSets()->where('purpose', $purpose)->distinct()->count('group_id')
            + $user->questionSets()->where('purpose', $purpose)->whereNull('group_id')->count();

        // Ungraded: submitted submissions whose open questions lack grades.
        $ungraded = QuizSubmission::query()
            ->whereHas('quiz', fn ($q) => $q->where('user_id', $user->id))
            ->whereNotNull('submitted_at')
            ->with('questionSet.questions')
            ->get()
            ->reject(fn (QuizSubmission $sub) => $sub->isFullyGraded())
            ->count();

        $applications = $user->jobApplications()
            ->with('jobPost.user:id,name,organization')
            ->latest()
            ->get();

        return response()->json([
            'credits' => $user->credits,
            'premium' => [
                'active' => $profile?->isPremium() ?? false,
                'until' => $profile?->premium_until?->toIso8601String(),
                'price_azn' => (int) config('services.premium.price_azn', 5),
            ],
            'today_lessons' => $todayLessons,
            'week_lessons_count' => $weekCount,
            'exams' => [
                'total' => $groupCount(QuestionSet::PURPOSE_EXAM),
                'processing' => $user->questionSets()->where('purpose', QuestionSet::PURPOSE_EXAM)->where('status', 'processing')->count(),
                'recent' => $recentExams,
            ],
            'homework' => [
                'total' => $groupCount(QuestionSet::PURPOSE_HOMEWORK),
                'processing' => $user->questionSets()->where('purpose', QuestionSet::PURPOSE_HOMEWORK)->where('status', 'processing')->count(),
                'recent' => $recentHomework,
            ],
            'quizzes' => [
                'total' => $user->quizzes()->count(),
                'ungraded_submissions' => $ungraded,
            ],
            'applications' => [
                'total' => $applications->count(),
                'pending' => $applications->where('status', 'pending')->count(),
                'accepted' => $applications->where('status', 'accepted')->count(),
                'recent' => $applications->take(3)->map(fn (JobApplication $app) => [
                    'id' => $app->id,
                    'status' => $app->status,
                    'created_at' => $app->created_at->toIso8601String(),
                    'job' => $app->jobPost ? [
                        'id' => $app->jobPost->id,
                        'title' => $app->jobPost->title,
                        'organization' => $app->jobPost->user->organization ?? $app->jobPost->user->name,
                    ] : null,
                ])->values(),
            ],
            'profile' => [
                'exists' => $profile !== null,
                'is_public' => $profile?->is_public ?? false,
                'slug' => $profile?->slug,
                // What keeps it hidden, so the dashboard can say exactly that.
                'missing' => $profile === null
                    ? ['subjects', 'grades', 'rates', 'phone']
                    : $profile->stillMissing(),
            ],
        ]);
    }
}
