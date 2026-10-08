<?php

namespace App\Support;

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

    public const KINDS = ['graph', 'solid'];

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
    private const EXPR = '/^[0-9a-z+\-*\/^().,\s]{1,120}$/';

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
        };
        if ($clean === null) {
            return null;
        }

        $alt = self::text($figure['alt'] ?? null, 200);
        $clean = ['v' => self::VERSION, 'kind' => $figure['kind']] + $clean + ($alt !== null ? ['alt' => $alt] : []);

        return strlen((string) json_encode($clean)) <= self::MAX_BYTES ? $clean : null;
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

    /** An expression in x the parser understands, lowercased, or null. */
    private static function expression(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $expr = strtolower(trim(str_replace(['−', '·', '×', 'π'], ['-', '*', '*', 'pi'], $value)));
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
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
