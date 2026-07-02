<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use App\Models\Lesson;
use App\Models\QuestionSet;
use App\Models\QuizSubmission;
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
        $todayLessons = Lesson::occurrencesBetween($user, now()->startOfDay(), now()->endOfDay());
        $weekCount = count(Lesson::occurrencesBetween($user, now()->startOfDay(), now()->addDays(7)));

        // Exams: newest 3 groups with aggregate status.
        $recentSets = $user->questionSets()
            ->latest()
            ->limit(24)
            ->get(['id', 'group_id', 'variant_number', 'title', 'language', 'status', 'created_at'])
            ->groupBy(fn (QuestionSet $set) => $set->group_id ?? "single-{$set->id}")
            ->take(3)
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
                'total' => $user->questionSets()->count(),
                'processing' => $user->questionSets()->where('status', 'processing')->count(),
                'recent' => $recentSets,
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
            ],
        ]);
    }
}
