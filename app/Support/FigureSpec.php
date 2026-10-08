<?php

namespace App\Support;

use App\Services\FigurePictures;

/**
 * The figure under a question — a function graph, a 3D solid… — as data, not
 * an image: `{v: 1, kind: "graph" | "solid", …}`. The frontend renderer
 * (lib/figures) draws it; PDF and Word get a PNG of it (FigureImages).
 *
 * Everything that stores a figure passes it through clean(), whoever wrote
 * it: the teacher's editor or the model. Known kinds and fields only,
 * numbers finite and in range, strings short, lists bounded — anything else
 * is dropped, and a figure with nothing drawable left is null, never a broken
 * figure saved for the renderer to choke on.
 */
final class FigureSpec
{
    public const VERSION = 1;

    public const KINDS = ['graph', 'solid', 'shape', 'image'];

    public const SHAPES = ['triangle', 'right_triangle', 'circle', 'rectangle', 'square', 'parallelogram', 'trapezoid', 'polygon'];

    public const SOLIDS = ['cube', 'cuboid', 'cylinder', 'cone', 'sphere', 'hemisphere', 'pyramid4', 'pyramid3', 'prism3', 'frustum'];

    /** Dimensions a solid can have, and the labels it can carry (d: diagonal, l: slant). */
    private const DIMS = ['a', 'b', 'c', 'r', 'h', 'r2'];

    private const LABELS = ['a', 'b', 'c', 'r', 'h', 'r2', 'd', 'l'];

    private const MAX_FUNCTIONS = 5;

    private const MAX_POINTS = 30;

    private const MAX_LINES = 6;

    /** Keeps the stored JSON small whatever a client sends. */
    private const MAX_BYTES = 8192;

    /** An expression: numbers, x, operators, brackets and function names — nothing that could be code. */
    private const EXPR = '/^[0-9a-z+\-*\/^().,|\s]{1,120}$/';

    private const FUNCS = ['sin', 'cos', 'tan', 'cot', 'sqrt', 'cbrt', 'abs', 'ln', 'log', 'exp', 'pi', 'e', 'x'];

    /** @return array<string, mixed>|null */
    public static function clean(mixed $figure): ?array
    {
        if (! is_array($figure) || ! in_array($figure['kind'] ?? null, self::KINDS, true)) {
            return null;
        }

        $clean = match ($figure['kind']) {
            'graph' => self::graph($figure),
            'solid' => self::solid($figure),
            'shape' => self::shape($figure),
            'image' => self::image($figure),
        };
        if ($clean === null) {
            return null;
        }

        $alt = self::text($figure['alt'] ?? null, 200);
        $clean = ['v' => self::VERSION, 'kind' => $figure['kind']] + $clean + ($alt !== null ? ['alt' => $alt] : []);

        return strlen((string) json_encode($clean)) <= self::MAX_BYTES ? $clean : null;
    }

    /**
     * One figure per answer option, aligned with the options: null where an
     * option has none, null altogether when none has one.
     *
     * @return list<array<string, mixed>|null>|null
     */
    public static function cleanList(mixed $figures, int $count): ?array
    {
        if (! is_array($figures) || $count < 1) {
            return null;
        }
        $clean = array_map(fn (int $i) => self::clean($figures[$i] ?? null), range(0, $count - 1));

        return array_filter($clean) === [] ? null : $clean;
    }

    /** @return array<string, mixed>|null */
    private static function graph(array $f): ?array
    {
        $functions = [];
        foreach (self::list($f['functions'] ?? []) as $fn) {
            $expr = is_array($fn) ? self::expression($fn['expr'] ?? null) : null;
            if ($expr === null) {
                continue;
            }
            // Capped after dropping the bad ones, so a bad entry never costs a good one its place.
            if (count($functions) === self::MAX_FUNCTIONS) {
                break;
            }
            $functions[] = array_filter([
                'expr' => $expr,
                'label' => self::text($fn['label'] ?? null, 40),
                'dashed' => ($fn['dashed'] ?? false) === true ? true : null,
                'domain' => self::range($fn['domain'] ?? null),
            ], fn ($v) => $v !== null);
        }

        $points = [];
        foreach (self::list($f['points'] ?? []) as $p) {
            $x = is_array($p) ? self::number($p['x'] ?? null) : null;
            $y = is_array($p) ? self::number($p['y'] ?? null) : null;
            if ($x === null || $y === null) {
                continue;
            }
            if (count($points) === self::MAX_POINTS) {
                break;
            }
            $points[] = array_filter(['x' => $x, 'y' => $y, 'label' => self::text($p['label'] ?? null, 20)], fn ($v) => $v !== null);
        }

        // Asymptotes and other straight guides: x = a (vertical) or y = b.
        $lines = [];
        foreach (self::list($f['lines'] ?? []) as $l) {
            $axis = is_array($l) ? ($l['axis'] ?? null) : null;
            $at = is_array($l) ? self::number($l['at'] ?? null) : null;
            if (! in_array($axis, ['x', 'y'], true) || $at === null) {
                continue;
            }
            if (count($lines) === self::MAX_LINES) {
                break;
            }
            $lines[] = array_filter(['axis' => $axis, 'at' => $at, 'label' => self::text($l['label'] ?? null, 20)], fn ($v) => $v !== null);
        }

        if ($functions === [] && $points === []) {
            return null;
        }

        $view = null;
        if (is_array($f['view'] ?? null)) {
            $x = self::range([$f['view']['xmin'] ?? null, $f['view']['xmax'] ?? null]);
            $y = self::range([$f['view']['ymin'] ?? null, $f['view']['ymax'] ?? null]);
            $view = $x && $y ? ['xmin' => $x[0], 'xmax' => $x[1], 'ymin' => $y[0], 'ymax' => $y[1]] : null;
        }

        return array_filter([
            'functions' => $functions,
            'points' => $points,
            'lines' => $lines,
            'view' => $view,
            'grid' => is_bool($f['grid'] ?? null) ? $f['grid'] : null,
            'xlabel' => self::text($f['xlabel'] ?? null, 10),
            'ylabel' => self::text($f['ylabel'] ?? null, 10),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** @return array<string, mixed>|null */
    private static function solid(array $f): ?array
    {
        $shape = $f['shape'] ?? null;
        if (! in_array($shape, self::SOLIDS, true)) {
            return null;
        }

        $dims = [];
        foreach (self::DIMS as $key) {
            $n = self::number($f['dims'][$key] ?? null);
            if ($n !== null && $n > 0 && $n <= 1000) {
                $dims[$key] = $n;
            }
        }

        $labels = [];
        foreach (self::LABELS as $key) {
            $text = self::text($f['labels'][$key] ?? null, 20);
            if ($text !== null) {
                $labels[$key] = $text;
            }
        }

        $show = [];
        foreach (['hidden', 'radius', 'height', 'diagonal'] as $key) {
            if (is_bool($f['show'][$key] ?? null)) {
                $show[$key] = $f['show'][$key];
            }
        }

        $view = null;
        $azimuth = self::number($f['view']['azimuth'] ?? null);
        $elevation = self::number($f['view']['elevation'] ?? null);
        if ($azimuth !== null && $elevation !== null) {
            $view = ['azimuth' => max(-180, min(180, $azimuth)), 'elevation' => max(-89, min(89, $elevation))];
        }

        return array_filter([
            'shape' => $shape,
            'dims' => $dims,
            'labels' => $labels,
            'show' => $show,
            'view' => $view,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * A stored picture (FigurePictures): only a name that class made, its
     * size, and the credit a found picture's license requires.
     *
     * @return array<string, mixed>|null
     */
    private static function image(array $f): ?array
    {
        $file = $f['file'] ?? null;
        if (! is_string($file) || ! FigurePictures::validName($file)) {
            return null;
        }
        $w = self::number($f['width'] ?? null);
        $h = self::number($f['height'] ?? null);
        $credit = is_array($f['credit'] ?? null) ? array_filter([
            'author' => self::text($f['credit']['author'] ?? null, 80),
            'license' => self::text($f['credit']['license'] ?? null, 40),
            'source_url' => is_string($f['credit']['source_url'] ?? null) && preg_match('#^https://[^\s"<>]{1,300}$#', $f['credit']['source_url']) ? $f['credit']['source_url'] : null,
        ], fn ($v) => $v !== null) : [];

        return array_filter([
            'file' => $file,
            'width' => $w !== null && $w > 0 ? (int) $w : null,
            'height' => $h !== null && $h > 0 ? (int) $h : null,
            'credit' => $credit,
            'query' => self::text($f['query'] ?? null, 120),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** @return array<string, mixed>|null */
    private static function shape(array $f): ?array
    {
        $shape = $f['shape'] ?? null;
        if (! in_array($shape, self::SHAPES, true)) {
            return null;
        }

        $dims = [];
        foreach (['a', 'b', 'c', 'r', 'h'] as $key) {
            $n = self::number($f['dims'][$key] ?? null);
            if ($n !== null && $n > 0 && $n <= 1000) {
                $dims[$key] = $n;
            }
        }
        $n = self::number($f['dims']['n'] ?? null);
        if ($n !== null && $n >= 3 && $n <= 12) {
            $dims['n'] = (int) round($n);
        }
        $angle = self::number($f['dims']['angle'] ?? null);
        if ($angle !== null && $angle > 0 && $angle < 180) {
            $dims['angle'] = $angle;
        }

        // Corners a teacher dragged: 3 to 12 points, each a finite pair.
        $points = [];
        foreach (array_slice(self::list($f['points'] ?? []), 0, 12) as $p) {
            $x = is_array($p) ? self::number($p[0] ?? null) : null;
            $y = is_array($p) ? self::number($p[1] ?? null) : null;
            if ($x === null || $y === null) {
                $points = [];
                break;
            }
            $points[] = [$x, $y];
        }
        if (count($points) < 3 || $shape === 'circle') {
            $points = [];
        }

        $texts = fn (string $key, int $max) => array_map(
            fn ($t) => self::text($t, 20) ?? '',
            array_slice(self::list($f[$key] ?? []), 0, $max),
        );
        $trim = fn (array $list) => array_reverse(array_values(array_reduce(
            array_reverse($list),
            fn (array $carry, string $t) => $carry === [] && $t === '' ? [] : [...$carry, $t],
            [],
        )));

        $show = [];
        foreach (['diagonal', 'radius', 'diameter', 'height', 'chord'] as $key) {
            if (is_bool($f['show'][$key] ?? null)) {
                $show[$key] = $f['show'][$key];
            }
        }

        return array_filter([
            'shape' => $shape,
            'dims' => $dims,
            'points' => $points,
            'vertices' => $trim($texts('vertices', 12)),
            'sides' => $trim($texts('sides', 13)),
            'angles' => $trim($texts('angles', 12)),
            'show' => $show,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * Side labels that agree with the drawing. A model sometimes writes the
     * right numbers on the wrong sides ("8 sm" on a hypotenuse of 10). When
     * every number on the figure fits exactly the side of that length, the
     * labels are moved there (the unnumbered ones, like "?", fill the sides
     * left, in order); when the numbers cannot be placed, the figure is
     * dropped: a figure that contradicts its question is worse than none.
     *
     * For generated figures only — a teacher may draw one not to scale.
     *
     * @param  array<string, mixed>|null  $figure  a cleaned figure
     * @return array<string, mixed>|null
     */
    public static function reconcileSideLabels(?array $figure): ?array
    {
        if (($figure['kind'] ?? null) !== 'shape' || empty($figure['sides']) || ! empty($figure['points'])) {
            return $figure;
        }
        // Written angles shape the figure (the renderer builds it from them);
        // the lengths below do not model that, so such figures are left as they are.
        // (A right triangle's "90°" only says where the right angle is.)
        foreach ($figure['angles'] ?? [] as $angle) {
            $marksRightAngle = $figure['shape'] === 'right_triangle' && str_contains((string) $angle, '90');
            if (preg_match('/\d/', (string) $angle) && ! $marksRightAngle) {
                return $figure;
            }
        }
        $lengths = self::sideLengths($figure);
        if ($lengths === null) {
            return $figure;
        }
        $n = count($lengths);
        $labels = array_pad(array_slice($figure['sides'], 0, $n), $n, '');
        $extra = array_slice($figure['sides'], $n);
        $number = function (string $label): ?float {
            return preg_match('/\d+(?:[.,]\d+)?/', $label, $m) ? (float) str_replace(',', '.', $m[0]) : null;
        };
        $fits = fn (?float $v, float $len) => $v !== null && abs($v - $len) <= max(0.02 * $len, 0.01);

        $numbered = array_filter($labels, fn ($l) => $number($l) !== null);
        $ok = true;
        foreach ($numbered as $i => $l) {
            $ok = $ok && $fits($number($l), $lengths[$i]);
        }
        if ($ok) {
            return $figure;
        }

        // Place each number on a free side of its length; then the rest, in order.
        $placed = array_fill(0, $n, null);
        foreach ($numbered as $l) {
            $slot = null;
            foreach ($lengths as $i => $len) {
                if ($placed[$i] === null && $fits($number($l), $len)) {
                    $slot = $i;
                    break;
                }
            }
            if ($slot === null) {
                return null;
            }
            $placed[$slot] = $l;
        }
        $rest = array_values(array_diff_key($labels, $numbered));
        foreach ($placed as $i => $l) {
            if ($l === null) {
                $placed[$i] = array_shift($rest) ?? '';
            }
        }
        $figure['sides'] = [...$placed, ...$extra];

        return $figure;
    }

    /** @return list<float>|null each side's length, side i from vertex i to i+1 */
    private static function sideLengths(array $f): ?array
    {
        $d = $f['dims'] ?? [];
        $a = $d['a'] ?? null;
        $b = $d['b'] ?? null;
        $c = $d['c'] ?? null;

        switch ($f['shape']) {
            case 'triangle':
                if ($b && $c && ! $a && ! empty($d['angle'])) {
                    $a = sqrt($b * $b + $c * $c - 2 * $b * $c * cos(deg2rad($d['angle'])));
                }

                return $a && $b && $c ? [$c, $a, $b] : null;
            case 'right_triangle':
                if (! $a || ! $b) {
                    return null;
                }
                $k = 2;
                foreach ($f['angles'] ?? [] as $i => $t) {
                    if ($i < 3 && str_contains((string) $t, '90')) {
                        $k = $i;
                        break;
                    }
                }
                $lengths = [];
                $lengths[($k + 2) % 3] = $a;
                $lengths[$k] = $b;
                $lengths[($k + 1) % 3] = sqrt($a * $a + $b * $b);
                ksort($lengths);

                return array_values($lengths);
            case 'rectangle':
            case 'parallelogram':
                return $a && $b ? [$a, $b, $a, $b] : null;
            case 'square':
                return $a ? [$a, $a, $a, $a] : null;
            case 'trapezoid':
                $h = $d['h'] ?? null;
                if (! $a || ! $b || ! $h) {
                    return null;
                }
                $leg = sqrt($h * $h + (($a - $b) / 2) ** 2);

                return [$a, $leg, $b, $leg];
            default:
                return null;
        }
    }

    /** An expression in x the parser understands, lowercased, or null. */
    private static function expression(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $expr = strtolower(trim(str_replace(['−', '·', '×', '⋅', 'π'], ['-', '*', '*', '*', 'pi'], $value)));
        if (preg_match(self::EXPR, $expr) !== 1) {
            return null;
        }
        // Every word must be a known function or constant.
        preg_match_all('/[a-z]+/', $expr, $words);
        foreach ($words[0] as $word) {
            if (! in_array($word, self::FUNCS, true)) {
                return null;
            }
        }

        return $expr;
    }

    /** @return array{0: float, 1: float}|null */
    private static function range(mixed $value): ?array
    {
        if (! is_array($value) || count($value) !== 2) {
            return null;
        }
        $a = self::number($value[0] ?? null);
        $b = self::number($value[1] ?? null);

        return $a !== null && $b !== null && $b > $a && $b - $a <= 20000 ? [$a, $b] : null;
    }

    private static function number(mixed $value): int|float|null
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            return null;
        }
        $n = (float) $value;
        if (! is_finite($n) || abs($n) > 10000) {
            return null;
        }
        $n = round($n, 4);

        return $n == (int) $n ? (int) $n : $n;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        // Labels are drawn as text, not typeset: "$x_1=1$" is written x_1=1
        // (the renderer subscripts it), never with its dollar signs.
        $text = trim(preg_replace('/\s+/u', ' ', str_replace('$', '', strip_tags($value))) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
