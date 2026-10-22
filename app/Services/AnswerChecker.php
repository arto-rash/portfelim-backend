<?php

namespace App\Services;

use App\Support\Astro;
use App\Support\BareMath;
use App\Support\Buoyancy;
use App\Support\Charges;
use App\Support\ChemMath;
use App\Support\EmForce;
use App\Support\Energy;
use App\Support\Gas;
use App\Support\Heat;
use App\Support\HeatCurve;
use App\Support\Instruments;
use App\Support\Kinematics;
use App\Support\Machines;
use App\Support\Magnets;
use App\Support\MatrixMath;
use App\Support\MotionAndAtoms;
use App\Support\MusicMath;
use App\Support\Ohm;
use App\Support\Optics;
use App\Support\Power;
use App\Support\Pressure;
use App\Support\Sound;
use App\Support\StatsMath;
use App\Support\Vectors;
use App\Support\VennMath;
use App\Support\Waves;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Checks the answer key of a freshly generated exam before the teacher sees it.
 *
 * A model writing "what does this code print?" works the output out in its
 * head and is sometimes wrong — in production one key said 11 where the code
 * prints 9, and none of the four options was 9. So:
 *
 *   1. Python code-output questions are run (PythonRunner) and the key follows
 *      what the code really does: another option, or the true result put in
 *      place of a distractor. Marked meta.verified = "run" (+ key_fixed).
 *   2. The other closed questions are solved once more by the model, without
 *      the key. A confident disagreement is never applied silently: it marks
 *      meta.check_key with the model's suggestion, for the teacher to decide.
 *   3. Explanations that think aloud ("Wait…", "let me re-check") or no
 *      longer match a fixed key are rewritten — in the same call as 2.
 *
 * Best-effort throughout: whatever fails here leaves the questions as they
 * were, and generation goes on.
 */
class AnswerChecker
{
    /** Longer than this, an explanation is working, not an explanation. */
    private const MAX_EXPLANATION = 700;

    private const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    /** Questions per answer-check call; the calls run in parallel. */
    private const BATCH = 5;

    public function __construct(private PythonRunner $runner) {}

    /**
     * @param  list<array<string, mixed>>  $questions  as normalised for saving
     * @param  list<int>|null  $only  the indexes to check (a refine's new or changed questions); null for all
     * @param  (callable(int, int): void)|null  $onProgress  (items checked, items to check) as the model's batches land
     * @return list<array<string, mixed>>
     */
    public function check(array $questions, string $language, OpenRouterService $ai, ?int $setId = null, ?array $only = null, ?callable $onProgress = null): array
    {
        if (! config('services.answer_check.enabled', true)) {
            return $questions;
        }
        $skip = $only === null ? [] : array_diff_key($questions, array_flip($only));

        $stats = ['run' => 0, 'fixed' => 0, 'flagged' => 0, 'explained' => 0];
        // index => what the explanation must say (a fixed key), or '' (rewrite only).
        $explain = [];

        foreach ($questions as $i => $q) {
            if (isset($skip[$i])) {
                continue;
            }
            // A statistics question's key against the number its own data gives.
            if (($q['figure']['kind'] ?? null) === 'stats' || (empty($q['figure']) && StatsMath::dataIn((string) ($q['prompt'] ?? '')) !== null)) {
                $questions[$i] = $q = $this->checkStats($q, $note);
                if ($note !== null) {
                    $stats['fixed']++;
                    $explain[$i] = $note;
                }
            }
            // A music question: its figure never names the answer, and its key is what the notes give.
            if (($q['figure']['kind'] ?? null) === 'music') {
                $questions[$i] = $q = ['figure' => MusicMath::hideAnswer($q['figure'], (string) ($q['prompt'] ?? ''))] + $q;
                $questions[$i] = $q = $this->checkMusic($q, $note);
                if ($note !== null) {
                    $stats['fixed']++;
                    $explain[$i] = $note;
                }
            }
            // A chemistry key never shows an equation that does not balance.
            $questions[$i] = $q = $this->checkEquations($q);
            // A count read off a Venn figure's numbers.
            if (($q['figure']['kind'] ?? null) === 'venn') {
                $questions[$i] = $q = $this->checkVennCount($q, $note);
                if ($note !== null) {
                    $stats['fixed']++;
                    $explain[$i] = $note;
                }
            }
            // A throw's height, range or flight time, or a v–t graph's shaded distance, against the figure's own numbers.
            if (in_array($q['figure']['kind'] ?? null, ['projectile', 'motion', 'machine', 'wave', 'optics', 'heating', 'pressure', 'ohm', 'energy', 'buoyancy', 'gas', 'charges', 'oscillation', 'nucleus', 'collision', 'circular', 'instrument', 'emforce', 'power', 'sound', 'heat', 'vectors', 'earth', 'sky', 'kepler'], true)) {
                $questions[$i] = $q = match ($q['figure']['kind']) {
                    'machine' => $this->checkMachine($q, $note),
                    'wave', 'optics', 'heating', 'pressure', 'ohm', 'energy', 'buoyancy', 'gas', 'charges', 'oscillation', 'nucleus', 'collision', 'circular', 'instrument', 'emforce', 'power', 'sound', 'heat', 'vectors', 'earth', 'sky', 'kepler' => $this->checkLight($q, $note),
                    default => $this->checkKinematics($q, $note),
                };
                if ($note !== null) {
                    $stats['fixed']++;
                    $explain[$i] = $note;
                }
            }
            // A chemistry calculation's key against the value worked out from its givens.
            $questions[$i] = $q = $this->checkChemistry($q, $note);
            if ($note !== null) {
                $stats['fixed']++;
                $explain[$i] = $note;
            }
            // A matrix question's key against the value computed from its matrices.
            if (str_contains((string) ($q['prompt'] ?? ''), '\\begin{')) {
                $questions[$i] = $q = $this->checkMatrix($q, $note);
                if ($note !== null) {
                    $stats['fixed']++;
                    $explain[$i] = $note;
                }
            }
            try {
                $questions[$i] = $this->runCode($q, $note);
                if ($note !== null) {
                    $stats['run']++;
                    if (! empty($questions[$i]['meta']['key_fixed'])) {
                        $stats['fixed']++;
                        $explain[$i] = $note;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('answer check: run failed', ['set' => $setId, 'error' => $e->getMessage()]);
            }
        }

        try {
            $questions = $this->review($questions, $explain, $language, $ai, $stats, $skip, $onProgress);
        } catch (Throwable $e) {
            Log::warning('answer check: review failed', ['set' => $setId, 'error' => $e->getMessage()]);
            // No explanation beats one written for the old key, or one arguing with itself.
            foreach ($questions as $i => $q) {
                if (isset($explain[$i]) || (! isset($skip[$i]) && self::badExplanation($q['explanation'] ?? null))) {
                    $questions[$i]['explanation'] = null;
                }
            }
        }

        Log::info('answer check', ['set' => $setId] + $stats);

        return $questions;
    }

    /**
     * A statistics question asking one measure (median, Q3, the shaded share…)
     * checked against the value its figure's data gives: the drawing computes
     * it exactly, so the key must agree. The figure also stops writing that
     * value on itself. A key that disagrees moves to the option that agrees;
     * with no such option the question is marked to be replaced
     * (meta.stats_wrong). $note is set when the key was moved.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkStats(array $q, ?string &$note = null): array
    {
        $note = null;
        $prompt = (string) ($q['prompt'] ?? '');
        $drawn = ($q['figure']['kind'] ?? null) === 'stats';
        // The numbers the question is about: its figure's, or the ones it writes out.
        $figure = $drawn ? $q['figure'] : (($data = StatsMath::dataIn($prompt)) !== null ? ['kind' => 'stats', 'plot' => 'dot', 'data' => $data] : null);
        if ($figure === null) {
            return $q;
        }
        // "Which of the two histograms…?" over one drawing: the other one is missing.
        if ($drawn && count($figure['groups'] ?? []) < 2 && StatsMath::comparesDisplays($prompt)) {
            $q['meta']['stats_wrong'] = true;
            Log::info('answer check: stats question compares displays the figure does not draw', ['prompt' => mb_substr($prompt, 0, 80)]);

            return $q;
        }
        $type = $q['type'] ?? '';
        if ($type === 'mcq' && ($data = StatsMath::dataOf($figure)) !== null && ($judged = $this->checkStatements($q, $data, $note)) !== null) {
            return $judged;
        }
        $name = StatsMath::asked($prompt);
        if ($name === null) {
            return $q;
        }
        // A named distribution's probability is read to the table's four digits.
        if ($name === 'percent' && ! in_array($figure['dist'] ?? 'normal', ['normal', 'skew'], true)) {
            $name = 'prob';
        }
        if ($drawn) {
            $q['figure'] = StatsMath::hideAnswer($q['figure'], $name);
        }
        $value = StatsMath::measure($figure, $name);
        $written = StatsMath::numberIn((string) ($q['answer'] ?? ''));
        if ($value === null || $written === null || ! in_array($type, ['mcq', 'fill_blank'], true)) {
            return $q;
        }
        // A table probability is written as one (0.1172), a critical value to three places.
        $fmt = match ($name) {
            'prob' => rtrim(rtrim(number_format($value / 100, 4, '.', ''), '0'), '.'),
            'critical' => rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.'),
            default => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'),
        };
        if (StatsMath::matches($written, $value, $name)) {
            $q['meta']['verified'] = 'stats';

            return $q;
        }
        $right = $type === 'mcq'
            ? array_values(array_filter((array) ($q['options'] ?? []), fn ($o) => ($n = StatsMath::numberIn((string) $o)) !== null && StatsMath::matches($n, $value, $name)))
            : [];
        if (count($right) === 1) {
            $q['answer'] = $right[0];
            $q = self::settled($q);
            $note = "The data gives {$name} = {$fmt}.";
            Log::info('answer check: stats key fixed', ['measure' => $name, 'value' => $fmt]);
        } elseif ($type === 'fill_blank') {
            $q['answer'] = $fmt;
            $q['meta']['accept'] = array_values(array_unique([$fmt, str_replace('.', ',', $fmt)]));
            $q = self::settled($q);
            $note = "The data gives {$name} = {$fmt}.";
            Log::info('answer check: stats blank fixed', ['measure' => $name, 'value' => $fmt]);
        } else {
            $q['meta']['stats_wrong'] = true;
            Log::info('answer check: stats key wrong, no option right', ['measure' => $name, 'value' => $fmt]);
        }

        return $q;
    }

    /**
     * The key's chemical equations (\ce{… -> …}) must balance — atoms and
     * charge; one that does not marks the question to be replaced, unless the
     * question is about an equation that does not balance.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkEquations(array $q): array
    {
        // "The reaction below" with no reaction written: nothing to answer from.
        $said = ExamRequestInterpreter::fold(strip_tags((string) ($q['prompt'] ?? '')));
        if (preg_match('/(*UCP)\b(asagidaki|verilmis|bu) (kimyevi )?(reaksiya|tenlik)|следующ\w* (реакци|уравнен)|данн\w* (реакци|уравнен)|the (following|given) (reaction|equation)/u', $said)
            && ! str_contains((string) ($q['prompt'] ?? ''), '\\ce') && ! str_contains((string) ($q['prompt'] ?? ''), '->') && ! str_contains((string) ($q['prompt'] ?? ''), '→')) {
            $q['meta']['stats_wrong'] = true;
            Log::info('answer check: question points to a reaction it does not write', ['prompt' => mb_substr((string) $q['prompt'], 0, 80)]);

            return $q;
        }
        $key = (string) ($q['answer'] ?? '');
        if (! str_contains($key, '\\ce') || ! in_array($q['type'] ?? '', ['mcq', 'fill_blank', 'open'], true)) {
            return $q;
        }
        $t = ExamRequestInterpreter::fold(strip_tags((string) ($q['prompt'] ?? '')));
        if (preg_match('/(*UCP)balans|bərabərləşdir|berabe?rlesdir|tenlesdir|не уравн|неуравн|not balanced|unbalanced|imbalanced/u', $t)) {
            return $q;
        }
        foreach (ChemMath::equationsIn($key) as $eq) {
            if (ChemMath::balanced($eq) === false) {
                $q['meta']['stats_wrong'] = true;
                Log::info('answer check: chemistry key equation does not balance', ['equation' => $eq]);
                break;
            }
        }

        return $q;
    }

    /**
     * A count asked about a Venn figure with numbers in its parts (only A,
     * both, neither, A in all, at least one, everyone), checked against the
     * sum of those numbers: a key that agrees is verified, one that does not
     * moves to the one option that agrees, a blank gets the number, and with
     * no right option the question is replaced. $note is set when changed.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkVennCount(array $q, ?string &$note = null): array
    {
        $note = null;
        $type = $q['type'] ?? '';
        if (! in_array($type, ['mcq', 'fill_blank'], true) || ($value = VennMath::count($q['figure'] ?? [], (string) ($q['prompt'] ?? ''))) === null) {
            return $q;
        }
        $written = StatsMath::numberIn((string) ($q['answer'] ?? ''));
        if ($written === null) {
            return $q;
        }
        $fmt = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        if (abs($written - $value) < 1e-9) {
            $q['meta']['verified'] = 'calc';

            return $q;
        }
        $right = $type === 'mcq' ? array_values(array_filter((array) ($q['options'] ?? []), fn ($o) => ($n = StatsMath::numberIn((string) $o)) !== null && abs($n - $value) < 1e-9)) : [];
        if (count($right) === 1) {
            $q['answer'] = $right[0];
            $q = self::settled($q, 'calc');
            $note = "The numbers in the diagram give {$fmt}.";
        } elseif ($type === 'fill_blank') {
            $q['answer'] = $fmt;
            $q['meta']['accept'] = [$fmt];
            $q = self::settled($q, 'calc');
            $note = "The numbers in the diagram give {$fmt}.";
        } else {
            $q['meta']['stats_wrong'] = true;
        }
        Log::info('answer check: venn count', ['value' => $fmt, 'fixed' => $note !== null, 'prompt' => mb_substr((string) $q['prompt'], 0, 120)]);

        return $q;
    }

    /**
     * A school chemistry calculation — molar mass, moles, mass, gas volume,
     * particles, mass fraction, an amount from an equation, an atom's
     * protons, neutrons, electrons or mass number — checked against the
     * value ChemMath works out from the question's own givens. A key that
     * agrees is marked verified; one that does not moves to the one option
     * that agrees, a blank gets the value, and with no right option the
     * question is marked to be replaced. A question ChemMath cannot read for
     * sure is left as it is. $note is set when the key was changed.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkChemistry(array $q, ?string &$note = null): array
    {
        $note = null;
        $type = $q['type'] ?? '';
        if (! in_array($type, ['mcq', 'fill_blank', 'open'], true) || ($solved = ChemMath::solve((string) ($q['prompt'] ?? ''))) === null) {
            return $q;
        }
        ['value' => $value, 'name' => $name] = $solved;
        // An open question's model answer is worked text: never rewritten, only flagged for the teacher
        // when none of its numbers is the calculation's.
        if ($type === 'open') {
            return self::flagOpenChemistry($q, $value, $name);
        }
        $written = ChemMath::number((string) ($q['answer'] ?? ''));
        if ($written === null) {
            return $q;
        }
        if (ChemMath::matches($written, $value, $name)) {
            $q['meta']['verified'] = 'calc';

            return $q;
        }
        // Off by a thousand: millilitres, milligrams, kilograms — a unit, not a slip this check can judge.
        if (ChemMath::matches($written / 1000, $value, $name) || ChemMath::matches($written * 1000, $value, $name)) {
            return $q;
        }
        $fmt = $name === 'particles'
            ? str_replace('.', ',', rtrim(rtrim(number_format($value / 10 ** floor(log10($value)), 3, '.', ''), '0'), '.')).'·10^'.(int) floor(log10($value))
            : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        $right = $type === 'mcq'
            ? array_values(array_filter((array) ($q['options'] ?? []), fn ($o) => ($n = ChemMath::number((string) $o)) !== null && ChemMath::matches($n, $value, $name)))
            : [];
        if (count($right) === 1) {
            $q['answer'] = $right[0];
            $q = self::settled($q, 'calc');
            $note = "The calculation gives {$fmt}.";
            Log::info('answer check: chemistry key fixed', ['asked' => $name, 'value' => $fmt, 'prompt' => mb_substr((string) $q['prompt'], 0, 120)]);
        } elseif ($type === 'fill_blank' && $name !== 'particles') {
            $q['answer'] = $fmt;
            $q['meta']['accept'] = array_values(array_unique([$fmt, str_replace('.', ',', $fmt)]));
            $q = self::settled($q, 'calc');
            $note = "The calculation gives {$fmt}.";
            Log::info('answer check: chemistry blank fixed', ['asked' => $name, 'value' => $fmt, 'prompt' => mb_substr((string) $q['prompt'], 0, 120)]);
        } else {
            $q['meta']['stats_wrong'] = true;
            Log::info('answer check: chemistry key wrong, no option right', ['asked' => $name, 'value' => $fmt, 'prompt' => mb_substr((string) $q['prompt'], 0, 120)]);
        }

        return $q;
    }

    /**
     * An open chemistry question whose model answer never reaches the value
     * the givens give: the teacher is shown the right value (check_key), as
     * when the AI's second look disagrees; the answer itself stays as written.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private static function flagOpenChemistry(array $q, float $value, string $name): array
    {
        preg_match_all('/\d+(?:[.,]\d+)?(?:\s*·\s*10\s*\^\s*\(?-?\d+)?/u', str_replace(['\\cdot', '\\times', '×', '{', '}'], ['·', '·', '·', '', ''], strip_tags((string) ($q['answer'] ?? ''))), $m);
        $numbers = array_filter(array_map(fn ($x) => ChemMath::number($x), $m[0]), fn ($n) => $n !== null);
        if ($numbers === [] || array_filter($numbers, fn ($n) => ChemMath::matches($n, $value, $name)) !== []) {
            return $q;
        }
        $fmt = $name === 'particles'
            ? str_replace('.', ',', rtrim(rtrim(number_format($value / 10 ** floor(log10($value)), 3, '.', ''), '0'), '.')).'·10^'.(int) floor(log10($value))
            : str_replace('.', ',', rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'));
        $ru = preg_match('/\p{Cyrillic}/u', (string) ($q['prompt'] ?? ''));
        $q['meta']['check_key'] = true;
        $q['meta']['key_suggestion'] = $ru ? "По расчёту ответ: {$fmt}." : "Hesablamaya görə cavab: {$fmt}.";
        Log::info('answer check: open chemistry answer disagrees', ['asked' => $name, 'value' => $fmt, 'prompt' => mb_substr((string) $q['prompt'], 0, 120)]);

        return $q;
    }

    /**
     * A music question checked against its figure: a note's name, an
     * interval, a chord, a key, beats — as MusicMath::judge works them out
     * from the notes drawn. A key that disagrees moves to the one option that
     * agrees; with none (or two) the question is marked to be replaced; a
     * blank gets the right name. $note is set when the key was changed.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkMusic(array $q, ?string &$note = null): array
    {
        $note = null;
        $figure = $q['figure'] ?? null;
        $prompt = (string) ($q['prompt'] ?? '');
        $type = $q['type'] ?? '';
        // Notes written as the answer are graded as notes, not read as a name.
        if (! is_array($figure) || ! in_array($type, ['mcq', 'fill_blank'], true) || isset($q['meta']['music_input']) || MusicMath::asked($prompt) === null) {
            return $q;
        }
        $lang = preg_match('/\p{Cyrillic}/u', $prompt) ? 'ru' : 'az';
        if ($type === 'fill_blank') {
            $verdict = MusicMath::judge($figure, $prompt, (string) ($q['answer'] ?? ''));
            if ($verdict === true) {
                $q['meta']['verified'] = 'music';
            } elseif ($verdict === false && ($right = MusicMath::expected($figure, $prompt, $lang)) !== null) {
                $q['answer'] = $right;
                $q = self::settled($q, 'music');
                $note = "The notes drawn give: {$right}.";
                Log::info('answer check: music blank fixed', ['answer' => $right]);
            }

            return $q;
        }
        $options = array_values(array_map('strval', (array) ($q['options'] ?? [])));
        $verdicts = array_map(fn ($o) => MusicMath::judge($figure, $prompt, $o), $options);
        if (count(array_filter($verdicts, fn ($v) => $v !== null)) < 2) {
            return $q;
        }
        $hits = array_keys(array_filter($verdicts, fn ($v) => $v === true));
        $key = array_search((string) ($q['answer'] ?? ''), $options, true);
        if (count($hits) === 1) {
            if ($hits[0] !== $key) {
                $q['answer'] = $options[$hits[0]];
                $q = self::settled($q, 'music');
                $note = 'Worked out from the notes drawn, the right option is: '.$options[$hits[0]];
                Log::info('answer check: music key fixed', ['answer' => $options[$hits[0]]]);
            } else {
                $q['meta']['verified'] = 'music';
            }
        } elseif (count($hits) > 1 || ($key !== false && $verdicts[$key] === false)) {
            // Two right options, or a wrong key with no right option to move to: replace the question.
            $q['meta']['stats_wrong'] = true;
            Log::info('answer check: music key wrong', ['hits' => count($hits), 'prompt' => mb_substr($prompt, 0, 80)]);
        }

        return $q;
    }

    /**
     * "Which statement is (not) true?" and "how do mean, median and mode
     * compare?" checked option by option against the data. The key must be
     * the only option that is true (or, asked for the false one, the only one
     * false). A key another option clearly beats moves there; two right
     * options mark the question to be replaced. Null when the options are not
     * statements we can check, so the one-measure check runs instead.
     *
     * @param  array<string, mixed>  $q
     * @param  list<float|int>  $data
     * @return array<string, mixed>|null
     */
    private function checkStatements(array $q, array $data, ?string &$note): ?array
    {
        $options = array_values(array_map('strval', (array) ($q['options'] ?? [])));
        if (count($options) < 2) {
            return null;
        }
        $verdicts = array_map(fn ($o) => StatsMath::statement($o, $data), $options);
        $known = array_filter($verdicts, fn ($v) => $v !== null);
        if (count($known) < 2) {
            return null;
        }
        $t = ExamRequestInterpreter::fold(strip_tags((string) $q['prompt']));
        $wantFalse = preg_match('/dogru (deyil|olmayan)|yanlis(dir)?\b|sehv(dir)?\b|неверн|не (является )?верн|ошибочн|not true|false|incorrect/u', $t) === 1;
        $target = ! $wantFalse;
        $hits = array_keys(array_filter($verdicts, fn ($v) => $v === $target));
        $key = array_search((string) ($q['answer'] ?? ''), $options, true);
        $unknown = count($verdicts) - count($known);

        if (count($hits) >= 2) {
            $q['meta']['stats_wrong'] = true;
            Log::info('answer check: stats statements, several right', ['prompt' => mb_substr((string) $q['prompt'], 0, 80)]);

            return $q;
        }
        if (count($hits) === 1 && $unknown === 0) {
            if ($hits[0] !== $key) {
                $q['answer'] = $options[$hits[0]];
                $note = 'Checked against the data, the right option is: '.$options[$hits[0]];
                Log::info('answer check: stats statement key fixed');
            }
            $q = $hits[0] !== $key ? self::settled($q) : $q;
            $q['meta']['verified'] = 'stats';

            return $q;
        }
        // The key itself is known to be wrong, and no option can take its place for sure.
        if ($key !== false && ($verdicts[$key] ?? null) === ! $target) {
            $q['meta']['stats_wrong'] = true;
            Log::info('answer check: stats statement key wrong', ['prompt' => mb_substr((string) $q['prompt'], 0, 80)]);

            return $q;
        }

        return $q;
    }

    /**
     * A matrix question (determinant, inverse, product, rank…) checked against
     * the value computed from the matrices it writes. A key that disagrees
     * moves to the one option that agrees; with none (or two) the question is
     * marked to be replaced (meta.stats_wrong, the same path as statistics).
     * A blank gets the computed value, in LaTeX and as [[…]] for typing.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkMatrix(array $q, ?string &$note = null): array
    {
        $note = null;
        $type = $q['type'] ?? '';
        if (! in_array($type, ['mcq', 'fill_blank'], true) || ($asked = MatrixMath::asked((string) ($q['prompt'] ?? ''))) === null) {
            return $q;
        }
        $shown = $asked['kind'] === 'number' ? MatrixMath::format($asked['value']) : '$'.MatrixMath::latex($asked['value']).'$';
        if (MatrixMath::equals((string) ($q['answer'] ?? ''), $asked) === true) {
            $q['meta']['verified'] = 'calc';

            return $q;
        }
        if ($type === 'fill_blank') {
            $q['answer'] = $shown;
            $q['meta']['accept'] = $asked['kind'] === 'number'
                ? array_values(array_unique([$shown, str_replace('/', ':', $shown)]))
                : [MatrixMath::brackets($asked['value'])];
            $q = self::settled($q, 'calc');
            $note = "Computed from the matrices, the answer is {$shown}.";
            Log::info('answer check: matrix blank fixed');

            return $q;
        }
        $options = array_values(array_map('strval', (array) ($q['options'] ?? [])));
        $verdicts = array_map(fn ($o) => MatrixMath::equals($o, $asked), $options);
        $hits = array_keys(array_filter($verdicts, fn ($v) => $v === true));
        if (count($hits) === 1) {
            $q['answer'] = $options[$hits[0]];
            $q = self::settled($q, 'calc');
            $note = 'Computed from the matrices, the right option is: '.$options[$hits[0]];
            Log::info('answer check: matrix key fixed');
        } elseif (count($hits) > 1 || ! in_array(null, $verdicts, true)) {
            $q['meta']['stats_wrong'] = true;
            Log::info('answer check: matrix key wrong, no single option right', ['prompt' => mb_substr((string) $q['prompt'], 0, 80)]);
        }

        return $q;
    }

    /**
     * A kinematics question checked against its figure: a throw's highest
     * point, range or flight time (when the drawing is the problem's throw),
     * or the distance a v–t graph's shaded area stands for. The figure stops
     * writing the asked value on itself; a key that disagrees moves to the
     * option that agrees, a blank gets the number, and with no right option
     * the question is marked to be replaced. $note is set when changed.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkKinematics(array $q, ?string &$note = null): array
    {
        $note = null;
        $prompt = (string) ($q['prompt'] ?? '');
        $figure = $q['figure'] ?? [];
        $value = null;
        if (($throw = Kinematics::throwOf($figure, $prompt)) !== null && ($asked = Kinematics::asked($prompt)) !== null) {
            $q['figure'] = Kinematics::hideAnswer($figure, $asked);
            $value = Kinematics::value($throw, $asked);
        } elseif (($read = Kinematics::graphValue($figure, $prompt)) !== null) {
            $value = $read;
        } elseif (Kinematics::asksDistance($prompt) && ($d = Kinematics::shadedDistance($figure)) !== null) {
            $value = abs($d);
        }
        if ($value === null) {
            return $q;
        }

        return $this->keyAgainst($q, $value, false, "The motion's own numbers give", 'kinematics', $note);
    }

    /**
     * A simple-machine question checked against its figure: what the drawing
     * marks "?" (a lever's force or arm, a pulley's pull or load, a spring's
     * k, stretch or force), worked out so the machine balances — when the
     * problem's numbers are the drawing's. As checkKinematics otherwise.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkMachine(array $q, ?string &$note = null): array
    {
        $note = null;
        $figure = $q['figure'] ?? [];
        if (($value = Machines::value($figure)) === null || ! Machines::matchesPrompt($figure, (string) ($q['prompt'] ?? ''))) {
            return $q;
        }

        return $this->keyAgainst($q, $value, Machines::isLength($figure), "The machine's own numbers give", 'machine', $note, Machines::isMass($figure) ? Machines::g($figure) : null);
    }

    /**
     * A wave, light or heating-curve question checked against its figure:
     * the wave's λ, A, T, f or v; a refraction or critical angle, a prism's
     * deviation, the image a lens makes; the temperature or duration of the
     * change of state a question names. Only when the problem's numbers are
     * the drawing's. As checkKinematics otherwise.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function checkLight(array $q, ?string &$note = null): array
    {
        $note = null;
        $figure = $q['figure'] ?? [];
        $prompt = (string) ($q['prompt'] ?? '');
        $value = null;
        $isLength = false;
        switch ($figure['kind'] ?? null) {
            case 'wave':
                $value = Waves::value($figure);
                $isLength = Waves::isLength($figure);
                if (! self::gives($prompt, Waves::givens($figure))) {
                    return $q;
                }
                break;
            case 'optics':
                $value = Optics::value($figure);
                if (! self::gives($prompt, array_map(fn ($v) => [$v, 'n'], Optics::givens($figure)))) {
                    return $q;
                }
                // A virtual image's distance is often written without its sign.
                if ($value !== null && $value < 0 && ($written = StatsMath::numberIn((string) ($q['answer'] ?? ''))) !== null && $written > 0) {
                    $value = abs($value);
                }
                break;
            case 'heating':
                $value = HeatCurve::asked($figure, $prompt);
                break;
            case 'oscillation':
            case 'nucleus':
            case 'collision':
            case 'circular':
                $facts = MotionAndAtoms::facts($figure);
                $value = $facts['value'];
                if (! self::gives($prompt, array_map(fn ($v) => [(float) $v, 'n'], $facts['givens']))) {
                    return $q;
                }
                break;
            case 'emforce':
            case 'power':
            case 'sound':
            case 'heat':
            case 'vectors':
                $facts = match ($figure['kind']) {
                    'emforce' => EmForce::facts($figure), 'power' => Power::facts($figure), 'sound' => Sound::facts($figure),
                    'heat' => Heat::facts($figure), default => Vectors::facts($figure),
                };
                $value = $facts['value'];
                if (! self::gives($prompt, array_map(fn ($v) => [(float) $v, 'n'], $facts['givens']))) {
                    return $q;
                }
                break;
            case 'earth':
            case 'sky':
            case 'kepler':
                // Only what is one number (degrees, AU, years, hours apart); never a clock's time or a day's length.
                $facts = Astro::facts($figure);
                $value = $facts['value'];
                if ($value === null || ! self::gives($prompt, array_map(fn ($v) => [(float) $v, 'n'], $facts['givens']))) {
                    return $q;
                }
                break;
            case 'instrument':
                // The reading is the drawing itself: no givens to match.
                $value = Instruments::value($figure);
                break;
            case 'charges':
                $value = Charges::value($figure);
                $c = (array) ($figure['charges'] ?? []);
                // Charges given as numbers (their size, sign aside), and their distance unless asked; plates' U and d.
                $givens = ($figure['setup'] ?? '') === 'plates'
                    ? [[(float) ($figure['voltage'] ?? 0), 'n'], [(float) ($figure['gap'] ?? 0), 'n']]
                    : array_merge(array_map(fn ($q) => [abs((float) $q['q']), 'n'], array_slice($c, 0, 2)), ($figure['unknown'] ?? '') !== 'r' ? [[(float) Charges::facts($figure)['r'], 'n']] : []);
                if (! self::gives($prompt, $givens)) {
                    return $q;
                }
                break;
            case 'pressure':
            case 'ohm':
            case 'energy':
            case 'buoyancy':
            case 'gas':
                [$value, $givens, $isLength] = match ($figure['kind']) {
                    'buoyancy' => [Buoyancy::value($figure), Buoyancy::givens($figure), false],
                    'gas' => [Gas::value($figure), Gas::givens($figure), false],
                    'pressure' => [Pressure::value($figure), Pressure::givens($figure), Pressure::isLength($figure)],
                    'ohm' => [Ohm::value($figure), Ohm::givens($figure), false],
                    default => [Energy::value($figure), Energy::givens($figure), str_starts_with((string) ($figure['unknown'] ?? ''), 'h')],
                };
                if (! self::gives($prompt, $givens)) {
                    return $q;
                }
                break;
        }
        if ($value === null) {
            return $q;
        }

        return $this->keyAgainst($q, $value, $isLength, "The drawing's own numbers give", (string) $figure['kind'], $note);
    }

    /**
     * Whether a problem's text gives every number: a length in m or cm, any
     * other as it is.
     *
     * @param  list<array{0: float, 1: string}>  $givens
     */
    private static function gives(string $prompt, array $givens): bool
    {
        $numbers = array_map(fn ($n) => (float) str_replace(',', '.', $n), preg_match_all('/\d+(?:[.,]\d+)?/', $prompt, $m) ? $m[0] : []);
        foreach ($givens as [$v, $kind]) {
            $forms = $kind === 'len' ? [$v, $v * 100] : [$v];
            $found = false;
            foreach ($numbers as $n) {
                foreach ($forms as $w) {
                    $found = $found || abs($n - $w) < 1e-6;
                }
            }
            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /**
     * The key of a question whose answer is one number worked out by code: a
     * key that agrees is verified, one that does not moves to the one option
     * that agrees, a blank gets the number, and with no right option the
     * question is marked to be replaced. A length may be written in
     * centimetres, a load given as a mass in kg (value / g). $note is set
     * when the key changed.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private function keyAgainst(array $q, float $value, bool $isLength, string $says, string $what, ?string &$note, ?float $massG = null): array
    {
        $note = null;
        $type = $q['type'] ?? '';
        if (! in_array($type, ['mcq', 'fill_blank'], true) || ($written = StatsMath::numberIn((string) ($q['answer'] ?? ''))) === null) {
            return $q;
        }
        $fmt = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
        $near = fn (float $n, float $v) => abs($n - $v) <= max(0.051, abs($v) * 0.015);
        $same = fn (float $n) => $near($n, $value) || ($isLength && $near($n, $value * 100)) || ($massG !== null && $near($n, $value / $massG));
        if ($massG !== null) {
            $fmt = rtrim(rtrim(number_format($value / $massG, 3, '.', ''), '0'), '.');
        }
        if ($same($written)) {
            $q['meta']['verified'] = 'calc';

            return $q;
        }
        $right = $type === 'mcq' ? array_values(array_filter((array) ($q['options'] ?? []), fn ($o) => ($n = StatsMath::numberIn((string) $o)) !== null && $same($n))) : [];
        if (count($right) === 1) {
            $q['answer'] = $right[0];
            $q = self::settled($q, 'calc');
            $note = "{$says} {$fmt}.";
        } elseif ($type === 'fill_blank') {
            $q['answer'] = $fmt;
            $q['meta']['accept'] = [$fmt];
            $q = self::settled($q, 'calc');
            $note = "{$says} {$fmt}.";
        } else {
            $q['meta']['stats_wrong'] = true;
        }
        Log::info("answer check: {$what}", ['value' => $fmt, 'fixed' => $note !== null, 'prompt' => mb_substr((string) ($q['prompt'] ?? ''), 0, 120)]);

        return $q;
    }

    /**
     * A key the data settled: marked fixed and verified, and any earlier
     * "check this key" note dropped, since the data has answered it.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private static function settled(array $q, string $how = 'stats'): array
    {
        $q['meta']['key_fixed'] = true;
        $q['meta']['verified'] = $how;
        unset($q['meta']['check_key'], $q['meta']['key_suggestion'], $q['meta']['stats_wrong']);

        return $q;
    }

    // ---- 1. Running the code -------------------------------------------------

    /**
     * The question with its key checked against the code's real output, or
     * unchanged when it is not a runnable code-output question. $note is set
     * when the code ran and was compared: what the explanation must say.
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    public function runCode(array $q, ?string &$note = null): array
    {
        $note = null;
        $type = $q['type'] ?? '';
        if (! in_array($type, ['mcq', 'fill_blank', 'open'], true) || ! empty($q['option_figures'])) {
            return $q;
        }
        $prompt = (string) ($q['prompt'] ?? '');
        $code = self::snippet($prompt);
        if ($code === null) {
            return $q;
        }
        $words = (string) preg_replace('/```.*?```/s', ' ', $prompt);
        if (! self::asksForResult($words)) {
            return $q;
        }

        $var = self::namedVariable($words);
        $run = $this->runner->run($code, $var);
        if (($run['status'] ?? null) !== 'ok') {
            return $q;
        }

        $stdout = rtrim((string) ($run['stdout'] ?? ''), "\n");
        $error = $run['error'] ?? null;
        if (is_string($error) && $error !== '') {
            // Output printed before the error makes "what is printed" a two-part answer: not ours to judge.
            if ($stdout !== '' && ! self::asksForError($words)) {
                return $q;
            }
            $result = $error;
            $isError = true;
        } elseif ($var !== null) {
            if ($stdout !== '' || ! is_string($run['value'] ?? null)) {
                return $q;
            }
            $result = (string) $run['value'];
            $isError = false;
        } else {
            if ($stdout === '') {
                return $q;
            }
            $result = $stdout;
            $isError = false;
        }

        $fixed = match ($type) {
            'mcq' => $this->fixChoice($q, $result, $isError, self::asksForError($words)),
            default => $this->fixText($q, $result, $isError),
        };
        if ($fixed === null) {
            return $q;
        }

        $fixed['meta'] = array_merge($fixed['meta'] ?? [], ['verified' => 'run']);
        if ($fixed['answer'] !== $q['answer']) {
            $fixed['meta']['key_fixed'] = true;
        }
        $note = $isError
            ? "Running the code raises {$result}."
            : ($var !== null ? "After running the code, `{$var}` is {$result}." : "Running the code prints:\n{$result}");

        return $fixed;
    }

    /**
     * An mcq keyed to the real result: the option that says it, or the result
     * written into the options. Null when the options cannot be matched
     * safely (two candidates, a boolean in words, a long output).
     *
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>|null
     */
    private function fixChoice(array $q, string $result, bool $isError, bool $errorQuestion): ?array
    {
        $options = array_values($q['options']);
        $key = array_search($q['answer'], $options, true);
        if ($key === false) {
            return null;
        }

        if ($isError) {
            $hits = array_keys(array_filter($options, fn ($o) => preg_match('/\b'.preg_quote($result, '/').'\b/', (string) $o) === 1));
            if (count($hits) > 1) {
                return null;
            }
            $at = $hits[0] ?? null;
            if ($at === null && ! $errorQuestion) {
                return null;
            }
        } else {
            $at = self::matchOption($options, $result);
            if ($at === false) {
                return null;
            }
        }

        if ($at === $key) {
            return $q;
        }

        if ($at !== null) {
            // The true result is another option: it takes the key's place, so the dealt letters stay as they were.
            [$options[$key], $options[$at]] = [$options[$at], $options[$key]];
        } else {
            $text = self::asOption($result, $options);
            if ($text === null) {
                return null;
            }
            // Not among the options: the result goes where the key was, and the
            // old key — a plausible mistake — replaces the weakest distractor.
            $drop = self::distractorToDrop($options, $key, $result);
            if ($drop === null) {
                return null;
            }
            $options[$drop] = $options[$key];
            $options[$key] = $text;
        }

        $q['options'] = $options;
        $q['answer'] = $options[$key];

        return $q;
    }

    /**
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>|null
     */
    private function fixText(array $q, string $result, bool $isError): ?array
    {
        $answer = (string) $q['answer'];
        $flat = self::flat($result);

        if ($q['type'] === 'fill_blank') {
            foreach ([$answer, ...($q['meta']['accept'] ?? [])] as $a) {
                if (self::same((string) $a, $result)) {
                    return $q;
                }
            }
            if (mb_strlen($flat) > 200) {
                return null;
            }
            $q['answer'] = $flat;
            unset($q['meta']['accept']);

            return $q;
        }

        // open: a model answer in prose is right when it states the result.
        $prose = self::flat(str_replace('`', '', $answer));
        if (self::same($answer, $result) || preg_match('/(?<![\w.])'.preg_quote($flat, '/').'(?![\w.])/u', $prose) === 1) {
            return $q;
        }
        if (mb_strlen($flat) > 500) {
            return null;
        }
        $q['answer'] = $isError ? $result : (str_contains($result, "\n") ? "```\n{$result}\n```" : $flat);

        return $q;
    }

    /** The one ```python block in a prompt, or null. */
    public static function snippet(string $prompt): ?string
    {
        if (preg_match_all('/```(?:python3?|py)[ \t]*\r?\n(.*?)```/is', $prompt, $m) !== 1) {
            return null;
        }
        $code = html_entity_decode($m[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($code) === '' ? null : $code;
    }

    /** The prompt (code removed) asks what the code prints, returns, results in or which error it raises. */
    public static function asksForResult(string $words): bool
    {
        return preg_match(
            '/çap\s*(olun|ed)|ekrana|nəticə|çıxış|nə\s+(çıxacaq|qaytar|alına)|qiymət|dəyər|vəziyyət|xəta'
            .'|output|print|result|display|return|error|exception|value|contents|final state'
            .'|вывед|вывод|напечата|результат|ошибк|исключени|значени|содержим/iu',
            $words,
        ) === 1;
    }

    public static function asksForError(string $words): bool
    {
        return preg_match('/xəta|səhv|error|exception|ошибк|исключени/iu', $words) === 1;
    }

    /**
     * The variable whose final value the prompt asks for, when it names
     * exactly one in backticks: "`x`-in son qiyməti", "`my_dict` sözlüyünün
     * son vəziyyəti", "the final value of `total`", "итоговое значение `s`".
     */
    public static function namedVariable(string $words): ?string
    {
        $patterns = [
            '/`([A-Za-z_]\w*)`[^`\n]{0,40}?\b(son|yekun)\s+(qiymət|dəyər|vəziyyət|hal|məzmun)/iu',
            '/\b(final|last)\s+(value|contents?|state)\s+of\s+(the\s+)?(\w+\s+){0,2}?`([A-Za-z_]\w*)`/iu',
            '/\bvalue\s+of\s+`([A-Za-z_]\w*)`\s+(after|at the end)/iu',
            '/(конечное|итоговое|последнее)\s+(значение|содержимое)\s+(\w+\s+)?`([A-Za-z_]\w*)`/iu',
            '/(значение|содержимое)\s+(\w+\s+)?`([A-Za-z_]\w*)`\s+(после|в конце)/iu',
        ];
        $names = [];
        foreach ($patterns as $p) {
            if (preg_match_all($p, $words, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    foreach (array_slice($hit, 1) as $g) {
                        if (preg_match('/^[A-Za-z_]\w*$/', $g) && preg_match('/`'.preg_quote($g, '/').'`/', $hit[0])) {
                            $names[$g] = true;
                        }
                    }
                }
            }
        }

        return count($names) === 1 ? (string) array_key_first($names) : null;
    }

    /**
     * The index of the one option that says $result, null when none does,
     * false when it cannot be told (two match, or a True/False written in words).
     *
     * @param  list<mixed>  $options
     */
    public static function matchOption(array $options, string $result): int|false|null
    {
        foreach ([fn ($s) => self::canon($s), fn ($s) => self::loose($s)] as $form) {
            $want = $form($result);
            $hits = array_keys(array_filter($options, fn ($o) => $form((string) $o) === $want));
            if (count($hits) === 1) {
                return $hits[0];
            }
            if (count($hits) > 1) {
                return false;
            }
        }
        // Several lines of output, written in one option as "0 1 2" or "0, 1, 2".
        if (str_contains($result, "\n")) {
            $want = self::tokens($result);
            $hits = array_keys(array_filter($options, fn ($o) => self::tokens((string) $o) === $want));
            if (count($hits) === 1) {
                return $hits[0];
            }
            if (count($hits) > 1) {
                return false;
            }
        }
        // "Doğru"/"Yanlış" for True/False cannot be matched by text.
        if (in_array(self::canon($result), ['True', 'False'], true)
            && ! array_filter($options, fn ($o) => in_array(self::canon((string) $o), ['True', 'False'], true))) {
            return false;
        }

        return null;
    }

    /** Whether a typed answer says $result. */
    private static function same(string $answer, string $result): bool
    {
        return self::canon($answer) === self::canon($result)
            || self::loose($answer) === self::loose($result)
            || (str_contains($result, "\n") && self::tokens($answer) === self::tokens($result));
    }

    /** Text as a reader compares it: no markup, backticks or extra whitespace. */
    private static function canon(string $s): string
    {
        $s = (string) preg_replace('/<br\s*\/?>/i', "\n", $s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = (string) preg_replace('/^```\w*\s*|```$/', '', trim($s));

        return trim((string) preg_replace('/\s+/u', ' ', str_replace('`', '', $s)));
    }

    /** As Python would print the same value: one quote style, no spacing in lists and dicts, no quotes around a lone string. */
    private static function loose(string $s): string
    {
        $s = self::canon($s);
        if (preg_match('/^(["\'])(.*)\1$/su', $s, $m) && ! str_contains($m[2], $m[1])) {
            $s = $m[2];
        }
        $s = str_replace('\'', '"', $s);

        return (string) preg_replace('/\s*([,:\[\]{}()])\s*/u', '$1', $s);
    }

    /** @return list<string> */
    private static function tokens(string $s): array
    {
        return array_values(array_filter(preg_split('/[\s,;]+/u', self::canon($s)) ?: [], fn ($t) => $t !== ''));
    }

    private static function flat(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * The result written like the other options: in backticks when they are,
     * several lines kept as lines only when another option has lines.
     *
     * @param  list<mixed>  $options
     */
    private static function asOption(string $result, array $options): ?string
    {
        if (mb_strlen($result) > 200) {
            return null;
        }
        if (str_contains($result, "\n")) {
            $lines = explode("\n", $result);
            $multi = array_filter($options, fn ($o) => str_contains((string) $o, "\n"));
            $commas = array_filter($options, fn ($o) => str_contains((string) $o, ', '));
            $result = $multi ? $result : implode(count($commas) > count($options) / 2 ? ', ' : ' ', $lines);
        }
        $ticked = array_filter($options, fn ($o) => preg_match('/^`[^`]+`$/', trim((string) $o)) === 1);

        return count($ticked) > count($options) / 2 && ! str_contains($result, "\n") ? '`'.$result.'`' : $result;
    }

    /**
     * The distractor that goes to make room: the number furthest from the
     * true result when the options are numbers, else the last one — never the
     * key's place and never a catch-all ("Heç biri").
     *
     * @param  list<mixed>  $options
     */
    private static function distractorToDrop(array $options, int $key, string $result): ?int
    {
        $free = array_values(array_filter(array_keys($options), fn ($i) => $i !== $key && preg_match(
            '/^\s*(hamısı|heç biri|yuxarıdakıların hamısı|all of the above|none of the above|все|ни один|xəta)/iu',
            self::canon((string) $options[$i]),
        ) !== 1));
        if ($free === []) {
            return null;
        }
        $num = self::canon($result);
        if (is_numeric($num) && array_filter($free, fn ($i) => ! is_numeric(self::canon((string) $options[$i]))) === []) {
            usort($free, fn ($a, $b) => abs((float) self::canon((string) $options[$b]) - (float) $num) <=> abs((float) self::canon((string) $options[$a]) - (float) $num));

            return $free[0];
        }

        return $free[count($free) - 1];
    }

    // ---- 2 + 3. The model solves again; explanations rewritten ---------------

    /** An explanation that is the model thinking aloud, or contradicting itself. */
    public static function badExplanation(?string $text): bool
    {
        $text = trim((string) $text);
        if ($text === '') {
            return false;
        }

        return mb_strlen($text) > self::MAX_EXPLANATION || preg_match(
            '/\b(wait|let me|let\'s re-?check|re-?check|re-?evaluat|re-?calculat|my bad|my mistake|i will assume|i\'ll assume|hmm+|miscalculat|oops)\b'
            .'|(^|[\s.!])(ah|oh),|\bactually,'
            .'|gözləyin|bir dəqiqə|yenidən (yoxla|hesabla)|səhv (etdim|hesabladım)|düzgün (nəticə|cavab)\s.{0,80}\bdeyil'
            .'|подожд|перепровер|я ошиб|пересчита/iu',
            $text,
        ) === 1;
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     * @param  array<int, string>  $explain  index => what the explanation must say
     * @param  array<string, int>  $stats
     * @param  array<int, mixed>  $skip  questions left as they are
     * @param  (callable(int, int): void)|null  $onProgress
     * @return list<array<string, mixed>>
     */
    private function review(array $questions, array $explain, string $language, OpenRouterService $ai, array &$stats, array $skip = [], ?callable $onProgress = null): array
    {
        $solve = [];
        $views = [];
        foreach ($questions as $i => $q) {
            if (isset($skip[$i])) {
                continue;
            }
            if (isset($explain[$i]) || in_array($q['meta']['verified'] ?? null, ['run', 'stats', 'calc'], true)) {
                if (! isset($explain[$i]) && self::badExplanation($q['explanation'] ?? null)) {
                    $explain[$i] = '';
                }

                continue;
            }
            $view = $this->solvable($q);
            if ($view !== null) {
                $views[$i] = $view;
                $solve[] = ['id' => $i] + $view['item'] + (self::badExplanation($q['explanation'] ?? null) ? ['explain' => true] : []);
            } elseif (self::badExplanation($q['explanation'] ?? null)) {
                $explain[$i] = '';
            }
        }
        // Without a closed question to solve or an explanation to mend, no call is made.
        if ($solve === [] && $explain === []) {
            return $questions;
        }

        $explainItems = [];
        foreach ($explain as $i => $note) {
            $q = $questions[$i];
            $explainItems[] = array_filter([
                'id' => $i,
                'question' => (string) $q['prompt'],
                'passage' => $q['passage'] ?? null,
                'options' => is_array($q['options'] ?? null) && $q['options'] !== [] ? $q['options'] : null,
                'answer' => (string) $q['answer'],
                'checked' => $note !== '' ? $note : null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        // Small batches sent at once: the check takes as long as the slowest
        // batch, not the whole exam's worth of reasoning in one reply.
        $batches = [];
        foreach (array_chunk($solve, self::BATCH) as $part) {
            $batches[] = ['solve' => $part, 'explain' => []];
        }
        foreach (array_chunk($explainItems, self::BATCH * 2) as $part) {
            $batches[] = ['solve' => [], 'explain' => $part];
        }
        $items = count($solve) + count($explainItems);
        $checked = 0;
        $onProgress && $onProgress(0, $items);
        $reply = $ai->reviewAnswersBatched($batches, $language, function (int $n) use (&$checked, $items, $onProgress) {
            $checked += $n;
            $onProgress && $onProgress($checked, $items);
        });

        foreach ($views as $i => $view) {
            $q = $questions[$i];
            $row = $reply['solved'][$i] ?? null;
            $wanted = self::badExplanation($q['explanation'] ?? null);
            if ($row === null) {
                continue;
            }
            $verdict = ($view['judge'])($row['answer']);
            // More than one right option (30% next to 0.3): no key can fix that,
            // the question itself goes (GenerateExamJob replaces it).
            if (isset($view['letters']) && $row['confidence'] !== 'low') {
                $right = array_values(array_unique(array_intersect(
                    [strtoupper(trim($row['answer'], " \t\n.)")), ...($row['also_correct'] ?? [])],
                    $view['letters'],
                )));
                if (count($right) > 1) {
                    $q['meta'] = array_merge($q['meta'] ?? [], ['ambiguous' => $right]);
                    $stats['ambiguous'] = ($stats['ambiguous'] ?? 0) + 1;
                    $questions[$i] = $q;

                    continue;
                }
            }
            if ($verdict['agrees'] === false && $row['confidence'] === 'high') {
                $q['meta'] = array_merge($q['meta'] ?? [], [
                    'check_key' => true,
                    'key_suggestion' => mb_substr($verdict['suggestion'], 0, 300),
                ]);
                $stats['flagged']++;
            }
            if ($wanted) {
                // The model's explanation is for its own answer: usable only when that is the key.
                $q['explanation'] = $verdict['agrees'] === true && $this->usable($row['explanation']) ? $row['explanation'] : null;
                $stats['explained'] += $q['explanation'] !== null ? 1 : 0;
            }
            $questions[$i] = $q;
        }

        foreach ($explain as $i => $note) {
            $text = $reply['explained'][$i] ?? '';
            $questions[$i]['explanation'] = $this->usable($text) ? $text : ($note !== '' || self::badExplanation($questions[$i]['explanation'] ?? null) ? null : $questions[$i]['explanation']);
            $stats['explained'] += $this->usable($text) ? 1 : 0;
        }

        return $questions;
    }

    private function usable(string $text): bool
    {
        return trim($text) !== '' && ! self::badExplanation($text);
    }

    /**
     * What the model is shown of a closed question (never the key), and how
     * its answer is read against the key: agrees true/false, or null when the
     * reply cannot be read; suggestion is its answer in the teacher's words.
     * Null for questions it cannot judge from text (open ones, figures).
     *
     * @param  array<string, mixed>  $q
     * @return array{item: array<string, mixed>, letters?: list<string>, judge: callable(string): array{agrees: ?bool, suggestion: string}}|null
     */
    private function solvable(array $q): ?array
    {
        // A statistics figure can be put into words exactly (its data and what
        // follows from it); any other drawing cannot, so it is not judged.
        $stats = ($q['figure']['kind'] ?? null) === 'stats' ? StatsMath::facts($q['figure']) : null;
        // A music figure is put into words too: its notes, their names, the key.
        $music = ($q['figure']['kind'] ?? null) === 'music' ? MusicMath::describe($q['figure']) : null;
        // A throw or a motion graph too: its givens and what follows from them.
        $motion = Kinematics::describe($q['figure'] ?? []) ?? Machines::describe($q['figure'] ?? []) ?? Waves::describe($q['figure'] ?? []) ?? Optics::describe($q['figure'] ?? []) ?? HeatCurve::describe($q['figure'] ?? []) ?? Pressure::describe($q['figure'] ?? []) ?? Ohm::describe($q['figure'] ?? []) ?? Energy::describe($q['figure'] ?? []) ?? Magnets::describe($q['figure'] ?? []) ?? Buoyancy::describe($q['figure'] ?? []) ?? Gas::describe($q['figure'] ?? []) ?? Charges::describe($q['figure'] ?? []) ?? MotionAndAtoms::describe($q['figure'] ?? []) ?? Instruments::describe($q['figure'] ?? []) ?? (in_array($q['figure']['kind'] ?? null, Astro::KINDS, true) ? Astro::facts($q['figure'])['words'] : (in_array($q['figure']['kind'] ?? null, ['emforce', 'power', 'sound', 'heat', 'vectors'], true) ? match ($q['figure']['kind']) {
            'emforce' => EmForce::facts($q['figure'])['words'], 'power' => Power::facts($q['figure'])['words'], 'sound' => Sound::facts($q['figure'])['words'],
            'heat' => Heat::facts($q['figure'])['words'], default => Vectors::facts($q['figure'])['words'],
        } : null));
        if ((! empty($q['figure']) && $stats === null && $music === null && $motion === null) || ! empty($q['option_figures'])) {
            return null;
        }
        $base = array_filter([
            'question' => (string) $q['prompt'],
            'passage' => isset($q['passage']) && $q['passage'] !== '' ? mb_substr((string) $q['passage'], 0, 4000) : null,
            'figure' => $stats !== null ? StatsMath::describe($q['figure']) : ($music ?? $motion),
            'figure_facts' => $stats,
        ]);
        $options = array_values(is_array($q['options'] ?? null) ? $q['options'] : []);
        $letter = fn (string $a) => strtoupper(trim($a, " \t\n.)"));

        switch ($q['type'] ?? '') {
            case 'mcq':
            case 'true_false':
                $key = array_search($q['answer'], $options, true);
                if ($key === false || count($options) > count(self::LETTERS)) {
                    return null;
                }
                $labelled = array_combine(array_slice(self::LETTERS, 0, count($options)), $options);

                return [
                    'item' => ['type' => 'choice'] + $base + ['options' => $labelled],
                    'letters' => array_keys($labelled),
                    'judge' => function (string $answer) use ($labelled, $key, $letter) {
                        $l = $letter($answer);
                        if (! isset($labelled[$l])) {
                            return ['agrees' => null, 'suggestion' => ''];
                        }

                        return ['agrees' => $l === self::LETTERS[$key], 'suggestion' => $l.') '.$labelled[$l]];
                    },
                ];

            case 'fill_blank':
                $keys = [(string) $q['answer'], ...($q['meta']['accept'] ?? [])];

                return [
                    'item' => ['type' => 'fill_blank'] + $base,
                    'judge' => function (string $answer) use ($keys) {
                        $a = self::word($answer);
                        if ($a === '') {
                            return ['agrees' => null, 'suggestion' => ''];
                        }
                        foreach ($keys as $raw) {
                            $k = self::word((string) $raw);
                            if ($k === '') {
                                continue;
                            }
                            // The same fraction written otherwise ("6/9" and "2/3") agrees.
                            $fk = BareMath::fraction((string) $raw);
                            $fa = BareMath::fraction($answer);
                            if ($fk !== null && $fa !== null) {
                                if ($fk[0] * $fa[1] === $fa[0] * $fk[1]) {
                                    return ['agrees' => true, 'suggestion' => $answer];
                                }

                                continue;
                            }
                            if (is_numeric($k) && is_numeric($a)) {
                                if (abs((float) $k - (float) $a) < 1e-9) {
                                    return ['agrees' => true, 'suggestion' => $answer];
                                }

                                continue;
                            }
                            // A word inside a longer phrase ("1945" in "1945-ci il", "mitoxondri" in
                            // "mitoxondrilər") is a synonym, not a disagreement: only clear misses are flagged.
                            $short = mb_strlen($k) < mb_strlen($a) ? $k : $a;
                            if ($k === $a || (mb_strlen($short) >= 3 && (str_contains($a, $k) || str_contains($k, $a)))) {
                                return ['agrees' => true, 'suggestion' => $answer];
                            }
                        }

                        return ['agrees' => false, 'suggestion' => $answer];
                    },
                ];

            case 'matching':
                $pairs = array_values(array_filter($options, 'is_array'));
                if (count($pairs) < 2 || count($pairs) > count(self::LETTERS)) {
                    return null;
                }
                $rights = array_keys($pairs);
                shuffle($rights);
                $left = [];
                foreach ($pairs as $n => $p) {
                    $left[(string) ($n + 1)] = (string) $p['l'];
                }
                $right = [];
                foreach ($rights as $n => $pi) {
                    $right[self::LETTERS[$n]] = (string) $pairs[$pi]['r'];
                }

                return [
                    'item' => ['type' => 'matching'] + $base + ['left' => $left, 'right' => $right],
                    'judge' => function (string $answer) use ($pairs, $right, $letter) {
                        $picked = array_map($letter, preg_split('/[\s,;]+/', trim($answer)) ?: []);
                        if (count($picked) !== count($pairs) || array_diff($picked, array_keys($right)) !== []) {
                            return ['agrees' => null, 'suggestion' => ''];
                        }
                        $agrees = true;
                        $lines = [];
                        foreach ($pairs as $n => $p) {
                            $r = $right[$picked[$n]];
                            $agrees = $agrees && $r === (string) $p['r'];
                            $lines[] = $p['l'].' → '.$r;
                        }

                        return ['agrees' => $agrees, 'suggestion' => implode('; ', $lines)];
                    },
                ];

            case 'ordering':
                if (count($options) < 2 || count($options) > count(self::LETTERS)) {
                    return null;
                }
                $order = array_keys($options);
                shuffle($order);
                $items = [];
                foreach ($order as $n => $oi) {
                    $items[self::LETTERS[$n]] = (string) $options[$oi];
                }

                return [
                    'item' => ['type' => 'ordering'] + $base + ['items' => $items],
                    'judge' => function (string $answer) use ($options, $items, $letter) {
                        $picked = array_map($letter, preg_split('/[\s,;>→-]+/u', trim($answer), -1, PREG_SPLIT_NO_EMPTY) ?: []);
                        if (count($picked) !== count($options) || count(array_unique($picked)) !== count($picked) || array_diff($picked, array_keys($items)) !== []) {
                            return ['agrees' => null, 'suggestion' => ''];
                        }
                        $seq = array_map(fn ($l) => $items[$l], $picked);

                        return ['agrees' => $seq === array_map('strval', $options), 'suggestion' => implode(' → ', $seq)];
                    },
                ];
        }

        return null;
    }

    /** A typed word as compared: lower case, no marks or end punctuation. */
    private static function word(string $s): string
    {
        $s = mb_strtolower(self::canon(strip_tags($s)));

        return trim((string) preg_replace('/\s+/u', ' ', $s), " \t.,;:!?\"'«»");
    }
}
