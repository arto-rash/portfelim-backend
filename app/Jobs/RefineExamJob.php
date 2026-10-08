<?php

namespace App\Jobs;

use App\Models\QuestionSet;
use App\Services\OpenRouterService;
use App\Support\FigureSpec;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Rewrites a finished exam from the teacher's instruction.
 *
 * Unlike generation, there is already something worth keeping here, so the
 * existing questions stay in the table until the model has returned a valid
 * replacement. A refine that fails costs the teacher nothing and changes
 * nothing: the credits go back, the questions are exactly where they were, and
 * the set returns to `completed` carrying the reason it did not work — never
 * `failed`, which is the screen for an exam that does not exist yet.
 */
class RefineExamJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Same reasoning as GenerateExamJob: a caught AI error resolves the set
    // without re-throwing, so the extra tries only cover an interrupted worker.
    public int $tries = 3;

    public int $backoff = 15;

    public int $timeout = 300;

    public function __construct(
        public int $questionSetId,
        public string $instruction,
        /** Reserved at request time; refunded here if the rewrite never lands. */
        public int $cost = 0,
    ) {}

    public function handle(OpenRouterService $ai): void
    {
        $set = QuestionSet::with('questions')->find($this->questionSetId);
        if (! $set || $set->status !== QuestionSet::STATUS_PROCESSING) {
            return;
        }

        $current = $set->questions->map(fn ($q) => [
            'type' => $q->type,
            'prompt' => $q->prompt,
            'passage' => $q->passage ?? '',
            'figures' => OpenRouterService::figuresForModel($q->figure, $q->option_figures, $q->answer_figure),
            'options' => $q->type === 'matching' ? [] : ($q->options ?? []),
            'pairs' => $q->type === 'matching' ? ($q->options ?? []) : [],
            'answer' => $q->answer ?? '',
            'accept' => $q->meta['accept'] ?? [],
            'explanation' => $q->explanation ?? '',
            'bloom' => $q->meta['bloom'] ?? '',
            'difficulty' => $q->meta['difficulty'] ?? '',
            'skill' => $q->meta['skill'] ?? '',
            'points' => $q->points,
        ])->all();

        if ($current === []) {
            $this->giveUp($set, 'This exam has no questions to refine.');

            return;
        }

        try {
            $result = $ai->refineQuestions($current, $this->instruction, [
                'language' => $set->language,
                'topic' => $set->title,
                'subject' => $set->subject,
                'grade' => $set->grade,
                'curriculum' => $set->curriculum,
                'difficulty' => $set->difficulty,
            ]);
        } catch (Throwable $e) {
            $this->giveUp($set, $e->getMessage());

            return;
        }

        // Only now is the old exam replaced. Question ids change, which reshuffles
        // the id-seeded display order of matching/ordering items — acceptable,
        // because every one of those questions may have just been rewritten.
        // A figure the model did not return is carried over from the question
        // in the same place — only when the rewrite kept the count, so a
        // figure can never land under a different question.
        $before = $set->questions->values();
        $sameCount = count($result['questions']) === $before->count();

        DB::transaction(function () use ($set, $result, $before, $sameCount) {
            $set->questions()->delete();

            foreach ($result['questions'] as $i => $q) {
                $set->questions()->create([
                    'type' => $q['type'],
                    'position' => $i + 1,
                    'prompt' => $q['prompt'],
                    'passage' => $q['passage'] ?? null,
                    'figure' => FigureSpec::clean($q['figure'] ?? null) ?? ($sameCount ? $before[$i]->figure : null),
                    'options' => $q['options'],
                    'option_figures' => FigureSpec::cleanList($q['option_figures'] ?? null, count($q['options']))
                        ?? ($sameCount && count($q['options']) === count($before[$i]->options ?? []) ? $before[$i]->option_figures : null),
                    'answer_figure' => FigureSpec::clean($q['answer_figure'] ?? null) ?? ($sameCount ? $before[$i]->answer_figure : null),
                    'answer' => $q['answer'],
                    'explanation' => $q['explanation'],
                    'meta' => $q['meta'] ?? null,
                    'points' => $q['points'],
                ]);
            }

            $set->update([
                'status' => QuestionSet::STATUS_COMPLETED,
                'model_used' => $result['model'],
                'error_message' => null,
                'num_mcq' => collect($result['questions'])->where('type', 'mcq')->count(),
                'num_open' => collect($result['questions'])->where('type', 'open')->count(),
            ]);
        });

        WarmMathImages::forSet($set);
    }

    public function failed(Throwable $e): void
    {
        $set = QuestionSet::find($this->questionSetId);
        if ($set) {
            $this->giveUp($set, $e->getMessage());
        }
    }

    /**
     * Put the set back exactly as it was. The questions were never touched, so
     * this only has to refund, drop the now-meaningless undo snapshot, and say
     * what went wrong.
     */
    private function giveUp(QuestionSet $set, string $message): void
    {
        DB::transaction(function () use ($set, $message) {
            if ($set->status === QuestionSet::STATUS_PROCESSING && $this->cost > 0 && $set->user) {
                $set->user->grantCredits($this->cost, 'Refund – refine failed: "'.$set->title.'"');
            }

            $set->update([
                'status' => QuestionSet::STATUS_COMPLETED,
                'previous_questions' => null,
                'error_message' => mb_substr($message, 0, 500),
            ]);
        });
    }
}
