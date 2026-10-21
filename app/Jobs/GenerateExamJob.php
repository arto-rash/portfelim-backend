<?php

namespace App\Jobs;

use App\Models\QuestionSet;
use App\Services\AnswerChecker;
use App\Services\CurriculumGrounding;
use App\Services\ExemplarBank;
use App\Services\FigurePictures;
use App\Services\OpenRouterService;
use App\Services\SpellCorrector;
use App\Support\FigureImages;
use App\Support\FigureIntent;
use App\Support\FigureMarks;
use App\Support\FigureSpec;
use App\Support\Machines;
use App\Support\Ohm;
use App\Support\Waves;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Concurrency;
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
        $this->started = $this->lapAt = microtime(true);
        $this->progress($set, 'plan');
        $ai->droppedFigures = 0;
        $this->droppedFigures = 0;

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
        // A standardized exam brings its own format instead, so it is never
        // grounded in a school textbook.
        $exam = $set->exam ? config('exams.'.$set->exam) : null;
        $curriculumContext = null;
        if (! $exam && ($blueprint['use_curriculum'] ?? true) && $set->subject && $set->grade && $set->curriculum) {
            $grounding = app(CurriculumGrounding::class);
            $subjectKey = $grounding->subjectKeyFor($set->subject);
            // Prefer the textbook edition in the requested test language; all
            // its parts ("1-ci hissə", "2-ci hissə") hold the year's topics. The
            // sector picks the state-language Azərbaycan dili book.
            $books = $subjectKey ? $grounding->booksFor($set->curriculum, $subjectKey, (int) $set->grade, $this->requestedLanguage, $blueprint['sector'] ?? null) : collect();
            if ($books->isNotEmpty()) {
                $curriculumContext = $grounding->contextFor($books, $topic, $set->instructions);
            }
        }

        // Style exemplars: attach a few real Azerbaijani exam questions in this
        // subject so the model mirrors authentic phrasing/difficulty (not copied).
        // Only for school tests and Azerbaijani exams: an IELTS or SAT item
        // modelled on a DİM question would teach the wrong format.
        $exemplars = [];
        if (config('exemplars.enabled', true) && $set->subject && (! $exam || ! empty($exam['local']))) {
            $bank = app(ExemplarBank::class);
            $grade = $set->grade ?: ($exam['grade'] ?? null);
            $exemplars = $bank->examplesFor(
                $bank->subjectKeyFor($set->subject),
                $grade ? (int) $grade : null,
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
            // The school's sector (az/ru/en): in ru/en, Azərbaycan dili is the state language.
            'sector' => $blueprint['sector'] ?? null,
            'curriculum' => $set->curriculum,
            'exam' => $set->exam,
            'assessment_type' => $set->assessment_type,
            'difficulty' => $set->difficulty,
            'topic' => $set->title,
            'instructions' => $set->instructions,
            'curriculum_context' => $curriculumContext,
            'exemplars' => $exemplars,
            'reference' => $this->references($set, $blueprint['reference_set_ids'] ?? []),
            // Whether the topic is drawn, and how much: geometry most questions,
            // graphs and physics a few, algebra or history none (FigureIntent).
            'figure_intent' => config('features.figures')
                ? FigureIntent::for($set->subject, $set->title, $set->instructions, $set->grade, $set->exam)
                : FigureIntent::NONE,
        ];

        $this->figureIntent = $spec['figure_intent'];
        $this->lap($set, 'prepare');

        try {
            $result = $this->write($ai, $set, $spec, $counts);
        } catch (Throwable $e) {
            $this->failSet($set, $e->getMessage());

            return;
        }

        $this->lap($set, 'write');
        $questions = $this->matchMix($ai, $set, $spec, $result['questions'], $counts);
        $this->lap($set, 'top_up');
        if ($questions === []) {
            $this->failSet($set, 'The model returned no usable questions.');

            return;
        }

        // Figures are made ready now: pictures found, constructions completed,
        // everything the renderer cannot draw dropped. A question that points
        // at a figure it does not have ("Şəkildə…", "qrafikə əsasən") is then
        // dropped and the mix topped up once — never a question pointing at
        // nothing. The same for a question that names a mark its figure does
        // not show ("1 rəqəmi ilə qeyd olunmuş ərazi" on a map without a 1):
        // its figure is drawn again once, told what is missing, else it goes.
        $figureLanguage = $result['language'] ?: $this->requestedLanguage;
        $ready = fn (array $qs) => $this->withMarks($this->withoutOrphans($this->withFigures($qs, $ai, $set), $set), $ai, $set, $spec['figure_intent'], $figureLanguage);
        $before = count($questions);
        $questions = $ready($questions);
        if (count($questions) < $before) {
            $questions = $ready($this->matchMix($ai, $set, $spec, $questions, $counts));
        }
        $questions = $this->withEnoughFigures($questions, $ai, $set, $spec['figure_intent'], $figureLanguage);
        $this->lap($set, 'figures');
        if ($questions === []) {
            $this->failSet($set, 'The model returned no usable questions.');

            return;
        }

        $language = strtolower(trim($this->requestedLanguage)) === 'auto'
            ? ($result['language'] ?: 'English')
            : $this->requestedLanguage;

        // The key checked before anyone sees it: Python output questions run,
        // the other closed ones solved again without the key, rambling
        // explanations rewritten. Never fails the exam (AnswerChecker).
        try {
            $this->progress($set, 'check', 0, count($questions));
            $questions = app(AnswerChecker::class)->check($questions, $language, $ai, $set->id, null, function (int $done, int $total) use ($set) {
                $this->progress($set, 'check', $done, $total);
            });
        } catch (Throwable $e) {
            Log::warning('generation: answer check failed', ['set' => $set->id, 'error' => $e->getMessage()]);
        }
        $questions = $this->withoutAmbiguous($questions, $ai, $set, $spec, $counts, $ready, $language);
        $this->lap($set, 'check');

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
                'progress' => null,
            ]);
        });

        $this->lap($set, 'save');
        Log::info('generation timing: total', ['set' => $set->id, 'questions' => count($questions), 'ms' => (int) round((microtime(true) - $this->started) * 1000)]);

        WarmMathImages::forSet($set);
    }

    /** About this many questions per part when an exam is written in parallel parts. */
    private const CHUNK = 5;

    /**
     * The questions, written fast where it can be: a short plan first (one
     * line per question), then the plan written in parallel parts of about
     * CHUNK questions, reporting each part as it lands. A short exam, one
     * with a reading block (the passage and its questions belong together)
     * or a plan that does not come back is written in one call as before.
     *
     * @return array{model: string, language: string, questions: array<int, array<string, mixed>>}
     */
    private function write(OpenRouterService $ai, QuestionSet $set, array $spec, array $counts): array
    {
        $total = array_sum($counts);
        if ($total > self::CHUNK && empty($spec['use_passage']) && config('services.openrouter.chunked', true)) {
            $outline = $this->outline($ai, $set, $spec);
            $this->lap($set, 'plan');
            if ($outline !== null) {
                $chunks = array_chunk($outline, (int) ceil($total / (int) ceil($total / self::CHUNK)));
                $done = 0;
                $this->progress($set, 'write', 0, $total);
                try {
                    $result = $ai->generateChunks($set->documents, $spec, $chunks, function (int $n) use ($set, &$done, $total) {
                        $done = min($total, $done + $n);
                        $this->progress($set, 'write', $done, $total);
                    });
                    Log::info('generation: written in parts', ['set' => $set->id, 'parts' => count($chunks), 'questions' => count($result['questions'])]);

                    return $result;
                } catch (Throwable $e) {
                    Log::warning('generation: parts failed, writing in one call', ['set' => $set->id, 'error' => $e->getMessage()]);
                }
            }
        }

        $this->progress($set, 'write', 0, $total);

        return $ai->generateQuestions($set->documents, $spec);
    }

    /**
     * This variant's plan. Variants of one group plan one after another (a
     * short lock), each told the plans its siblings already have, so variant
     * 2 is not a near-copy of variant 1.
     *
     * @return list<array{type: string, subtopic: string, idea: string}>|null
     */
    private function outline(OpenRouterService $ai, QuestionSet $set, array $spec): ?array
    {
        $variants = $set->group_id ? QuestionSet::where('group_id', $set->group_id)->count() : 1;
        if ($variants <= 1) {
            return $ai->outlineQuestions($set->documents, $spec);
        }

        $number = max(1, (int) $set->variant_number);
        $key = 'exam-outline:'.$set->group_id;
        $plan = function () use ($ai, $set, $spec, $number, $variants, $key) {
            $known = (array) Cache::get($key, []);
            unset($known[$number]);
            ksort($known);
            $outline = $ai->outlineQuestions($set->documents, $spec, $number, $variants, $known);
            if ($outline !== null) {
                Cache::put($key, [$number => $outline] + $known, now()->addHours(6));
            }

            return $outline;
        };

        try {
            return Cache::lock($key.':lock', 90)->block(60, $plan);
        } catch (Throwable $e) {
            Log::info('generation: planning variant without the lock', ['set' => $set->id, 'error' => $e->getMessage()]);

            return $plan();
        }
    }

    /**
     * Pictures for several questions looked up at the same time, each in
     * its own process (a search, the model's pick and the download take a
     * few seconds per picture). Index => picture or null; empty when there
     * are fewer than two to find, or when the processes cannot run — the
     * caller then finds them one by one.
     *
     * @param  list<array<string, mixed>>  $questions
     * @return array<int, array<string, mixed>|null>
     */
    private function picturesAtOnce(array $questions, QuestionSet $set): array
    {
        $tasks = [];
        $language = $set->language;
        foreach ($questions as $i => $q) {
            if (($q['figure']['kind'] ?? null) === 'image_query') {
                $query = (string) $q['figure']['query'];
                $alt = (string) ($q['figure']['alt'] ?? '');
                $answer = strip_tags((string) $q['answer']);
                $tasks[$i] = static fn () => FigurePictures::find($query, $alt, app(OpenRouterService::class), $answer, $language);
            }
        }
        if ($tasks !== []) {
            $this->progress($set, 'pictures', 0, count($tasks));
        }
        if (count($tasks) < 2) {
            return [];
        }

        try {
            $found = Concurrency::run($tasks);
        } catch (Throwable $e) {
            Log::warning('generation: pictures at once failed, one by one', ['set' => $set->id, 'error' => $e->getMessage()]);

            return [];
        }
        $this->progress($set, 'pictures', count($tasks), count($tasks));

        $out = [];
        foreach ($found as $i => $picture) {
            $out[(int) $i] = is_array($picture) ? $picture : null;
        }

        return $out;
    }

    /**
     * Where the set has got to, for the waiting screen: {stage, done, total}.
     * Never fails the job.
     */
    private function progress(QuestionSet $set, string $stage, int $done = 0, int $total = 0): void
    {
        try {
            $set->forceFill(['progress' => ['stage' => $stage, 'done' => $done, 'total' => $total]])->saveQuietly();
        } catch (Throwable $e) {
            Log::warning('generation: progress not saved', ['set' => $set->id, 'error' => $e->getMessage()]);
        }
    }

    private float $started = 0.0;

    private float $lapAt = 0.0;

    /** One phase's wall time, logged so slow steps show in laravel.log. */
    private function lap(QuestionSet $set, string $phase): void
    {
        $now = microtime(true);
        Log::info('generation timing: '.$phase, ['set' => $set->id, 'ms' => (int) round(($now - $this->lapAt) * 1000)]);
        $this->lapAt = $now;
    }

    /**
     * The teacher's own earlier tests this one is modelled on, as the model
     * reads them. Ownership is checked again — the ids were checked when the
     * set was made, but the job trusts nothing it did not load itself. The
     * ~12k-character budget is shared, so three references weigh no more
     * than one.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function references(QuestionSet $set, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $refs = QuestionSet::with('questions')
            ->where('user_id', $set->user_id)
            ->where('status', QuestionSet::STATUS_COMPLETED)
            ->whereKeyNot($set->id)
            ->whereIn('id', $ids)
            ->get()
            ->filter(fn (QuestionSet $r) => $r->questions->isNotEmpty())
            ->values();
        $budget = intdiv(12000, max(1, $refs->count()));

        return $refs->map(fn (QuestionSet $r) => array_filter([
            'title' => $r->title,
            'subject' => $r->subject,
            'grade' => $r->grade,
            'exam' => $r->exam ? (config('exams.'.$r->exam.'.name') ?? $r->exam) : null,
            'language' => $r->language,
            'counts' => array_count_values($r->questions->pluck('type')->all()),
            'questions' => OpenRouterService::questionsForModel($r->questions, true, budget: $budget),
        ]))->all();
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
     * (FigurePictures::find: a web search, picked by the model, never one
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
        $found = $this->picturesAtOnce($questions, $set);
        foreach ($questions as $i => $q) {
            if (($q['figure']['kind'] ?? null) === 'image_query') {
                $q['figure'] = array_key_exists($i, $found) ? $found[$i] : FigurePictures::find($q['figure']['query'], $q['figure']['alt'], $ai, strip_tags((string) $q['answer']), $set->language);
                if ($q['figure'] === null) {
                    $this->droppedFigures++;
                    Log::info('generation: no suitable picture', ['set' => $set->id]);
                }
            }
            if (($q['figure']['kind'] ?? null) === 'construction') {
                $q['figure'] = $ai->completedConstruction((string) $q['prompt'], OpenRouterService::scaleneConstruction((string) $q['prompt'], $q['figure']));
            }
            // Pulleys drawn as a body on a thread: drawn as the pulleys they are, or not at all.
            if (Machines::misdrawnPulley($q['figure'] ?? null, (string) $q['prompt'])) {
                $q['figure'] = Machines::pulleyFor((string) $q['prompt']);
            }
            // A machine with nothing marked to find gets "?" on the number the question leaves out.
            if (($q['figure']['kind'] ?? null) === 'machine') {
                $q['figure'] = Machines::withAskedUnknown($q['figure'], (string) $q['prompt']);
            }
            // A wave whose values the question asks to read off stops writing them.
            if (($q['figure']['kind'] ?? null) === 'ohm') {
                $q['figure'] = Ohm::withAskedUnknown($q['figure'], (string) $q['prompt']);
            }
            if (($q['figure']['kind'] ?? null) === 'wave') {
                $q['figure'] = Waves::withoutAnswers($q['figure'], (string) $q['prompt']);
            }
            // Physics units are spelt in the test's language (kq, sm; кг, м/с).
            if (! empty($q['figure'])) {
                $q['figure'] = FigureSpec::withUnitsIn($q['figure'], (string) $set->language);
            }
            // The wrong kind of drawing for the question (a chart for a shaded shape;
            // in a topic that is not drawn, a kind the question never mentions) goes.
            $misfit = ! empty($q['figure']) ? FigureIntent::misfit($q['figure'], (string) $q['prompt'], $this->figureIntent) : null;
            if ($misfit !== null) {
                $this->droppedFigures++;
                Log::info('generation: dropped a figure that does not fit its question', ['set' => $set->id, 'kind' => $q['figure']['kind'] ?? null, 'reason' => $misfit]);
                $q['figure'] = null;
            }
            // A triangle's base and height where its text puts them (oturacaq on AB, h from C).
            if (($q['figure']['kind'] ?? null) === 'shape') {
                $q['figure'] = FigureSpec::triangleToText((string) $q['prompt'], $q['figure']);
            }
            if (! empty($q['figure'])) {
                $why = null;
                $q['figure'] = FigureImages::validated($q['figure'], $why);
                if ($why !== null) {
                    $this->droppedFigures += $q['figure'] === null ? 1 : 0;
                    Log::warning('generation: dropped a figure the renderer rejects', ['set' => $set->id, 'reason' => $why]);
                }
            }
            if (! empty($q['answer_figure'])) {
                $why = null;
                $q['answer_figure'] = FigureImages::validated($q['answer_figure'], $why);
                if ($q['answer_figure'] === null) {
                    $this->droppedFigures++;
                    Log::info('generation: dropped an answer figure the renderer rejects', ['set' => $set->id, 'reason' => $why]);
                }
            }
            $questions[$i] = $q;
        }

        return $questions;
    }

    /** Figures dropped while making them ready (not drawable, no picture found, the wrong kind). */
    private int $droppedFigures = 0;

    /** @var array{kind: string, share: float} what the topic draws (FigureIntent), for judging each figure */
    private array $figureIntent = FigureIntent::NONE;

    /**
     * The safety net for a drawn topic that came back with too few figures:
     * up to the target (FigureIntent::target – never every question), the
     * questions without one that are about a concrete drawable thing get
     * their figure drawn on its own, all at once, and made ready like any
     * other. The text and the answer are never changed; a figure that cannot
     * be drawn is simply not added. Logs one line per set either way.
     *
     * @param  list<array<string, mixed>>  $questions
     * @param  array{kind: string, share: float}  $intent
     * @return list<array<string, mixed>>
     */
    private function withEnoughFigures(array $questions, OpenRouterService $ai, QuestionSet $set, array $intent, string $language): array
    {
        $has = fn (array $q) => ! empty($q['figure']) || array_filter($q['option_figures'] ?? []) !== [];
        $target = FigureIntent::target($intent, count($questions));
        $got = count(array_filter($questions, $has));
        $added = 0;
        $tried = 0;

        // Fractions and other unforced kinds: a few figures where the writer saw fit, never added after.
        if ($target > 0 && FigureIntent::forced($intent) && ($got < $target - 1 || $got === 0)) {
            $candidates = [];
            foreach ($questions as $i => $q) {
                if ($got + count($candidates) >= $target) {
                    break;
                }
                if (! $has($q) && empty($q['passage']) && in_array($q['type'], ['mcq', 'open', 'fill_blank', 'true_false'], true)
                    && FigureIntent::wantsFigure((string) $q['prompt'], $intent['kind'])) {
                    $candidates[$i] = $q;
                }
            }
            $tried = count($candidates);
            if ($candidates !== []) {
                $this->progress($set, 'pictures', 0, $tried);
                $drawn = $ai->figuresFor($candidates, $intent, $language);
                $keys = array_keys($drawn);
                $ready = $this->withFigures(array_map(fn ($i) => ['figure' => $drawn[$i]] + $questions[$i], $keys), $ai, $set);
                foreach ($keys as $n => $i) {
                    if (! empty($ready[$n]['figure'])) {
                        $questions[$i]['figure'] = $ready[$n]['figure'];
                        $added++;
                    }
                }
                $this->progress($set, 'pictures', $tried, $tried);
            }
        }

        Log::info("figures: wanted {$target} ({$intent['kind']}), got {$got}, added {$added}, dropped ".($ai->droppedFigures + $this->droppedFigures), [
            'set' => $set->id, 'questions' => count($questions), 'tried' => $tried,
        ]);

        return $questions;
    }

    /**
     * Questions whose figure lacks a mark the prompt points at – "1 rəqəmi
     * ilə qeyd olunmuş ərazi" on a map with no 1, "M nöqtəsi" on a drawing
     * without M (FigureMarks). Each gets its figure drawn again once, told
     * what is missing; one still without it is dropped (the mix is topped
     * up after), never a question about a mark the student cannot find.
     *
     * @param  list<array<string, mixed>>  $questions
     * @param  array{kind: string, share: float}  $intent
     * @return list<array<string, mixed>>
     */
    private function withMarks(array $questions, OpenRouterService $ai, QuestionSet $set, array $intent, string $language): array
    {
        $missing = fn (array $q, ?array $figure) => FigureMarks::missing((string) $q['prompt'], $figure, array_values((array) ($q['option_figures'] ?? [])));
        $broken = [];
        foreach ($questions as $i => $q) {
            $m = $missing($q, $q['figure'] ?? null);
            if ($m !== []) {
                $broken[$i] = $m;
            }
        }
        if ($broken === []) {
            return $questions;
        }

        $candidates = [];
        foreach ($broken as $i => $m) {
            $candidates[$i] = ['figure_note' => FigureMarks::note($m, $questions[$i]['figure'] ?? null), 'figure_before' => $questions[$i]['figure'] ?? null] + $questions[$i];
        }
        $drawn = $ai->figuresFor($candidates, $intent, $language);
        $keys = array_keys($drawn);
        $redrawn = $this->withFigures(array_map(fn ($i) => ['figure' => $drawn[$i]] + $questions[$i], $keys), $ai, $set);
        foreach ($keys as $n => $i) {
            $figure = $redrawn[$n]['figure'] ?? null;
            if (! empty($figure) && $missing($questions[$i], $figure) === []) {
                Log::info('generation: repaired a figure that lacked the marks its question names', ['set' => $set->id, 'marks' => $broken[$i]]);
                $questions[$i]['figure'] = $figure;
                unset($broken[$i]);
            }
        }
        foreach ($broken as $i => $m) {
            Log::info('generation: dropped a question naming marks its figure does not show', ['set' => $set->id, 'marks' => $m, 'kind' => $questions[$i]['figure']['kind'] ?? null]);
            unset($questions[$i]);
        }

        return array_values($questions);
    }

    /**
     * Questions that point at a figure they do not have, dropped.
     *
     * @param  list<array<string, mixed>>  $questions
     * @return list<array<string, mixed>>
     */
    /**
     * A closed question with more than one right option (30% next to 0.3 and
     * "twice 15%") cannot be saved by any key: it is replaced once by a fresh
     * question, itself checked; one still ambiguous is dropped.
     *
     * @param  list<array<string, mixed>>  $questions
     * @param  callable(list<array<string, mixed>>): list<array<string, mixed>>  $ready
     * @return list<array<string, mixed>>
     */
    private function withoutAmbiguous(array $questions, OpenRouterService $ai, QuestionSet $set, array $spec, array $counts, callable $ready, string $language): array
    {
        // Several right options, or a statistics key no option matches (AnswerChecker::checkStats).
        $isAmbiguous = fn (array $q) => ! empty($q['meta']['ambiguous']) || ! empty($q['meta']['stats_wrong']);
        $bad = array_filter($questions, $isAmbiguous);
        if ($bad === []) {
            return $questions;
        }
        Log::info('generation: replacing questions with more than one right option', [
            'set' => $set->id, 'prompts' => array_map(fn ($q) => mb_substr((string) $q['prompt'], 0, 80), array_values($bad)),
        ]);
        $kept = array_values(array_filter($questions, fn ($q) => ! $isAmbiguous($q)));
        try {
            $refilled = $ready($this->matchMix($ai, $set, $spec, $kept, $counts));
            $old = array_flip(array_map(fn ($q) => (string) $q['prompt'], $kept));
            $new = array_keys(array_filter($refilled, fn ($q) => ! isset($old[(string) $q['prompt']])));
            if ($new !== []) {
                $refilled = app(AnswerChecker::class)->check($refilled, $language, $ai, $set->id, $new);
            }
        } catch (Throwable $e) {
            Log::warning('generation: replacing ambiguous questions failed', ['set' => $set->id, 'error' => $e->getMessage()]);
            $refilled = $kept;
        }

        return array_values(array_filter($refilled, fn ($q) => ! $isAmbiguous($q)));
    }

    private function withoutOrphans(array $questions, QuestionSet $set): array
    {
        return array_values(array_filter($questions, function ($q) use ($set) {
            $has = ! empty($q['figure']) || array_filter($q['option_figures'] ?? []) !== [];
            $prompt = (string) $q['prompt'];
            // "Cədvəldə verilmiş…" with no table in the prompt and no chart or stem-and-leaf drawn: the table is missing.
            $drawnTable = ($q['figure']['kind'] ?? null) === 'chart' || (($q['figure']['kind'] ?? null) === 'stats' && ($q['figure']['plot'] ?? null) === 'stem');
            $tableless = self::refersToTable($prompt) && stripos($prompt, '<table') === false && ! $drawnTable;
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
