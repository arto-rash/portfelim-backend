<?php

namespace App\Jobs;

use App\Models\QuestionSet;
use App\Services\CurriculumGrounding;
use App\Services\ExemplarBank;
use App\Services\OpenRouterService;
use App\Services\SpellCorrector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Generates one exam (variant) in the background. The QuestionSet is created up
 * front in `processing` status with credits already reserved; this fills in the
 * questions and marks it `completed`, or marks it `failed` and refunds.
 */
class GenerateExamJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Retry a few times: a *caught* generation error fails fast (handle() catches
    // it and marks the set failed without re-throwing), so extra tries only kick
    // in when the worker itself is interrupted – e.g. the host restarts/spins the
    // container down mid-job (common on free hosting). Then the job is re-run on
    // the next boot and completes instead of being lost.
    public int $tries = 3;

    public int $backoff = 15;

    // Must stay below the queue's retry_after (config/queue.php) so a job that is
    // still running is never released to a second worker.
    public int $timeout = 300;

    public function __construct(
        public int $questionSetId,
        public string $requestedLanguage,
    ) {}

    public function handle(OpenRouterService $ai): void
    {
        $set = QuestionSet::with('documents')->find($this->questionSetId);
        if (! $set || $set->status !== QuestionSet::STATUS_PROCESSING) {
            return;
        }

        // Blueprint sets (new flow) carry exact per-type counts; legacy sets
        // fall back to their num_mcq/num_open pair.
        $blueprint = $set->blueprint ?? [];
        $counts = array_filter(array_map('intval', $blueprint['counts'] ?? []), fn ($n) => $n > 0);
        if ($counts === []) {
            $counts = array_filter(['mcq' => $set->num_mcq, 'open' => $set->num_open]);
        }

        // Clean the teacher's topic (typos/missing diacritics) for retrieval only —
        // the original title is still what the AI is told to write about.
        $topic = app(SpellCorrector::class)->correct((string) ($set->title ?? ''));

        // Official-curriculum grounding: attach the grade+subject topic list and
        // matching lesson excerpts when a textbook exists and the teacher kept it on.
        $curriculumContext = null;
        if (($blueprint['use_curriculum'] ?? true) && $set->subject && $set->grade && $set->curriculum) {
            $grounding = app(CurriculumGrounding::class);
            $subjectKey = $grounding->subjectKeyFor($set->subject);
            // Prefer the textbook edition in the requested test language.
            $book = $subjectKey ? $grounding->bookFor($set->curriculum, $subjectKey, (int) $set->grade, $this->requestedLanguage) : null;
            if ($book) {
                $curriculumContext = $grounding->contextFor($book, $topic, $set->instructions);
            }
        }

        // Style exemplars: attach a few real Azerbaijani exam questions in this
        // subject so the model mirrors authentic phrasing/difficulty (not copied).
        $exemplars = [];
        if (config('exemplars.enabled', true) && $set->subject) {
            $bank = app(ExemplarBank::class);
            $exemplars = $bank->examplesFor(
                $bank->subjectKeyFor($set->subject),
                $set->grade ? (int) $set->grade : null,
                trim($topic.' '.($set->instructions ?? '')),
                array_keys($counts),
                (int) config('exemplars.max', 3),
            );
        }

        try {
            $result = $ai->generateQuestions($set->documents, [
                'language' => $this->requestedLanguage,
                'counts' => $counts,
                'bloom' => $blueprint['bloom'] ?? null,
                'practice_pct' => $blueprint['practice_pct'] ?? null,
                'use_passage' => (bool) ($blueprint['use_passage'] ?? false),
                // Teacher-supplied reading text, and how many of the questions
                // hang off it. Both absent means the model writes its own.
                'passage_text' => $blueprint['passage_text'] ?? null,
                'passage_count' => isset($blueprint['passage_count'])
                    ? min((int) $blueprint['passage_count'], array_sum($counts))
                    : null,
                'subject' => $set->subject,
                'grade' => $set->grade,
                'curriculum' => $set->curriculum,
                'assessment_type' => $set->assessment_type,
                'difficulty' => $set->difficulty,
                'topic' => $set->title,
                'instructions' => $set->instructions,
                'curriculum_context' => $curriculumContext,
                'exemplars' => $exemplars,
            ]);
        } catch (Throwable $e) {
            $this->failSet($set, $e->getMessage());

            return;
        }

        $language = strtolower(trim($this->requestedLanguage)) === 'auto'
            ? ($result['language'] ?: 'English')
            : $this->requestedLanguage;

        DB::transaction(function () use ($set, $result, $language) {
            foreach ($result['questions'] as $i => $q) {
                $set->questions()->create([
                    'type' => $q['type'],
                    'position' => $i + 1,
                    'prompt' => $q['prompt'],
                    'passage' => $q['passage'] ?? null,
                    'options' => $q['options'],
                    'answer' => $q['answer'],
                    'explanation' => $q['explanation'],
                    'meta' => $q['meta'] ?? null,
                    'points' => $q['points'],
                ]);
            }

            $set->update([
                'status' => QuestionSet::STATUS_COMPLETED,
                'language' => $language,
                'model_used' => $result['model'],
                'error_message' => null,
            ]);
        });

        WarmMathImages::forSet($set);
    }

    public function failed(Throwable $e): void
    {
        $set = QuestionSet::find($this->questionSetId);
        if ($set) {
            $this->failSet($set, $e->getMessage());
        }
    }

    private function failSet(QuestionSet $set, string $message): void
    {
        DB::transaction(function () use ($set, $message) {
            // Refund the reserved credits (only once).
            if ($set->status === QuestionSet::STATUS_PROCESSING && $set->credits_spent > 0 && $set->user) {
                $set->user->grantCredits($set->credits_spent, 'Refund – generation failed: "'.$set->title.'"');
            }

            $set->update([
                'status' => QuestionSet::STATUS_FAILED,
                'error_message' => mb_substr($message, 0, 500),
            ]);
        });
    }
}
