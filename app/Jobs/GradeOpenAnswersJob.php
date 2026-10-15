<?php

namespace App\Jobs;

use App\Support\VennMath;
use App\Models\QuizSubmission;
use App\Services\OpenRouterService;
use App\Support\Credits;
use App\Support\InlinePictures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * AI-grades the open answers of one submission in the background. Charged to
 * the quiz owner ON SUCCESS only (it's ~1 credit – no reserve/refund dance);
 * failures leave the submission for manual grading. Teacher grades always
 * override AI grades (see QuizSubmission::effectiveGrades()).
 */
class GradeOpenAnswersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 15;

    public int $timeout = 300;

    public function __construct(public int $submissionId) {}

    public function handle(OpenRouterService $ai): void
    {
        $submission = QuizSubmission::with(['quiz.user', 'questionSet.questions'])
            ->find($this->submissionId);

        if (! $submission || $submission->ai_grade_status !== QuizSubmission::AI_QUEUED) {
            return;
        }

        $answers = $submission->answers ?? [];
        $items = $submission->questionSet->questions
            ->where('type', 'open')
            ->map(fn ($q) => [
                'id' => $q->id,
                'prompt' => InlinePictures::describe((string) $q->prompt),
                'model_answer' => (string) $q->answer,
                'points' => $q->points,
                // A Venn answer is read part by part ("Yalnız A: …"), as its model answer is worded.
                'student_answer' => ! empty($q->meta['venn_input']) && ($q->figure['kind'] ?? null) === 'venn'
                    ? VennMath::text($q->figure, $answers[$q->id] ?? null, str_contains(strtolower((string) $submission->questionSet->language), 'rus') ? 'ru' : 'az')
                    : (is_string($answers[$q->id] ?? null) ? $answers[$q->id] : ''),
            ])
            ->values()
            ->all();

        if ($items === []) {
            $submission->update(['ai_grade_status' => null]);

            return;
        }

        try {
            $result = $ai->gradeOpenAnswers($items, $submission->questionSet->language ?: 'English');
        } catch (Throwable $e) {
            $this->markFailed($e->getMessage());

            return;
        }

        // Clamp at the storage layer too – never trust grader output on bounds.
        $maxById = collect($items)->keyBy('id')->map(fn ($i) => (float) $i['points']);
        $grades = collect($result['grades'] ?? [])
            ->filter(fn ($score, $id) => $maxById->has((int) $id))
            ->mapWithKeys(fn ($score, $id) => [
                (int) $id => round(min(max((float) $score, 0.0), $maxById[(int) $id]), 2),
            ])
            ->all();

        $submission->update([
            'ai_grades' => $grades,
            'ai_feedback' => $result['feedback'] ?? [],
            'ai_grade_status' => QuizSubmission::AI_DONE,
        ]);

        // Charge on success only.
        $owner = $submission->quiz?->user;
        $cost = Credits::cost((int) config('credits.grading_cost_per_submission', 1), $owner);
        if ($owner && $cost > 0) {
            $owner->spendCredits($cost, 'AI grading – "'.($submission->quiz->title ?? 'assignment').'"');
        }
    }

    public function failed(Throwable $e): void
    {
        $this->markFailed($e->getMessage());
    }

    private function markFailed(string $message): void
    {
        QuizSubmission::where('id', $this->submissionId)
            ->where('ai_grade_status', QuizSubmission::AI_QUEUED)
            ->update(['ai_grade_status' => QuizSubmission::AI_FAILED]);

        logger()->warning('AI grading failed', ['submission' => $this->submissionId, 'error' => $message]);
    }
}
