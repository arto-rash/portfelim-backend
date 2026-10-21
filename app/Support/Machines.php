<?php

namespace App\Support;

/**
 * The numbers a simple-machine figure stands for, worked out the way the
 * frontend draws it (lib/figures/machine.ts): a lever balanced about its
 * pivot (F₁l₁ = F₂l₂), pulleys (F = mg / ropes), an inclined plane
 * (F = mg·h / l), a wheel and axle (F·R = mg·r) — each pull divided by the
 * efficiency when it is not ideal — and a spring (F = kx), which the same
 * figure draws. Loads are in N; a figure with `mass` writes them in kg.
 * The figure's `unknown` is what the student finds; AnswerChecker checks the
 * key against it and the answer reviewer is given the rest in words.
 */
final class Machines
{
    public const MAX_FORCES = 4;

    public const ROPES = [2, 6];

    public const UNKNOWNS = ['F1', 'F2', 'F3', 'F4', 'l1', 'l2', 'l3', 'l4', 'effort', 'load', 'h', 'l', 'R', 'r', 'eta', 'k', 'x', 'force'];

    public const EFFICIENCY = [1, 100];

    /**
     * The machine's numbers with its unknown worked out, and that unknown's
     * value (null: none asked, or it cannot balance).
     *
     * @return array<string, mixed>
     */
    public static function facts(array $f): array
    {
        $unknown = (string) ($f['unknown'] ?? '');
        $machine = $f['machine'] ?? 'lever';
        $eta = max(self::EFFICIENCY[0], min(self::EFFICIENCY[1], (float) ($f['efficiency'] ?? 100))) / 100;
        if ($machine === 'pulley') {
            $setup = in_array($f['setup'] ?? null, ['movable', 'tackle'], true) ? $f['setup'] : 'fixed';
            $ropes = match ($setup) {
                'fixed' => 1,
                'movable' => 2,
                default => (int) max(self::ROPES[0], min(self::ROPES[1], round((float) ($f['ropes'] ?? 4)))),
            };
            $load = (float) ($f['load'] ?? 200);
            $effort = $load / $ropes / $eta;

            return ['machine' => 'pulley', 'setup' => $setup, 'ropes' => $ropes, 'load' => $load, 'effort' => $effort, 'efficiency' => $eta * 100,
                'value' => match ($unknown) {
                    'effort' => $effort, 'load' => $load, 'eta' => $eta * 100, default => null
                }];
        }
        if ($machine === 'incline') {
            $length = (float) ($f['length'] ?? 2);
            $height = min((float) ($f['height'] ?? 0.5), $length * 0.95);
            $load = (float) ($f['load'] ?? 100);
            $effort = $load * $height / $length / $eta;

            return ['machine' => 'incline', 'length' => $length, 'height' => $height, 'load' => $load, 'effort' => $effort, 'efficiency' => $eta * 100,
                'value' => match ($unknown) {
                    'effort' => $effort, 'load' => $load, 'h' => $height, 'l' => $length, 'eta' => $eta * 100, default => null
                }];
        }
        if ($machine === 'wheel') {
            $radius = (float) ($f['radius'] ?? 0.5);
            $axle = min((float) ($f['axle'] ?? 0.1), $radius * 0.9);
            $load = (float) ($f['load'] ?? 500);
            $effort = $load * $axle / $radius / $eta;

            return ['machine' => 'wheel', 'radius' => $radius, 'axle' => $axle, 'load' => $load, 'effort' => $effort, 'efficiency' => $eta * 100,
                'value' => match ($unknown) {
                    'effort' => $effort, 'load' => $load, 'R' => $radius, 'r' => $axle, 'eta' => $eta * 100, default => null
                }];
        }
        if ($machine === 'spring') {
            $k = (float) ($f['k'] ?? 200);
            $force = (float) ($f['force'] ?? 10);
            $x = $force / $k;

            return ['machine' => 'spring', 'k' => $k, 'force' => $force, 'x' => $x,
                'value' => match ($unknown) {
                    'k' => $k, 'x' => $x, 'force' => $force, default => null
                }];
        }

        $length = (float) ($f['length'] ?? 1);
        $pivot = (float) ($f['pivot'] ?? $length / 2);
        $forces = array_map(fn ($g) => ['at' => (float) $g['at'], 'size' => (float) $g['size'], 'up' => ! empty($g['up']) && empty($g['box']), 'box' => ! empty($g['box'])], (array) ($f['forces'] ?? []));
        usort($forces, fn ($a, $b) => $a['at'] <=> $b['at']);
        $moment = fn (array $g) => $g['size'] * ($g['at'] - $pivot) * ($g['up'] ? -1 : 1);
        $value = null;
        if (preg_match('/^([Fl])([1-4])$/', $unknown, $m) && isset($forces[(int) $m[2] - 1])) {
            $i = (int) $m[2] - 1;
            $others = 0.0;
            foreach ($forces as $j => $g) {
                $others += $j === $i ? 0 : $moment($g);
            }
            $g = $forces[$i];
            $sign = $g['up'] ? -1 : 1;
            if ($m[1] === 'F' && abs($g['at'] - $pivot) > 1e-9) {
                $size = -$others / (($g['at'] - $pivot) * $sign);
                if ($size > 0) {
                    $forces[$i]['size'] = $value = $size;
                }
            } elseif ($m[1] === 'l') {
                $at = $pivot - $others / ($g['size'] * $sign);
                $side = $g['at'] - $pivot ?: $at - $pivot;
                if ($at >= -1e-9 && $at <= $length + 1e-9 && ($at - $pivot) * $side > 0) {
                    $forces[$i]['at'] = $at;
                    $value = abs($at - $pivot);
                }
            }
        }

        return ['machine' => 'lever', 'length' => $length, 'pivot' => $pivot,
            'forces' => array_map(fn ($g) => $g + ['arm' => abs($g['at'] - $pivot)], $forces), 'value' => $value];
    }

    /** What the student finds, worked out; null when nothing is asked or it cannot balance. */
    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'machine' ? self::facts($figure)['value'] : null;
    }

    /** Whether the unknown is a length (an arm, a stretch, a radius), which an answer may give in centimetres. */
    public static function isLength(array $figure): bool
    {
        return preg_match('/^(l[1-4]?|x|h|R|r)$/', (string) ($figure['unknown'] ?? '')) === 1;
    }

    /** Whether the unknown is a load the figure writes as a mass, which an answer gives in kg (load / g). */
    public static function isMass(array $figure): bool
    {
        if (empty($figure['mass'])) {
            return false;
        }
        $u = (string) ($figure['unknown'] ?? '');
        if ($u === 'load') {
            return true;
        }
        // A lever's hanging load (sorted by place, as the drawing numbers them).
        $forces = self::facts($figure)['forces'] ?? [];

        return preg_match('/^F([1-4])$/', $u, $m) === 1 && ! empty($forces[(int) $m[1] - 1]['box']);
    }

    /** The g a mass is turned into a weight with. */
    public static function g(array $figure): float
    {
        return (float) ($figure['g'] ?? 10) === 9.8 ? 9.8 : 10.0;
    }

    /**
     * The givens the student needs from the drawing, as numbers with what
     * they are ("n" a force, "len" a length, "load" a weight that may be given
     * as a mass, "pct" an efficiency): a question whose numbers are not these
     * is about another machine than the one drawn.
     *
     * @return list<array{0: float, 1: string}>
     */
    public static function givens(array $figure): array
    {
        $f = self::facts($figure);
        $u = (string) ($figure['unknown'] ?? '');
        $not = fn (string $key, float $v, string $kind) => $u !== $key ? [$v, $kind] : null;
        // The pull is a given only when it is what the rest is found from.
        $pull = fn (array $from) => in_array($u, $from, true) ? [$f['effort'], 'n'] : null;
        $eta = fn () => ($f['efficiency'] ?? 100) < 100 - 1e-9 ? $not('eta', $f['efficiency'], 'pct') : null;

        return array_values(array_filter(match ($f['machine']) {
            'pulley' => [$not('load', $f['load'], 'load'), $pull(['load', 'eta']), $eta()],
            'incline' => [$not('load', $f['load'], 'load'), $pull(['load', 'h', 'l', 'eta']), $not('h', $f['height'], 'len'), $not('l', $f['length'], 'len'), $eta()],
            'wheel' => [$not('load', $f['load'], 'load'), $pull(['load', 'R', 'r', 'eta']), $not('R', $f['radius'], 'len'), $not('r', $f['axle'], 'len'), $eta()],
            'spring' => [$not('k', $f['k'], 'n'), $not('force', $f['force'], 'n'), $u !== 'x' && $u !== '' ? [$f['x'], 'len'] : null],
            default => array_merge(...array_map(fn ($g, $i) => [
                $not('F'.($i + 1), $g['size'], $g['box'] ? 'load' : 'n'),
                $g['arm'] > 1e-9 ? $not('l'.($i + 1), $g['arm'], 'len') : null,
            ], $f['forces'], array_keys($f['forces']))),
        }));
    }

    /** Whether the problem's text gives every number the drawing does (a length in m or cm, a load in N or kg). */
    public static function matchesPrompt(array $figure, string $prompt): bool
    {
        if (! empty($figure['show']['values'])) {
            return true;
        }
        $g = self::g($figure);
        $numbers = array_map(fn ($n) => (float) str_replace(',', '.', $n), preg_match_all('/\d+(?:[.,]\d+)?/', $prompt, $m) ? $m[0] : []);
        foreach (self::givens($figure) as [$v, $kind]) {
            $forms = match ($kind) {
                'len' => [$v, $v * 100],
                'load' => [$v, $v / $g],
                default => [$v],
            };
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
     * Every quantity the drawing writes, by its key, with what it is (as
     * givens()): the forces and arms, the load and the pull, h, l, R, r…
     *
     * @return array<string, array{0: float, 1: string}>
     */
    public static function quantities(array $figure): array
    {
        $f = self::facts($figure);
        $out = match ($f['machine']) {
            'pulley' => ['load' => [$f['load'], 'load'], 'effort' => [$f['effort'], 'n']],
            'incline' => ['load' => [$f['load'], 'load'], 'effort' => [$f['effort'], 'n'], 'h' => [$f['height'], 'len'], 'l' => [$f['length'], 'len']],
            'wheel' => ['load' => [$f['load'], 'load'], 'effort' => [$f['effort'], 'n'], 'R' => [$f['radius'], 'len'], 'r' => [$f['axle'], 'len']],
            'spring' => ['k' => [$f['k'], 'n'], 'force' => [$f['force'], 'n'], 'x' => [$f['x'], 'len']],
            default => array_merge(...array_map(fn ($g, $i) => ['F'.($i + 1) => [$g['size'], $g['box'] ? 'load' : 'n']]
                + ($g['arm'] > 1e-9 ? ['l'.($i + 1) => [$g['arm'], 'len']] : []), $f['forces'], array_keys($f['forces']))),
        };
        if (($f['efficiency'] ?? 100) < 100 - 1e-9) {
            $out['eta'] = [$f['efficiency'], 'pct'];
        }

        return $out;
    }

    /**
     * A drawing that writes its values but marks nothing to find, for a
     * question that gives all its numbers but one: that one is what the
     * question asks, so the drawing writes "?" for it instead of a made-up
     * value. Unchanged when it is not that clear.
     */
    public static function withAskedUnknown(array $figure, string $prompt): array
    {
        if (($figure['kind'] ?? null) !== 'machine' || ! empty($figure['unknown']) || empty($figure['show']['values'])) {
            return $figure;
        }
        $g = self::g($figure);
        $numbers = array_map(fn ($n) => (float) str_replace(',', '.', $n), preg_match_all('/\d+(?:[.,]\d+)?/', $prompt, $m) ? $m[0] : []);
        $missing = [];
        foreach (self::quantities($figure) as $key => [$v, $kind]) {
            $forms = match ($kind) {
                'len' => [$v, $v * 100], 'load' => [$v, $v / $g], default => [$v]
            };
            $found = false;
            foreach ($numbers as $n) {
                foreach ($forms as $w) {
                    $found = $found || abs($n - $w) < 1e-6;
                }
            }
            if (! $found) {
                $missing[] = $key;
            }
        }
        if (count($missing) !== 1) {
            return $figure;
        }
        $asked = $figure + ['unknown' => $missing[0]];
        if (self::facts($asked)['value'] !== null) {
            return $asked;
        }
        // A lever that cannot balance as drawn has an arrow the wrong way round: the one whose turning does it.
        foreach ($asked['machine'] === 'lever' ? (array) $asked['forces'] : [] as $j => $g) {
            if (empty($g['box'])) {
                $turned = $asked;
                $turned['forces'][$j] = ['at' => $g['at'], 'size' => $g['size']] + (empty($g['up']) ? ['up' => true] : []);
                if (self::facts($turned)['value'] !== null) {
                    return $turned;
                }
            }
        }

        return $figure;
    }

    /** The figure with its units spelt in a test's language ("Azerbaijani", "ru"…), unless it already has one. */
    public static function inLanguage(array $figure, string $language): array
    {
        $lang = match (true) {
            (bool) preg_match('/^(az|azerbaijani|azərbaycan)/i', $language) => 'az',
            (bool) preg_match('/^(ru|russian|рус)/iu', $language) => 'ru',
            (bool) preg_match('/^(en|english)/i', $language) => 'en',
            default => null,
        };

        return $lang !== null && empty($figure['lang']) ? $figure + ['lang' => $lang] : $figure;
    }

    /** A pulley named in a question, by the words the books use (az, ru, en). */
    private const PULLEY = '/\bblok|polispast|\bблок|полиспаст|pulley|tackle/iu';

    /**
     * Whether a question about pulleys was drawn as a body hanging on a thread
     * (the forces editor's "hanging" scene) — the model's habit — instead of
     * the pulleys themselves.
     */
    public static function misdrawnPulley(?array $figure, string $prompt): bool
    {
        return ($figure['kind'] ?? null) === 'construction' && ($figure['scene']['scene'] ?? null) === 'hanging' && preg_match(self::PULLEY, $prompt) === 1;
    }

    /**
     * The pulleys a question is about, drawn with their quantities named (P,
     * F): fixed, movable or a block and tackle (its ropes, or blocks, as the
     * question counts them). Null when it names none or several kinds, so
     * nothing wrong is drawn.
     *
     * @return array<string, mixed>|null
     */
    public static function pulleyFor(string $prompt): ?array
    {
        $kinds = array_keys(array_filter([
            'tackle' => '/polispast|полиспаст|tackle/iu',
            'fixed' => '/tərpənməz|sabit\s+blok|неподвижн|fixed/iu',
            'movable' => '/(?<!\S)tərpənən|(?<!не)подвижн|movable/iu',
        ], fn ($re) => preg_match($re, $prompt) === 1));
        if (count($kinds) !== 1) {
            return null;
        }
        $ropes = preg_match('/(\d)\s*(?:ip|iplə|ipli|blok|верёв|верев|блок|ropes?|pulleys?)/iu', $prompt, $m) ? (int) $m[1] : 4;

        return FigureSpec::clean(['kind' => 'machine', 'machine' => 'pulley', 'setup' => $kinds[0], 'ropes' => $ropes, 'load' => 100,
            'alt' => match ($kinds[0]) {
                'fixed' => 'A fixed pulley', 'movable' => 'A movable pulley', default => 'A block and tackle'
            }]);
    }

    /** The figure put into words with what follows from it, for the answer reviewer. */
    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'machine') {
            return null;
        }
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        $f = self::facts($figure);
        $asked = ($figure['unknown'] ?? '') !== '' ? ' The student finds '.$figure['unknown'].($f['value'] !== null ? ' = '.$n($f['value']) : ' (it cannot balance as drawn)').'.' : '';
        if (! empty($figure['mass'])) {
            $asked .= ' Loads are written as masses: m = weight / g, g = '.$n(self::g($figure)).' N/kg.';
        }

        return match ($f['machine']) {
            'pulley' => 'Pulleys ('.$f['setup'].', '.$f['ropes'].' rope(s) holding the load): load mg = '.$n($f['load']).' N, pull F = '.$n($f['effort']).' N, efficiency '.$n($f['efficiency']).'%.'.$asked,
            'incline' => "An inclined plane {$n($f['length'])} m long and {$n($f['height'])} m high: a load mg = {$n($f['load'])} N pulled up along it by F = {$n($f['effort'])} N, efficiency {$n($f['efficiency'])}%.".$asked,
            'wheel' => "A wheel and axle, wheel radius R = {$n($f['radius'])} m, axle radius r = {$n($f['axle'])} m: a load mg = {$n($f['load'])} N on the axle's rope, the pull F = {$n($f['effort'])} N on the wheel's, efficiency {$n($f['efficiency'])}%.".$asked,
            'spring' => "A spring with k = {$n($f['k'])} N/m stretched by F = {$n($f['force'])} N: x = {$n($f['x'])} m (".$n($f['x'] * 100).' cm).'.$asked,
            default => "A balanced lever {$n($f['length'])} m long, pivot {$n($f['pivot'])} m from the left end; forces from the left: "
                .implode('; ', array_map(fn ($g, $i) => 'F'.($i + 1)." = {$n($g['size'])} N ".($g['up'] ? 'up' : 'down')." at {$n($g['at'])} m, arm l".($i + 1)." = {$n($g['arm'])} m", $f['forces'], array_keys($f['forces']))).'.'.$asked,
        };
    }
}
