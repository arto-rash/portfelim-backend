<?php

namespace App\Support;

/**
 * The numbers behind a statistics figure, the way the Azerbaijani grade-11
 * book works them out, mirroring frontend lib/figures/statsMath.ts so the
 * answer checker reads the same numbers the drawing shows:
 *
 *   variance  σ² = Σ(x − x̄)² / n
 *   quartiles the medians of the lower and upper halves, the median itself
 *             left out when n is odd (15 scores → Q1 = 10, Q2 = 15, Q3 = 18)
 */
final class StatsMath
{
    /** @param  list<int|float>  $data */
    public static function mean(array $data): ?float
    {
        return $data === [] ? null : array_sum($data) / count($data);
    }

    /** @param  list<int|float>  $data */
    public static function median(array $data): ?float
    {
        if ($data === []) {
            return null;
        }
        sort($data);
        $m = intdiv(count($data), 2);

        return count($data) % 2 ? (float) $data[$m] : ($data[$m - 1] + $data[$m]) / 2;
    }

    /**
     * Every most-frequent value; none when all occur equally often.
     *
     * @param  list<int|float>  $data
     * @return list<int|float>
     */
    public static function modes(array $data): array
    {
        $counts = [];
        foreach ($data as $v) {
            $counts[(string) $v] = ($counts[(string) $v] ?? 0) + 1;
        }
        $top = $counts === [] ? 0 : max($counts);
        if ($top <= 1 || count(array_unique($counts)) === 1) {
            return [];
        }
        $modes = array_map(fn ($k) => $k + 0, array_keys(array_filter($counts, fn ($c) => $c === $top)));
        sort($modes);

        return $modes;
    }

    /** @param  list<int|float>  $data */
    public static function variance(array $data, bool $sample = false): ?float
    {
        $n = count($data);
        if ($n < ($sample ? 2 : 1)) {
            return null;
        }
        $m = self::mean($data);

        return array_sum(array_map(fn ($v) => ($v - $m) ** 2, $data)) / ($sample ? $n - 1 : $n);
    }

    /**
     * @param  list<int|float>  $data
     * @return array{min: float, q1: float, q2: float, q3: float, max: float}|null
     */
    public static function fiveNumbers(array $data): ?array
    {
        if ($data === []) {
            return null;
        }
        sort($data);
        $n = count($data);
        $half = intdiv($n, 2);
        $lower = array_slice($data, 0, max(1, $half));
        $upper = array_slice($data, $n % 2 ? $half + 1 : $half);

        return [
            'min' => (float) $data[0],
            'q1' => self::median($lower),
            'q2' => self::median($data),
            'q3' => self::median($upper === [] ? [end($data)] : $upper),
            'max' => (float) $data[$n - 1],
        ];
    }

    /** A "nice" step (1, 2, 5 × 10^k) for about $target parts of $span (svg.ts niceStep). */
    public static function niceStep(float $span, int $target): float
    {
        $raw = $span / max(1, $target);
        $mag = 10 ** floor(log10($raw));
        $norm = $raw / $mag;

        return ($norm < 1.5 ? 1 : ($norm < 3.5 ? 2 : ($norm < 7.5 ? 5 : 10))) * $mag;
    }

    /**
     * Raw values in classes [from + i·w, from + (i+1)·w), as the drawing groups them.
     *
     * @param  list<int|float>  $data
     * @return array{from: float, width: float, counts: list<int>}|null
     */
    public static function classes(array $data, int $target = 6): ?array
    {
        if ($data === []) {
            return null;
        }
        sort($data);
        $span = end($data) - $data[0];
        $width = $span > 0 ? self::niceStep($span, $target) : 1.0;
        $from = floor($data[0] / $width) * $width;
        $n = (int) floor((end($data) - $from) / $width + 1e-9) + 1;
        $counts = array_fill(0, $n, 0);
        foreach ($data as $v) {
            $counts[min($n - 1, (int) floor(($v - $from) / $width + 1e-9))]++;
        }

        return ['from' => $from, 'width' => $width, 'counts' => $counts];
    }

    public static function erf(float $x): float
    {
        $t = 1 / (1 + 0.3275911 * abs($x));
        $y = 1 - ((((1.061405429 * $t - 1.453152027) * $t + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$x * $x);

        return $x >= 0 ? $y : -$y;
    }

    public static function normalCdf(float $x, float $mu = 0, float $sigma = 1): float
    {
        return 0.5 * (1 + self::erf(($x - $mu) / ($sigma * M_SQRT2)));
    }

    /**
     * The probability a normal figure's shading stands for.
     *
     * @param  array{mode: string, a?: float|int, b?: float|int}  $shade
     */
    public static function shadedNormal(float $mu, float $sigma, array $shade): ?float
    {
        $F = fn ($x) => self::normalCdf((float) $x, $mu, $sigma);
        $a = $shade['a'] ?? null;
        $b = $shade['b'] ?? null;

        return match ($shade['mode']) {
            'left' => $a !== null ? $F($a) : null,
            'right' => $a !== null ? 1 - $F($a) : null,
            'between' => $a !== null && $b !== null ? abs($F($b) - $F($a)) : null,
            'tails' => $a !== null && $b !== null ? $F(min($a, $b)) + 1 - $F(max($a, $b)) : null,
            default => null,
        };
    }

    /**
     * @param  list<array{0: int|float, 1: int|float}>  $xy
     * @return array{a: float, b: float, r: float}|null
     */
    public static function regression(array $xy): ?array
    {
        $n = count($xy);
        if ($n < 2) {
            return null;
        }
        $mx = array_sum(array_column($xy, 0)) / $n;
        $my = array_sum(array_column($xy, 1)) / $n;
        $sxy = $sxx = $syy = 0.0;
        foreach ($xy as [$x, $y]) {
            $sxy += ($x - $mx) * ($y - $my);
            $sxx += ($x - $mx) ** 2;
            $syy += ($y - $my) ** 2;
        }
        if ($sxx == 0) {
            return null;
        }

        return ['a' => $my - $sxy / $sxx * $mx, 'b' => $sxy / $sxx, 'r' => $syy == 0 ? 0.0 : $sxy / sqrt($sxx * $syy)];
    }

    /** The measures a question can name, as folded-text patterns. */
    private const NAMES = [
        'iqr' => '/kvartillerarasi|ceyrek aralig|interkvartil|dorddebir interval|\\biqr\\b|межквартил|interquartile/u',
        'q1' => '/(birinci|1-ci|asagi) kvartil|\\bq_?\\{?1\\b|перв\\w* квартил|нижн\\w* квартил|(first|lower) quartile/u',
        'q3' => '/(ucuncu|3-cu|yuxari) kvartil|\\bq_?\\{?3\\b|трет\\w* квартил|верхн\\w* квартил|(third|upper) quartile/u',
        'range' => '/diapazon|deyisme (araligi|hududu|diapazonu)|\\bразмах|\\brange\\b/u',
        'median' => '/\\bmedian(?!\\w* (ucbucag|ucbucaq))|\\bмедиан/u',
        'mode' => '/\\bmoda(si|ni|sini)?\\b|\\bмод[аыуе]\\b|\\bmode\\b/u',
        'mean' => '/ededi orta|orta qiymet|\\bortasi\\b|\\bortalama|riyazi gozlenti|gozlenilen qiymet|среднее|математическ\\w* ожидани|\\bmean\\b|\\baverage\\b|expected value|expectation/u',
        'sd' => '/standart mey(i)?l|standart kenarlasma|\\bσ\\b|стандартн\\w* отклонен|standard deviation/u',
        'variance' => '/dispersiya|дисперси|\\bvariance/u',
        'percent' => '/\\bfaiz|%|\\behtimal|процент|вероятн|percent|probability/u',
        'critical' => '/kritik (?:(?:t|z|f|xi|chi|χ2|χ²|kvadrat)\\s+)?(qiymet|noqte|hedd)|критическ\\w* (?:(?:t|z|f)\\s+)?(значени|точк)|critical (?:(?:t|z|f)\\s+)?(value|point)/u',
    ];

    /** The smallest and largest value, named only inside a statement ("ən kiçik qiyməti 5"). */
    private const EXTREMES = [
        'min' => '/\\ben kicik|\\bminimum|\\bнаименьш|\\bминимал|\\bsmallest|\\bminimum/u',
        'max' => '/\\ben boyuk|\\bmaksimum|\\bнаибольш|\\bмаксимал|\\blargest|\\bmaximum/u',
    ];

    /** @return list<string> the measures folded text names */
    private static function named(string $folded, bool $extremes = false): array
    {
        $patterns = $extremes ? self::NAMES + self::EXTREMES : self::NAMES;

        return array_keys(array_filter($patterns, fn ($re) => preg_match($re, $folded) === 1));
    }

    /**
     * The one measure a question asks for, read from its words (folded):
     * "median", "mode", "mean", "q1", "q3", "iqr", "range", "sd", "variance",
     * or "percent" (a share of a normal curve or a pie). Null when it asks
     * none, or more than one.
     */
    public static function asked(string $prompt): ?string
    {
        $found = self::named(\App\Services\ExamRequestInterpreter::fold(strip_tags($prompt)));
        // "Kvartillərarası" names the quartiles too; the median sits inside a box question's other words.
        if (in_array('iqr', $found, true)) {
            $found = array_diff($found, ['q1', 'q3']);
        }
        // A critical value is asked with α (a probability) given: the value is the question.
        if (in_array('critical', $found, true)) {
            return 'critical';
        }
        // A share asked of a curve whose mean and σ are given: the share is the question.
        if (in_array('percent', $found, true)) {
            $found = array_diff($found, ['mean', 'sd', 'variance']);
        }

        return count($found) === 1 ? array_values($found)[0] : null;
    }

    /** The value of a measure for the figure's data, or null when it does not have one. */
    public static function measure(array $figure, string $name): ?float
    {
        if (($figure['plot'] ?? null) === 'dist' && ! in_array($figure['dist'] ?? 'normal', ['normal', 'skew'], true)) {
            // Release 2: a probability, a critical value or a moment of a named distribution.
            $dist = $figure['dist'];
            $params = $figure['params'] ?? [];
            if ($name === 'percent' || $name === 'prob') {
                $p = DistMath::shaded($dist, $params, $figure['shade'] ?? null);

                return $p === null ? null : $p * 100;
            }
            if ($name === 'critical') {
                $c = DistMath::critical($dist, $params, (float) ($params['level'] ?? 0.05), DistMath::criticalSide($dist, $figure['shade'] ?? null));

                return (float) end($c);
            }
            $m = DistMath::moments($dist, $params);

            return match ($name) {
                'mean' => $m['mean'],
                'variance' => $m['variance'],
                'sd' => $m['variance'] === null ? null : sqrt($m['variance']),
                default => null,
            };
        }
        if (($figure['plot'] ?? null) === 'dist') {
            if ($name === 'critical' && ($figure['dist'] ?? 'normal') === 'normal') {
                $params = ($figure['axis'] ?? null) === 'z' ? ['mu' => 0, 'sigma' => 1] : ($figure['params'] ?? []) + ['mu' => 0, 'sigma' => 1];
                $c = DistMath::critical('normal', $params, (float) ($figure['params']['level'] ?? 0.05), DistMath::criticalSide('normal', $figure['shade'] ?? null));

                return (float) end($c);
            }
            if ($name !== 'percent' || ($figure['dist'] ?? null) !== 'normal' || empty($figure['shade'])) {
                return null;
            }
            [$mu, $sigma] = ($figure['axis'] ?? null) === 'z' ? [0.0, 1.0] : [(float) ($figure['params']['mu'] ?? 0), (float) ($figure['params']['sigma'] ?? 1)];
            $p = self::shadedNormal($mu, $sigma, $figure['shade']);

            return $p === null ? null : $p * 100;
        }
        $data = self::dataOf($figure);

        return $data === null ? null : self::valueOf($data, $name);
    }

    /** The raw values a stats figure holds (its data, or its one group), or null. */
    public static function dataOf(array $figure): ?array
    {
        $data = ! empty($figure['data']) ? $figure['data'] : (count($figure['groups'] ?? []) === 1 ? $figure['groups'][0]['data'] : null);

        return $data === null || $data === [] ? null : array_values($data);
    }

    /** A measure of raw values; min and max too. */
    public static function valueOf(array $data, string $name): ?float
    {
        $f = self::fiveNumbers($data);
        $modes = self::modes($data);

        return match ($name) {
            'min' => (float) $f['min'],
            'max' => (float) $f['max'],
            'median' => $f['q2'],
            'q1' => $f['q1'],
            'q3' => $f['q3'],
            'iqr' => $f['q3'] - $f['q1'],
            'range' => $f['max'] - $f['min'],
            'mean' => self::mean($data),
            'mode' => count($modes) === 1 ? (float) $modes[0] : null,
            'variance' => self::variance($data),
            'sd' => sqrt(self::variance($data)),
            default => null,
        };
    }

    /** The number a written answer gives ("Təxminən 68%", "$Q_3 = 18$", "4,5"), or null. */
    public static function numberIn(string $answer): ?float
    {
        $t = str_replace(['$', '−', ' '], ['', '-', ''], strip_tags($answer));
        $t = preg_replace('/[A-Za-zΑ-ω_]+\d?\s*=/u', '', $t) ?? $t; // "Q_3=18" → "18"

        return preg_match('/-?\d+(?:[.,]\d+)?/', $t, $m) ? (float) str_replace(',', '.', $m[0]) : null;
    }

    /** Whether a written number is the measure, allowing for the usual rounding. */
    public static function matches(float $written, float $value, string $name): bool
    {
        return match ($name) {
            'percent' => abs($written - $value) <= 1.0 || abs($written * 100 - $value) <= 1.0, // 95% for 95.45%; 0.95 as a probability
            // A table probability to its four digits: 0,1172 or 11,72%, never the neighbour's 0,1250.
            'prob' => abs($written * 100 - $value) <= 0.06 || abs($written - $value) <= 0.06,
            // A table's critical value: 2,228 is not 2,262 (one degree of freedom less).
            'critical' => abs(abs($written) - abs($value)) <= max(0.006, abs($value) * 0.003),
            default => abs($written - $value) <= max(0.051, abs($value) * 0.005),
        };
    }

    /**
     * Whether a question compares two or more displays ("iki histoqramdan
     * hansı", "A və B əyriləri", "two histograms"), which one stats figure
     * cannot draw unless it is a box plot of groups.
     */
    public static function comparesDisplays(string $prompt): bool
    {
        $t = \App\Services\ExamRequestInterpreter::fold(strip_tags($prompt));

        return preg_match('/\\b(iki|uc|bir nece|two|three|два|две|три|несколько)\\s+(\\w+\\s+)?(histoqram|eyri|paylanma|qrafik|diaqram|histogram|curve|distribution|graph|chart|гистограмм|крив|распределен|график|диаграмм)|\\ba ve b (histoqram|eyri|paylanma|qrafik)|\\b(histoqram|eyri|paylanma|qrafik)\\w* a ve b\\b|\\bhistograms? a and b\\b|\\bcurves? a and b\\b/u', $t) === 1;
    }

    /**
     * The data a question writes out itself ("{10, 12, 14, 16, 18}",
     * "5, 8, 8, 10, 12"): the longest run of at least four numbers joined by
     * ", " or "; ". Null when it lists none. "4,5" (no space) stays one decimal.
     */
    public static function dataIn(string $prompt): ?array
    {
        $t = str_replace(['$', '−', '\\{', '\\}'], ['', '-', '{', '}'], strip_tags($prompt));
        $num = '-?\\d+(?:[.,]\\d+)?';
        if (! preg_match_all("/{$num}(?:\\s*[;,]\\s+{$num}|\\s*;\\s*{$num}){3,}/u", $t, $m)) {
            return null;
        }
        $best = [];
        foreach ($m[0] as $run) {
            $values = array_map(fn ($v) => (float) str_replace(',', '.', trim($v)), preg_split('/\\s*;\\s*|,\\s+/u', $run) ?: []);
            if (count($values) > count($best)) {
                $best = $values;
            }
        }

        return count($best) >= 4 && count($best) <= 200 ? $best : null;
    }

    /**
     * Which way the data leans: "right", "left", "symmetric", or null when it
     * is not clear enough to call. Both signs must agree: the mean against the
     * median, and the box's longer half.
     */
    public static function lean(array $data): ?string
    {
        $f = self::fiveNumbers($data);
        $sd = sqrt(self::variance($data));
        $iqr = $f['q3'] - $f['q1'];
        if ($sd <= 0) {
            return 'symmetric';
        }
        $byMean = (self::mean($data) - $f['q2']) / $sd;
        $byBox = $iqr > 0 ? (($f['q3'] - $f['q2']) - ($f['q2'] - $f['q1'])) / $iqr : 0.0;
        if ($byMean > 0.1 && $byBox > 0.1) {
            return 'right';
        }
        if ($byMean < -0.1 && $byBox < -0.1) {
            return 'left';
        }
        if (abs($byMean) < 0.03 && abs($byBox) <= 0.1) {
            return 'symmetric';
        }

        return null;
    }

    /**
     * Whether a statement about the data holds: true, false, or null when it
     * says nothing we can check. Reads orderings ("Ədədi orta < Median <
     * Moda"), which way the data leans ("sola meyllidir"), and measures with
     * their numbers ("IQR təxminən 10", "ən kiçik 5, ən böyük 30"). A number
     * said to be "about" right counts within 3 %, and as wrong beyond 8 %.
     */
    public static function statement(string $text, array $data): ?bool
    {
        $raw = str_replace(['$', '\\lt', '\\gt', '\\le', '\\ge', '≤', '≥'], ['', '<', '>', '<', '>', '<', '>'], strip_tags($text));

        // An ordering of measures.
        $parts = preg_split('/\\s*([<>=])\\s*/u', $raw, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        if (count($parts) >= 3) {
            $values = [];
            for ($i = 0; $i < count($parts); $i += 2) {
                $names = self::named(\App\Services\ExamRequestInterpreter::fold($parts[$i]));
                $v = count($names) === 1 ? self::valueOf($data, $names[0]) : null;
                if ($v === null) {
                    $values = null;
                    break;
                }
                $values[] = $v;
            }
            if ($values !== null) {
                $eps = max(1e-9, sqrt(self::variance($data)) * 0.01);
                for ($i = 1; $i < count($parts); $i += 2) {
                    [$a, $b] = [$values[($i - 1) / 2], $values[($i + 1) / 2]];
                    $holds = match ($parts[$i]) {
                        '<' => $a < $b - $eps,
                        '>' => $a > $b + $eps,
                        default => abs($a - $b) <= $eps,
                    };
                    if (! $holds) {
                        return false;
                    }
                }

                return true;
            }
        }

        $folded = \App\Services\ExamRequestInterpreter::fold($raw);

        // Which way it leans.
        $claim = match (true) {
            preg_match('/\\bsag(a|dan)? (terefe )?meyl|musbet asimmetri|right skew|skewed right|positively skew|правосторон|положительн\\w* асимметр/u', $folded) === 1 => 'right',
            preg_match('/\\bsol(a|dan)? (terefe )?meyl|menfi asimmetri|left skew|skewed left|negatively skew|левосторон|отрицательн\\w* асимметр/u', $folded) === 1 => 'left',
            preg_match('/\\bsimmetrik|\\bsymmetric|\\bсимметрич/u', $folded) === 1 => 'symmetric',
            default => null,
        };
        if ($claim !== null) {
            $lean = self::lean($data);

            return $lean === null ? null : $lean === $claim;
        }

        // Measures with their numbers, clause by clause.
        $verdict = null;
        foreach (preg_split('/[;,]\\s+|\\s+(?:və|isə|amma|lakin|и|а|and|but)\\s+/u', $raw) ?: [] as $clause) {
            $f = \App\Services\ExamRequestInterpreter::fold($clause);
            $names = self::named($f, true);
            if (in_array('iqr', $names, true)) {
                $names = array_values(array_diff($names, ['q1', 'q3']));
            }
            $n = self::numberIn(preg_replace('/\\b[qQ]_?\\{?[13]\\}?/u', '', $clause) ?? $clause);
            if (count($names) !== 1 || $n === null || in_array($names[0], ['percent'], true)) {
                continue;
            }
            $v = self::valueOf($data, $names[0]);
            if ($v === null) {
                continue;
            }
            if (preg_match('/\\btexminen|\\btəxminən|\\btexmini|\\bпримерно|\\bоколо|\\bприблизительно|\\babout|\\bapproximately|\\broughly/u', $f) === 1) {
                $off = abs($n - $v) / max(abs($v), 1e-9);
                $ok = $off <= 0.03 ? true : ($off > 0.08 ? false : null);
            } else {
                $ok = self::matches($n, $v, $names[0]);
            }
            if ($ok === false) {
                return false;
            }
            $verdict = $ok === null ? ($verdict ?? null) : true;
            if ($ok === null) {
                return null;
            }
        }

        return $verdict;
    }

    /**
     * The figure without whatever would write the answer on it: the box's
     * numbers when a quartile or the median is asked, the 68–95–99.7 bands
     * and areas when a share is asked, and so on.
     */
    public static function hideAnswer(array $figure, string $name): array
    {
        $hide = match ($name) {
            'median', 'q1', 'q3', 'iqr', 'range' => ['quartiles', 'median'],
            'mean' => ['mean'],
            'mode' => ['mode'],
            'percent', 'prob' => ['rule', 'percents', 'area', 'values'],
            'critical' => ['critical'],
            default => [],
        };
        // A shading's edges are named on the axis: for a critical value they are the answer.
        if ($name === 'critical') {
            unset($figure['shade']);
        }
        if (! empty($figure['show'])) {
            $figure['show'] = array_diff_key($figure['show'], array_flip($hide));
            if ($figure['show'] === []) {
                unset($figure['show']);
            }
        }

        return $figure;
    }

    /** What a stats figure shows, in words, for a model that cannot see it. */
    public static function describe(array $figure): string
    {
        $list = fn (array $v) => implode(', ', array_map(fn ($x) => (string) $x, $v));
        $plot = $figure['plot'] ?? '';
        $named = ['histogram' => 'histogram', 'polygon' => 'frequency polygon', 'ogive' => 'cumulative frequency curve', 'box' => 'box plot',
            'dot' => 'dot plot', 'stem' => 'stem-and-leaf table', 'pie' => 'pie chart', 'scatter' => 'scatter plot'][$plot] ?? 'distribution curve';
        $what = match (true) {
            $plot === 'dist' && ($figure['dist'] ?? null) === 'skew' => 'a '.($figure['params']['shape'] ?? 'symmetric').' distribution shape',
            $plot === 'dist' && ! in_array($figure['dist'] ?? 'normal', ['normal', 'skew'], true) => (DistMath::isDiscrete($figure['dist']) ? 'probability bars of ' : 'the curve of ').DistMath::name($figure['dist'], $figure['params'] ?? [])
                .(! empty($figure['cumulative']) ? ' (cumulative)' : '')
                .(isset($figure['shade']) ? ' shaded '.$figure['shade']['mode'].' '.$list(array_values(array_intersect_key($figure['shade'], array_flip(['a', 'b', 'k'])))) : '')
                .(isset($figure['params']['level']) ? ' with α='.$figure['params']['level'] : ''),
            $plot === 'dist' => 'a normal curve'.(isset($figure['shade']) ? ' shaded '.$figure['shade']['mode'].' '.$list(array_values(array_intersect_key($figure['shade'], array_flip(['a', 'b'])))) : ''),
            ! empty($figure['groups']) => "{$named} of groups ".implode('; ', array_map(fn ($g) => ($g['label'] ?? '').': '.$list($g['data']), $figure['groups'])),
            ! empty($figure['freq']) => "{$named} of a class table",
            ! empty($figure['cats']) => "{$named}: ".implode('; ', array_map(fn ($c) => "{$c['label']} {$c['value']}", $figure['cats'])),
            ! empty($figure['xy']) => "{$named} of the points ".implode(' ', array_map(fn ($p) => "({$p[0]}, {$p[1]})", $figure['xy'])),
            default => "{$named} of the data ".$list($figure['data'] ?? []),
        };
        $shown = array_keys($figure['show'] ?? []);

        return $what.($shown !== [] ? '; written on it: '.implode(', ', $shown) : '');
    }

    /**
     * What a stats figure's data says, in one plain line for the answer
     * checker ("n=15; mean=15.4; median=15; …"), so a key that disagrees
     * with the drawing is caught. Null for figures with nothing to compute.
     */
    public static function facts(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'stats') {
            return null;
        }
        $r = fn (float $v) => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        $describe = function (array $data) use ($r): string {
            $f = self::fiveNumbers($data);
            $modes = self::modes($data);

            return 'n='.count($data).'; mean='.$r(self::mean($data)).'; median='.$r($f['q2'])
                .'; mode='.($modes === [] ? 'none' : implode(',', $modes))
                .'; min='.$r($f['min']).'; Q1='.$r($f['q1']).'; Q3='.$r($f['q3']).'; max='.$r($f['max'])
                .'; range='.$r($f['max'] - $f['min']).'; IQR='.$r($f['q3'] - $f['q1'])
                .'; variance (σ², /n)='.$r(self::variance($data)).'; σ='.$r(sqrt(self::variance($data)));
        };

        switch ($figure['plot'] ?? null) {
            case 'dist':
                if (! in_array($figure['dist'] ?? 'normal', ['normal', 'skew'], true)) {
                    $dist = $figure['dist'];
                    $params = $figure['params'] ?? [];
                    $m = DistMath::moments($dist, $params);
                    $p = DistMath::shaded($dist, $params, $figure['shade'] ?? null);
                    $level = (float) ($params['level'] ?? 0.05);
                    $crit = DistMath::critical($dist, $params, $level, DistMath::criticalSide($dist, $figure['shade'] ?? null));

                    return DistMath::name($dist, $params)
                        .($m['mean'] !== null ? '; mean='.$r($m['mean']) : '').($m['variance'] !== null ? '; variance='.$r($m['variance']) : '')
                        .($p !== null ? '; shaded probability='.$r($p) : '')
                        .(DistMath::isContinuous($dist) ? '; critical value(s) for α='.$r($level).': '.implode(', ', array_map($r, $crit)) : '');
                }
                if (($figure['dist'] ?? null) === 'normal') {
                    $mu = (float) ($figure['params']['mu'] ?? 0);
                    $sigma = (float) ($figure['params']['sigma'] ?? 1);
                    [$mu, $sigma] = ($figure['axis'] ?? null) === 'z' ? [0.0, 1.0] : [$mu, $sigma];
                    $p = isset($figure['shade']) ? self::shadedNormal($mu, $sigma, $figure['shade']) : null;

                    return "normal distribution μ={$r($mu)}, σ={$r($sigma)}".($p !== null ? '; shaded area='.$r($p).' ('.$r($p * 100).'%)' : '');
                }

                $at = $figure['params']['at'] ?? [];

                return 'distribution shape: '.($figure['params']['shape'] ?? 'symmetric')
                    .($at !== [] ? '; written under its marks: '.implode(', ', array_map(fn ($k, $v) => "{$k}={$r((float) $v)}", array_keys($at), $at)) : '');
            case 'pie':
                $total = array_sum(array_column($figure['cats'] ?? [], 'value'));

                return $total > 0 ? implode('; ', array_map(fn ($c) => "{$c['label']}={$r($c['value'])} ({$r($c['value'] / $total * 100)}%, {$r($c['value'] / $total * 360)}°)", $figure['cats'])) : null;
            case 'scatter':
                $reg = self::regression($figure['xy'] ?? []);

                return $reg ? 'points='.count($figure['xy']).'; trend y='.$r($reg['a']).'+'.$r($reg['b']).'x; r='.$r($reg['r']) : null;
            case 'box':
                if (! empty($figure['groups'])) {
                    return implode(' | ', array_map(fn ($g) => ($g['label'] ?? '').': '.$describe($g['data']), $figure['groups']));
                }
                break;
            case 'histogram':
            case 'polygon':
            case 'ogive':
                $c = $figure['freq'] ?? (! empty($figure['data']) ? self::classes($figure['data']) : null);
                if ($c !== null) {
                    $rows = [];
                    $cum = 0;
                    foreach ($c['counts'] as $i => $count) {
                        $cum += $count;
                        $rows[] = '['.$r($c['from'] + $i * $c['width']).'; '.$r($c['from'] + ($i + 1) * $c['width']).'): '.$count.' (cumulative '.$cum.')';
                    }
                    $line = 'classes '.implode(', ', $rows).'; total='.$cum;

                    if (! empty($figure['data'])) {
                        $counts = array_count_values(array_map('strval', $figure['data']));
                        ksort($counts, SORT_NUMERIC);
                        $each = implode(', ', array_map(fn ($v, $n) => "{$v}×{$n}", array_keys($counts), $counts));

                        return $line.'; each value: '.$each.'; raw data: '.$describe($figure['data']);
                    }

                    return $line;
                }
                break;
        }
        if (! empty($figure['cats']) && ($figure['plot'] ?? null) === 'dot') {
            return implode('; ', array_map(fn ($c) => "{$c['label']}={$r($c['value'])}", $figure['cats']));
        }

        return ! empty($figure['data']) ? $describe($figure['data']) : null;
    }
}
