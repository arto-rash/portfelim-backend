<?php

namespace App\Jobs;

use App\Models\QuestionSet;
use App\Services\CurriculumGrounding;
use App\Services\ExemplarBank;
use App\Services\FigurePictures;
use App\Services\OpenRouterService;
use App\Services\SpellCorrector;
use App\Support\FigureImages;
use App\Support\FigureSpec;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

        $spec = [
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
        ];

        try {
            $result = $ai->generateQuestions($set->documents, $spec);
        } catch (Throwable $e) {
            $this->failSet($set, $e->getMessage());

            return;
        }

        $questions = $this->matchMix($ai, $set, $spec, $result['questions'], $counts);
        if ($questions === []) {
            $this->failSet($set, 'The model returned no usable questions.');

            return;
        }

        // Figures are made ready now: pictures found, constructions completed,
        // everything the renderer cannot draw dropped. A question that points
        // at a figure it does not have ("Şəkildə…", "qrafikə əsasən") is then
        // dropped and the mix topped up once — never a question pointing at
        // nothing.
        $before = count($questions);
        $questions = $this->withoutOrphans($this->withFigures($questions, $ai, $set), $set);
        if (count($questions) < $before) {
            $questions = $this->withoutOrphans($this->withFigures($this->matchMix($ai, $set, $spec, $questions, $counts), $ai, $set), $set);
        }
        if ($questions === []) {
            $this->failSet($set, 'The model returned no usable questions.');

            return;
        }

        $language = strtolower(trim($this->requestedLanguage)) === 'auto'
            ? ($result['language'] ?: 'English')
            : $this->requestedLanguage;

        DB::transaction(function () use ($set, $result, $language, $questions) {
            foreach ($questions as $i => $q) {
                $set->questions()->create([
                    'type' => $q['type'],
                    'position' => $i + 1,
                    'prompt' => $q['prompt'],
                    'passage' => $q['passage'] ?? null,
                    'figure' => FigureSpec::clean($q['figure'] ?? null),
                    'options' => $q['options'],
                    'option_figures' => FigureSpec::cleanList($q['option_figures'] ?? null, count($q['options'])),
                    'answer_figure' => FigureSpec::clean($q['answer_figure'] ?? null),
                    'answer' => $q['answer'],
                    'explanation' => $q['explanation'],
                    'meta' => $q['meta'] ?? null,
                    'points' => $q['points'],
                ]);
            }

            $produced = array_count_values(array_column($questions, 'type'));
            $set->update([
                'status' => QuestionSet::STATUS_COMPLETED,
                'language' => $language,
                'model_used' => $result['model'],
                'error_message' => null,
                // What was actually saved, which the editor and admin read.
                'num_mcq' => $produced['mcq'] ?? 0,
                'num_open' => $produced['open'] ?? 0,
                'blueprint' => array_merge($set->blueprint ?? [], ['produced_counts' => $produced]),
            ]);
        });

        WarmMathImages::forSet($set);
    }

    /**
     * Hold the generated questions to the decided mix. The model can return
     * more of a type than asked (the extras go, keeping the first ones) or
     * fewer — including questions normalisation dropped as malformed. A
     * shortfall gets one top-up call for just the missing ones; if that fails
     * too, the exam is kept with what there is rather than failed.
     *
     * @param  list<array<string, mixed>>  $questions
     * @param  array<string, int>  $counts
     * @return list<array<string, mixed>>
     */
    /**
     * Each question's figures made ready: a requested picture found
     * (FigurePictures::find: openly licensed, picked by the model, never one
     * that shows the answer, copied to our storage); a construction missing
     * what its problem names completed; whatever the renderer cannot draw
     * dropped, the rest cached for the PDF on the way. Safe to run again on
     * questions already done.
     *
     * @param  list<array<string, mixed>>  $questions
     * @return list<array<string, mixed>>
     */
    private function withFigures(array $questions, OpenRouterService $ai, QuestionSet $set): array
    {
        foreach ($questions as $i => $q) {
            if (($q['figure']['kind'] ?? null) === 'image_query') {
                $q['figure'] = FigurePictures::find($q['figure']['query'], $q['figure']['alt'], $ai, strip_tags((string) $q['answer']));
                if ($q['figure'] === null) {
                    Log::info('generation: no suitable picture', ['set' => $set->id]);
                }
            }
            if (($q['figure']['kind'] ?? null) === 'construction') {
                $q['figure'] = $ai->completedConstruction((string) $q['prompt'], OpenRouterService::scaleneConstruction((string) $q['prompt'], $q['figure']));
            }
            if (! empty($q['figure'])) {
                $why = null;
                $q['figure'] = FigureImages::validated($q['figure'], $why);
                if ($why !== null) {
                    Log::warning('generation: dropped a figure the renderer rejects', ['set' => $set->id, 'reason' => $why]);
                }
            }
            if (! empty($q['answer_figure'])) {
                $q['answer_figure'] = FigureImages::validated($q['answer_figure']);
            }
            $questions[$i] = $q;
        }

        return $questions;
    }

    /**
     * Questions that point at a figure they do not have, dropped.
     *
     * @param  list<array<string, mixed>>  $questions
     * @return list<array<string, mixed>>
     */
    private function withoutOrphans(array $questions, QuestionSet $set): array
    {
        return array_values(array_filter($questions, function ($q) use ($set) {
            $has = ! empty($q['figure']) || array_filter($q['option_figures'] ?? []) !== [];
            $prompt = (string) $q['prompt'];
            // "Cədvəldə verilmiş…" with no table in the prompt and no chart drawn: the table is missing.
            $tableless = self::refersToTable($prompt) && stripos($prompt, '<table') === false && ($q['figure']['kind'] ?? null) !== 'chart';
            if ((! $has && self::refersToFigure($prompt)) || $tableless) {
                Log::info('generation: dropped a question about a figure it does not have', ['set' => $set->id]);

                return false;
            }

            return true;
        }));
    }

    /** "Cədvəldə…", "aşağıdakı cədvəl", "В таблице…", "the table below" — a question that needs its table. */
    public static function refersToTable(string $prompt): bool
    {
        return preg_match('/cədvəl(d[əa]|[əa] əsasən|dəki)|(aşağıdakı|verilmiş|verilən) cədvəl|(в|по) таблиц|таблиц[аеуы] ниже|(in|from) the table|table below|following table/iu', $prompt) === 1;
    }

    /**
     * "Şəkildə…", "qrafikə əsasən", "На рисунке…", "In the graph…", "Hansı
     * qrafik…" — a question that cannot stand without its figure. Not "bu
     * şəkildə" (in this way), nor a table, which a prompt can hold as text.
     */
    public static function refersToFigure(string $prompt): bool
    {
        return preg_match(
            '/(?<!bu |belə |həmin |eyni |aşağıdakı |düzgün |bu cür )\bşəkil(də|dəki|ə|də göstər|də veril|də təsvir)'
            // Vowel harmony: qrafikdə, diaqramda, çertyojdakı; qrafikə / diaqrama əsasən.
            .'|(qrafik|diaqram|çertyoj)(d[əa]|[əa] əsasən)'
            .'|veril(ən|miş) (şəkil|qrafik|diaqram|çertyoj)|aşağıdakı (qrafik|diaqram|çertyoj)|təsvir olun(an|muşdur)|hansı (qrafik|diaqram)'
            .'|на (рисунке|графике|диаграмме|чертеже)|по (графику|диаграмме|рисунку)|изображ[её]н|как(ой|ая) (из )?(график|диаграмм)'
            .'|in the (figure|graph|chart|diagram|picture|drawing)|shown (in|below|above)|according to the (graph|chart|diagram|figure)|which (graph|chart|diagram)'
            .'/iu',
            $prompt,
        ) === 1;
    }

    private function matchMix(OpenRouterService $ai, QuestionSet $set, array $spec, array $questions, array $counts): array
    {
        $kept = $this->upTo($questions, $counts);
        $missing = $this->missing($kept, $counts);

        if ($missing !== []) {
            try {
                $topUp = $ai->generateQuestions($set->documents, array_merge($spec, [
                    'counts' => $missing,
                    'avoid_prompts' => array_column($kept, 'prompt'),
                    // The reading block, if any, is already in the first pass.
                    'use_passage' => false,
                    'passage_text' => null,
                    'passage_count' => null,
                ]));
                $kept = array_merge($kept, $this->upTo($topUp['questions'], $missing));
                // Deal the answer letters over the whole exam again, not per call.
                $kept = OpenRouterService::dealAnswerPositions($kept);
            } catch (Throwable $e) {
                Log::warning('exam mix: top-up failed', ['set' => $set->id, 'missing' => $missing, 'error' => $e->getMessage()]);
            }

            $still = $this->missing($kept, $counts);
            if ($still !== []) {
                Log::warning('exam mix: kept short', ['set' => $set->id, 'missing' => $still]);
            }
        }

        return $kept;
    }

    /**
     * At most $counts[type] questions of each type, in their order; types
     * that were not asked for are left out.
     *
     * @param  list<array<string, mixed>>  $questions
     * @param  array<string, int>  $counts
     * @return list<array<string, mixed>>
     */
    private function upTo(array $questions, array $counts): array
    {
        $taken = [];
        $out = [];
        foreach ($questions as $q) {
            $type = (string) ($q['type'] ?? '');
            if (($taken[$type] ?? 0) < ($counts[$type] ?? 0)) {
                $taken[$type] = ($taken[$type] ?? 0) + 1;
                $out[] = $q;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     * @param  array<string, int>  $counts
     * @return array<string, int> type => how many more are needed
     */
    private function missing(array $questions, array $counts): array
    {
        $have = array_count_values(array_column($questions, 'type'));
        $need = [];
        foreach ($counts as $type => $want) {
            $short = $want - ($have[$type] ?? 0);
            if ($short > 0) {
                $need[$type] = $short;
            }
        }

        return $need;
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
