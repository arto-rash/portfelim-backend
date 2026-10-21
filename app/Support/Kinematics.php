<?php

namespace App\Support;

/**
 * The numbers a projectile or motion-graph figure stands for, worked out the
 * way the frontend draws them (lib/figures/projectile.ts, motion.ts): a
 * throw's highest point, range and flight time, a graph's slopes and the
 * area under it. AnswerChecker checks keys against them, and the answer
 * reviewer is given them in words.
 */
final class Kinematics
{
    public const V0 = [1, 100];

    public const ANGLE = [-80, 90];

    public const H0 = [0, 500];

    public const MAX_POINTS = 8;

    /** What a throw question asks, by the words the books use (az, ru, en). */
    private const ASKED = [
        'height' => '/maksimal\s+hündürl|ən\s+(?:böyük|yüksək)\s+(?:hündürl|nöqt)|qalxma\s+hündürl|qalx(?:a|dığı)\s+(?:ən|maksimal)|максимальн\w*\s+высот|наибольш\w*\s+высот|высот\w*\s+подъ[её]м|max(?:imum)?\s+height|highest\s+point/iu',
        'range' => '/uçuş\s+(?:uzaqlığ|məsafə)|üfüqi\s+(?:\S+\s+){0,3}(?:məsafə|uzaqlıq)|nə\s+qədər\s+uzağa|дальност|по\s+горизонтали\s+пролет|\brange\b|horizontal\s+distance|how\s+far/iu',
        'landing_speed' => '/(?:yerə|torpağa)\s+düş(?:mə|düyü)\s+an\w*\s+(?:\S+\s+){0,2}sürət|скорост\w*\s+(?:\S+\s+){0,3}(?:в\s+момент\s+)?(?:падени|приземлени)|(?:speed|velocity)\s+(?:\S+\s+){0,3}(?:land|hits?\s+the\s+ground)/iu',
        'time' => '/uçuş\s+(?:müddət|vaxt)|havada\s+(?:nə\s+qədər|neçə)|neçə\s+saniyə(?:\s+\S+){0,3}\s+(?:yerə|torpağa)\s+düş|время\s+пол[её]т|сколько\s+времени|time\s+of\s+flight|how\s+long/iu',
    ];

    /** What the drawing calls each asked quantity: a label that replaces its written value. */
    private const LABEL = ['height' => 'H', 'range' => 'L', 'landing_speed' => 'v'];

    /**
     * A throw's numbers, kept in range as the drawing keeps them.
     *
     * @return array{vx: float, vy: float, g: float, h0: float, time: float, height: float, apex_time: float, range: float, landing_speed: float}
     */
    public static function projectile(array $figure): array
    {
        $v0 = max(self::V0[0], min(self::V0[1], (float) ($figure['v0'] ?? 20)));
        $angle = max(self::ANGLE[0], min(self::ANGLE[1], (float) ($figure['angle'] ?? 45)));
        $h0 = max(self::H0[0], min(self::H0[1], (float) ($figure['h0'] ?? 0)));
        $g = (float) ($figure['g'] ?? 10) === 9.8 ? 9.8 : 10.0;
        $a = deg2rad($angle);
        $vx = abs($v0 * cos($a)) < 1e-9 ? 0.0 : $v0 * cos($a);
        $vy = $v0 * sin($a);
        $time = ($vy + sqrt($vy * $vy + 2 * $g * $h0)) / $g;
        $vyLand = $vy - $g * $time;

        return [
            'vx' => $vx, 'vy' => $vy, 'g' => $g, 'h0' => $h0, 'time' => $time,
            'height' => $h0 + ($vy > 0 ? $vy * $vy / (2 * $g) : 0),
            'apex_time' => $vy > 0 ? $vy / $g : 0.0,
            'range' => $vx * $time,
            'landing_speed' => hypot($vx, $vyLand),
        ];
    }

    /**
     * The one throw quantity a question asks (height, range, time), or null
     * when it asks none or several.
     */
    public static function asked(string $prompt): ?string
    {
        $found = array_keys(array_filter(self::ASKED, fn ($re) => preg_match($re, $prompt) === 1));

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * The throw the question is about: its figure, with g as the problem
     * gives it — null when the problem's numbers are not the drawing's (the
     * key would then be checked against the wrong throw).
     *
     * @return array<string, mixed>|null
     */
    public static function throwOf(array $figure, string $prompt): ?array
    {
        if (($figure['kind'] ?? null) !== 'projectile') {
            return null;
        }
        if (preg_match('/g\s*=\s*9[.,]8|9[.,]8\s*(?:m\/s|м\/с)/u', $prompt)) {
            $figure['g'] = 9.8;
        }
        // Each given the student needs is in the problem or written on the drawing.
        if (empty($figure['show']['values'])) {
            $numbers = array_map(fn ($n) => (float) str_replace(',', '.', $n), preg_match_all('/\d+(?:[.,]\d+)?/', $prompt, $m) ? $m[0] : []);
            foreach (array_filter([$figure['v0'] ?? null, $figure['angle'] ?? null, ($figure['h0'] ?? 0) > 0 ? $figure['h0'] : null], fn ($v) => $v !== null) as $given) {
                $has = false;
                foreach ($numbers as $n) {
                    $has = $has || abs($n - (float) $given) < 1e-6 || abs($n + (float) $given) < 1e-6;
                }
                if (! $has && ! ((float) $given === 0.0)) {
                    return null;
                }
            }
        }

        return $figure;
    }

    /** The value a throw question asks for. */
    public static function value(array $figure, string $asked): float
    {
        return self::projectile($figure)[$asked];
    }

    /** The figure with the asked value named, never written on it ("H", not "H = 5 m"). */
    public static function hideAnswer(array $figure, string $asked): array
    {
        if (isset(self::LABEL[$asked]) && ! empty($figure['show']['values'])) {
            $figure['labels'][self::LABEL[$asked]] = self::LABEL[$asked];
        }

        return $figure;
    }

    /**
     * A motion graph's points, kept usable as the drawing keeps them.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function points(array $figure): array
    {
        $out = [];
        foreach ((array) ($figure['points'] ?? []) as $p) {
            if (! is_array($p) || ! is_numeric($p[0] ?? null) || ! is_numeric($p[1] ?? null) || ($out !== [] && (float) $p[0] <= end($out)[0])) {
                continue;
            }
            $out[] = [(float) $p[0], (float) $p[1]];
        }

        return count($out) >= 2 ? array_slice($out, 0, self::MAX_POINTS) : [[0.0, 0.0], [4.0, 8.0]];
    }

    /** The graph's value at time t, straight between points. */
    public static function valueAt(array $pts, float $t): float
    {
        if ($t <= $pts[0][0]) {
            return $pts[0][1];
        }
        for ($i = 1; $i < count($pts); $i++) {
            [$t0, $v0] = $pts[$i - 1];
            [$t1, $v1] = $pts[$i];
            if ($t <= $t1) {
                return $v0 + ($v1 - $v0) * ($t - $t0) / ($t1 - $t0);
            }
        }

        return end($pts)[1];
    }

    /** The area under the graph between two times (signed): on a v–t graph, the displacement. */
    public static function area(array $pts, float $from, float $to): float
    {
        [$lo, $hi] = [min($from, $to), max($from, $to)];
        $cuts = [$lo, ...array_values(array_filter(array_column($pts, 0), fn ($t) => $t > $lo && $t < $hi)), $hi];
        $area = 0.0;
        for ($i = 1; $i < count($cuts); $i++) {
            $area += (self::valueAt($pts, $cuts[$i - 1]) + self::valueAt($pts, $cuts[$i])) / 2 * ($cuts[$i] - $cuts[$i - 1]);
        }

        return $area;
    }

    /** The distance the shaded stretch of a v–t graph stands for, or null when nothing is shaded. */
    public static function shadedDistance(array $figure): ?float
    {
        if (($figure['kind'] ?? null) !== 'motion' || ($figure['graph'] ?? 'v') !== 'v' || ! is_array($figure['shade'] ?? null)) {
            return null;
        }
        $pts = self::points($figure);

        return self::area($pts, max(0, (float) $figure['shade'][0]), min(end($pts)[0], (float) $figure['shade'][1]));
    }

    /** What a question asks of a motion graph, by the words the books use. */
    private const GRAPH_ASKED = [
        'change' => '/sürət\w*\s+dəyiş|изменени\w*\s+скорост|change\s+(?:in|of)\s+(?:speed|velocity)/iu',
        'acceleration' => '/təcil|ускорени|acceleration/iu',
        'distance' => '/\byol\w*|məsafə|путь|пройденн|расстояни|distance/iu',
        'displacement' => '/yerdəyişmə|перемещени|displacement/iu',
        'speed' => '/sürət|скорост|speed|velocity/iu',
    ];

    /**
     * The time span a question names: "ilk 4 saniyə", "0 s-dən 2 s-yə",
     * "2–6 s", "first 4 s". Null when it names none.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function span(string $prompt): ?array
    {
        $t = str_replace(['$', '\\text{', '\\mathrm{', '}', '{', ','], ['', '', '', '', '', '.'], $prompt);
        $unit = '\s*(?:s\b|san\w*|с\b|сек\w*|seconds?)';
        if (preg_match('/(?:ilk|İlk|первы\w+|first)\s+(\d+(?:\.\d+)?)'.$unit.'/iu', $t, $m)) {
            return [0.0, (float) $m[1]];
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:'.$unit.')?\s*[–—-]\s*(\d+(?:\.\d+)?)'.$unit.'/iu', $t, $m)
            || preg_match('/(\d+(?:\.\d+)?)'.$unit.'\S{0,6}\s+(?:\S+\s+){0,2}?(\d+(?:\.\d+)?)'.$unit.'/iu', $t, $m)) {
            return (float) $m[2] > (float) $m[1] ? [(float) $m[1], (float) $m[2]] : null;
        }

        return null;
    }

    /**
     * The number a motion-graph question asks, read off its graph over the
     * span it names: a speed off an s–t graph, an acceleration, distance or
     * displacement off a v–t graph, a change of speed off an a–t graph (no
     * span named: the whole graph). Null when the question asks none of
     * these, or the answer is
     * not one number (a speed over pieces of different slopes).
     */
    public static function graphValue(array $figure, string $prompt): ?float
    {
        if (($figure['kind'] ?? null) !== 'motion') {
            return null;
        }
        $graph = in_array($figure['graph'] ?? null, ['s', 'a'], true) ? $figure['graph'] : 'v';
        $pts = self::points($figure);
        // No span named: the whole graph.
        [$a, $b] = self::span($prompt) ?? [$pts[0][0], end($pts)[0]];
        if ($a < $pts[0][0] - 1e-9 || $b > end($pts)[0] + 1e-9) {
            return null;
        }
        $asked = null;
        foreach (self::GRAPH_ASKED as $name => $re) {
            if (preg_match($re, $prompt)) {
                $asked = $name;
                break;
            }
        }
        // The slope over the span, when the span lies on one straight piece.
        $slope = function () use ($pts, $a, $b): ?float {
            foreach (array_column($pts, 0) as $t) {
                if ($t > $a + 1e-9 && $t < $b - 1e-9) {
                    return null;
                }
            }

            return (self::valueAt($pts, $b) - self::valueAt($pts, $a)) / ($b - $a);
        };

        return match ([$graph, $asked]) {
            ['s', 'speed'] => ($k = $slope()) !== null ? abs($k) : null,
            ['v', 'acceleration'] => $slope(),
            ['v', 'displacement'] => self::area($pts, $a, $b),
            // The path: the area with the speed's sign ignored, so a body that turns back counts both ways.
            ['v', 'distance'] => self::path($pts, $a, $b),
            ['a', 'change'] => self::area($pts, $a, $b),
            default => null,
        };
    }

    /** The distance gone between two times on a v–t graph: the area of |v|. */
    private static function path(array $pts, float $from, float $to): float
    {
        $cuts = [$from, ...array_values(array_filter(array_column($pts, 0), fn ($t) => $t > $from && $t < $to)), $to];
        $sum = 0.0;
        for ($i = 1; $i < count($cuts); $i++) {
            [$t0, $t1] = [$cuts[$i - 1], $cuts[$i]];
            [$v0, $v1] = [self::valueAt($pts, $t0), self::valueAt($pts, $t1)];
            if ($v0 * $v1 >= 0) {
                $sum += abs($v0 + $v1) / 2 * ($t1 - $t0);
            } else {
                // Through zero: two triangles.
                $tz = $t0 + ($t1 - $t0) * abs($v0) / (abs($v0) + abs($v1));
                $sum += abs($v0) / 2 * ($tz - $t0) + abs($v1) / 2 * ($t1 - $tz);
            }
        }

        return $sum;
    }

    /** Whether a question asks the distance travelled (the shaded area). */
    public static function asksDistance(string $prompt): bool
    {
        return preg_match('/\byol\w*|məsafə|yerdəyişmə|путь|расстояни|перемещени|distance|displacement/iu', $prompt) === 1;
    }

    /** The figure put into words with what follows from it, for the answer reviewer. */
    public static function describe(array $figure): ?string
    {
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        if (($figure['kind'] ?? null) === 'projectile') {
            $m = self::projectile($figure);
            $v0 = hypot($m['vx'], $m['vy']);
            $angle = rad2deg(atan2($m['vy'], $m['vx']));

            return "A body thrown at {$n($v0)} m/s at {$n($angle)}° to the horizontal from a height of {$n($m['h0'])} m, g = {$n($m['g'])} m/s². "
                ."Highest point {$n($m['height'])} m above the ground, reached after {$n($m['apex_time'])} s; it lands after {$n($m['time'])} s, "
                ."{$n($m['range'])} m away, at {$n($m['landing_speed'])} m/s. Horizontal speed {$n($m['vx'])} m/s throughout.";
        }
        if (($figure['kind'] ?? null) === 'motion') {
            $graph = in_array($figure['graph'] ?? null, ['s', 'a'], true) ? $figure['graph'] : 'v';
            $pts = self::points($figure);
            $unit = ['s' => 'm', 'v' => 'm/s', 'a' => 'm/s²'][$graph];
            $text = "{$graph}–t graph ({$unit} against s), straight pieces through ".implode(', ', array_map(fn ($p) => "({$n($p[0])} s; {$n($p[1])} {$unit})", $pts)).'.';
            $pieces = [];
            for ($i = 1; $i < count($pts); $i++) {
                $slope = ($pts[$i][1] - $pts[$i - 1][1]) / ($pts[$i][0] - $pts[$i - 1][0]);
                $area = self::area($pts, $pts[$i - 1][0], $pts[$i][0]);
                $pieces[] = "{$n($pts[$i - 1][0])}–{$n($pts[$i][0])} s: ".match ($graph) {
                    's' => "speed {$n($slope)} m/s",
                    'v' => "acceleration {$n($slope)} m/s², distance {$n(abs($area))} m",
                    'a' => "change of speed {$n($area)} m/s",
                };
            }
            $text .= ' '.implode('; ', $pieces).'.';
            if ($graph === 'v') {
                $text .= ' Distance over the whole graph '.$n(array_sum(array_map(fn ($i) => abs(self::area($pts, $pts[$i - 1][0], $pts[$i][0])), range(1, count($pts) - 1)))).' m.';
                if (($d = self::shadedDistance($figure)) !== null) {
                    $text .= " The shaded area ({$n((float) $figure['shade'][0])}–{$n((float) $figure['shade'][1])} s) is {$n($d)} m.";
                }
            }

            return $text;
        }

        return null;
    }
}
