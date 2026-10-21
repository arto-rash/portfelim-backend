<?php

namespace App\Jobs;

use App\Models\QuestionSet;
use App\Services\AnswerChecker;
use App\Services\FigurePictures;
use App\Services\OpenRouterService;
use App\Support\FigureImages;
use App\Support\FigureSpec;
use App\Support\InlinePictures;
use App\Support\Machines;
use App\Support\Ohm;
use App\Support\Waves;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

    /**
     * Whether two picture searches ask for the same thing: the same word stems
     * (five letters, so "система"/"системы" match), in any order, in the
     * exam-language part before " | ".
     */
    public static function sameSubject(string $a, string $b): bool
    {
        $stems = function (string $q): array {
            $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim(explode('|', $q)[0])), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $stems = array_unique(array_map(fn ($w) => mb_substr($w, 0, 5), $words));
            sort($stems);

            return $stems;
        };

        return $stems($a) !== [] && $stems($a) === $stems($b);
    }

    /**
     * Whether the teacher's instruction is about figures — then a dropped
     * figure was meant to go. Stems, not words: Azerbaijani drops a vowel
     * (şəkil, şəkli), and endings vary.
     */
    private static function mentionsFigures(string $instruction): bool
    {
        return OpenRouterService::mentionsFigures($instruction);
    }

    public function handle(OpenRouterService $ai): void
    {
        $set = QuestionSet::with('questions')->find($this->questionSetId);
        if (! $set || $set->status !== QuestionSet::STATUS_PROCESSING) {
            return;
        }

        // Pictures in the text go to the model as [[picture N]] markers and come back from them.
        $current = OpenRouterService::questionsForModel($set->questions, false, $inline);

        if ($current === []) {
            $this->giveUp($set, 'This exam has no questions to refine.');

            return;
        }

        $context = [
            'language' => $set->language,
            'topic' => $set->title,
            'subject' => $set->subject,
            'grade' => $set->grade,
            'curriculum' => $set->curriculum,
            'exam' => $set->exam,
            'difficulty' => $set->difficulty,
        ];
        // How many questions of each type the test has; an instruction that
        // says nothing about adding, removing or retyping questions must not
        // change it ("Cavabları ayrı düzəlt" once turned 12 questions into 30).
        $mix = self::mix(array_column($current, 'type'));
        $keepMix = ! self::asksForCountOrTypes($this->instruction);

        try {
            $result = $ai->refineQuestions($current, $this->instruction, $context);
            if ($keepMix && self::mix(array_column($result['questions'], 'type')) !== $mix) {
                Log::info('refine: the rewrite changed the question count or types unasked; trying once more', [
                    'set' => $set->id, 'before' => $mix, 'after' => self::mix(array_column($result['questions'], 'type')),
                ]);
                $result = $ai->refineQuestions($current, $this->instruction."\n\n".self::keepMixNote($mix), $context);
                if (self::mix(array_column($result['questions'], 'type')) !== $mix) {
                    $this->giveUp($set, self::COUNT_KEPT);

                    return;
                }
            }
        } catch (Throwable $e) {
            $this->giveUp($set, $e->getMessage());

            return;
        }

        // Only now is the old exam replaced. Question ids change, which reshuffles
        // the id-seeded display order of matching/ordering items — acceptable,
        // because every one of those questions may have just been rewritten.
        //
        // The model's figures are what the instruction made them: added,
        // changed, removed. Pictures it kept come back as "keep <file>" and
        // are restored as they were; new picture queries are searched now.
        // Only when the instruction says nothing about figures does a figure
        // the model dropped come back, from the question in the same place.
        $before = $set->questions->values();
        $sameCount = count($result['questions']) === $before->count();
        $mentionsFigures = self::mentionsFigures($this->instruction);
        // A translation searches its new pictures in the new language.
        $language = ($result['language'] ?? '') ?: $set->language;
        $pictures = $before->flatMap(fn ($q) => array_filter([$q->figure, $q->answer_figure, ...($q->option_figures ?? [])], fn ($f) => ($f['kind'] ?? null) === 'image'))
            ->keyBy('file');
        $resolve = function (?array $figure, string $answer, ?array $was = null) use ($pictures, $ai, $language) {
            if (($figure['kind'] ?? null) !== 'image_query') {
                return $figure;
            }
            if (str_starts_with($figure['query'], 'keep ')) {
                return $pictures->get(trim(substr($figure['query'], 5)));
            }
            // Asked again for the picture it already has ("пищевод человека схема" for the
            // gullet's picture): the question keeps it rather than get another of the same.
            if (($was['kind'] ?? null) === 'image' && self::sameSubject((string) ($was['query'] ?? ''), $figure['query'])) {
                return $was;
            }

            return FigurePictures::find($figure['query'], $figure['alt'], $ai, $answer, $language);
        };
        foreach ($result['questions'] as $i => $q) {
            // The teacher's pictures back in place — each question keeps its own, even if the model left one out.
            $result['questions'][$i]['prompt'] = InlinePictures::back((string) $q['prompt'], $inline[$i]['prompt'] ?? []);
            if (isset($q['explanation']) || ($inline[$i]['explanation'] ?? []) !== []) {
                $result['questions'][$i]['explanation'] = InlinePictures::back((string) ($q['explanation'] ?? ''), $inline[$i]['explanation'] ?? []);
            }
            $q = $result['questions'][$i];
            $answer = strip_tags((string) $q['answer']);
            // A figure the model drew anew is checked as at generation; one it returned unchanged is the teacher's.
            $checked = function (?array $figure, ?array $was) use ($ai, $q, $language) {
                // Returned as the model was shown it: the teacher's figure stays exactly as it was —
                // its colours, parameters and view, which the model never sees.
                if ($was !== null && ($was['kind'] ?? null) !== 'image' && $figure == OpenRouterService::figureFrom(OpenRouterService::figureForModel($was) + ['slot' => 'question'])) {
                    return $was;
                }
                if ($figure === null || $figure == $was) {
                    return $figure;
                }
                if (($figure['kind'] ?? null) === 'construction') {
                    $figure = $ai->completedConstruction((string) $q['prompt'], OpenRouterService::scaleneConstruction((string) $q['prompt'], $figure));
                }
                if (Machines::misdrawnPulley($figure, (string) $q['prompt'])) {
                    $figure = Machines::pulleyFor((string) $q['prompt']);
                }
                if (($figure['kind'] ?? null) === 'machine') {
                    $figure = Machines::withAskedUnknown($figure, (string) $q['prompt']);
                }
                if (($figure['kind'] ?? null) === 'ohm') {
                    $figure = Ohm::withAskedUnknown($figure, (string) $q['prompt']);
                }
                if (($figure['kind'] ?? null) === 'wave') {
                    $figure = Waves::withoutAnswers($figure, (string) $q['prompt']);
                }
                if ($figure !== null) {
                    $figure = FigureSpec::withUnitsIn($figure, (string) $language);
                }

                return FigureImages::validated($figure);
            };
            $result['questions'][$i]['figure'] = $checked($resolve($q['figure'] ?? null, $answer, $before[$i]->figure ?? null), $before[$i]->figure ?? null);
            $result['questions'][$i]['answer_figure'] = $checked($resolve($q['answer_figure'] ?? null, $answer), $before[$i]->answer_figure ?? null);
            $result['questions'][$i]['option_figures'] = isset($q['option_figures']) ? array_map(fn ($f) => $resolve($f, $answer), $q['option_figures']) : null;
        }
        // New and rewritten questions get the generation's key check; one that
        // came back unchanged keeps its marks (verified, or the teacher's call
        // on a flagged key) and is not asked about again.
        // Options compared as a set: the choices are dealt again on every refine.
        $sorted = function (?array $options) {
            $options ??= [];
            sort($options);

            return $options;
        };
        $changed = [];
        foreach ($result['questions'] as $i => $q) {
            $same = $before->first(fn ($b) => $b->type === $q['type'] && $b->prompt === $q['prompt'] && $b->answer === $q['answer'] && $sorted($b->options) == $sorted($q['options']));
            if ($same === null) {
                $changed[] = $i;
            } else {
                $marks = array_intersect_key($same->meta ?? [], array_flip(['verified', 'key_fixed', 'check_key', 'key_suggestion', 'ambiguous']));
                $result['questions'][$i]['meta'] = array_merge($q['meta'] ?? [], $marks) ?: null;
            }
        }
        try {
            $result['questions'] = app(AnswerChecker::class)->check($result['questions'], $result['language'] ?: ($set->language ?: 'English'), $ai, $set->id, $changed);
        } catch (Throwable $e) {
            Log::warning('refine: answer check failed', ['set' => $set->id, 'error' => $e->getMessage()]);
        }

        $keep = fn (string $field, int $i) => ! $mentionsFigures && $sameCount ? $before[$i]->{$field} : null;

        DB::transaction(function () use ($set, $result, $before, $keep) {
            $set->questions()->delete();

            foreach ($result['questions'] as $i => $q) {
                $set->questions()->create([
                    'type' => $q['type'],
                    'position' => $i + 1,
                    'prompt' => $q['prompt'],
                    'passage' => $q['passage'] ?? null,
                    'figure' => FigureSpec::clean($q['figure'] ?? null) ?? $keep('figure', $i),
                    'options' => $q['options'],
                    'option_figures' => FigureSpec::cleanList($q['option_figures'] ?? null, count($q['options']))
                        ?? (count($q['options']) === count($before[$i]->options ?? []) ? $keep('option_figures', $i) : null),
                    'answer_figure' => FigureSpec::clean($q['answer_figure'] ?? null) ?? $keep('answer_figure', $i),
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
    /** What the page shows (translated) when a rewrite would have changed the questions' number or types unasked. */
    public const COUNT_KEPT = 'refine:count_kept';

    /**
     * Whether the instruction asks for more or fewer questions, or other
     * types: "5 sual əlavə et", "3-cü sualı sil", "hamısı açıq olsun",
     * "убери два вопроса", "add matching questions". Stems at a word start,
     * so "nəsil" is not "sil".
     */
    public static function asksForCountOrTypes(string $instruction): bool
    {
        $stem = '(?<!\p{L})(?:əlavə|elave|artır|artir|azalt|sil|çıxar|cixar|ixtisar|qısalt|qisalt|daha\s+çox|daha\s+az|tip|növ|açıq|aciq|qapalı|qapali|doğru|dogru|yanlış|yanlis|uyğunlaşdır|uygunlasdir|ardıcıl|ardicil|boşluq|bosluq|добав|убер|удал|больше|меньше|сократ|тип|открыт|закрыт|верно|неверно|соответств|порядк|пропуск|add|remove|delete|more\s+(?:\p{L}+\s+)?questions|fewer|less\s+questions|shorten|type|open|closed|true|false|matching|ordering|blank)';

        return preg_match('/'.$stem.'/iu', $instruction) === 1
            // "15 sual olsun", "20 вопросов", "10 questions" – a number of questions, not "3-cü sual".
            || preg_match('/(?<![\d-])\d+\s+(?:sual|test|tapşırıq|вопрос|задани|question|task)/iu', $instruction) === 1;
    }

    /**
     * @param  list<string>  $types
     * @return array<string, int>
     */
    private static function mix(array $types): array
    {
        $mix = array_count_values($types);
        ksort($mix);

        return $mix;
    }

    /** @param  array<string, int>  $mix */
    private static function keepMixNote(array $mix): string
    {
        $parts = [];
        foreach ($mix as $type => $n) {
            $parts[] = "{$n} {$type}";
        }

        return 'KEEP THE SAME QUESTIONS: return exactly '.array_sum($mix).' questions of the same types ('.implode(', ', $parts).'), in the same order. '
            .'This instruction does not ask for more or fewer questions or other types – change only what it asks. '
            .'If it is about how answers are shown (separately, at the end, an answer key), change nothing: the app already prints the test without answers.';
    }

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
