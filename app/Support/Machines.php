<?php

namespace App\Support;

/**
 * The numbers a simple-machine figure stands for, worked out the way the
 * frontend draws it (lib/figures/machine.ts): a lever balanced about its
 * pivot (F₁l₁ = F₂l₂), ideal pulleys (F = P / ropes), an inclined plane
 * (F = P·h / l) — and a spring (F = kx), which the same figure draws.
 * The figure's `unknown` is what the student finds; AnswerChecker checks the
 * key against it and the answer reviewer is given the rest in words.
 */
final class Machines
{
    public const MAX_FORCES = 4;

    public const ROPES = [2, 6];

    public const UNKNOWNS = ['F1', 'F2', 'F3', 'F4', 'l1', 'l2', 'l3', 'l4', 'effort', 'load', 'h', 'l', 'k', 'x', 'force'];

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
        if ($machine === 'pulley') {
            $setup = in_array($f['setup'] ?? null, ['movable', 'tackle'], true) ? $f['setup'] : 'fixed';
            $ropes = match ($setup) {
                'fixed' => 1,
                'movable' => 2,
                default => (int) max(self::ROPES[0], min(self::ROPES[1], round((float) ($f['ropes'] ?? 4)))),
            };
            $load = (float) ($f['load'] ?? 200);
            $effort = $load / $ropes;

            return ['machine' => 'pulley', 'setup' => $setup, 'ropes' => $ropes, 'load' => $load, 'effort' => $effort,
                'value' => match ($unknown) {
                    'effort' => $effort, 'load' => $load, default => null
                }];
        }
        if ($machine === 'incline') {
            $length = (float) ($f['length'] ?? 2);
            $height = min((float) ($f['height'] ?? 0.5), $length * 0.95);
            $load = (float) ($f['load'] ?? 100);
            $effort = $load * $height / $length;

            return ['machine' => 'incline', 'length' => $length, 'height' => $height, 'load' => $load, 'effort' => $effort,
                'value' => match ($unknown) {
                    'effort' => $effort, 'load' => $load, 'h' => $height, 'l' => $length, default => null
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
        $forces = array_map(fn ($g) => ['at' => (float) $g['at'], 'size' => (float) $g['size'], 'up' => ! empty($g['up'])], (array) ($f['forces'] ?? []));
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

    /** Whether the unknown is a length (an arm, a stretch), which an answer may give in centimetres. */
    public static function isLength(array $figure): bool
    {
        return preg_match('/^(l[1-4]?|x|h)$/', (string) ($figure['unknown'] ?? '')) === 1;
    }

    /**
     * The givens the student needs from the drawing, as numbers: a question
     * whose numbers are not these is about another machine than the one drawn.
     *
     * @return list<array{0: float, 1: bool}> value and whether it is a length
     */
    public static function givens(array $figure): array
    {
        $f = self::facts($figure);
        $u = (string) ($figure['unknown'] ?? '');

        return match ($f['machine']) {
            'pulley' => [$u === 'load' ? [$f['effort'], false] : [$f['load'], false]],
            'incline' => array_values(array_filter([
                $u !== 'load' ? [$f['load'], false] : null,
                in_array($u, ['load', 'h', 'l'], true) ? [$f['effort'], false] : null,
                $u !== 'h' ? [$f['height'], true] : null,
                $u !== 'l' ? [$f['length'], true] : null,
            ])),
            'spring' => array_values(array_filter([
                $u !== 'k' ? [$f['k'], false] : null,
                $u !== 'force' ? [$f['force'], false] : null,
                $u !== 'x' && $u !== '' ? [$f['x'], true] : null,
            ])),
            default => array_merge(...array_map(fn ($g, $i) => array_values(array_filter([
                $u !== 'F'.($i + 1) ? [$g['size'], false] : null,
                $u !== 'l'.($i + 1) && $g['arm'] > 1e-9 ? [$g['arm'], true] : null,
            ])), $f['forces'], array_keys($f['forces']))),
        };
    }

    /** Whether the problem's text gives every number the drawing does (a length in metres or centimetres). */
    public static function matchesPrompt(array $figure, string $prompt): bool
    {
        if (! empty($figure['show']['values'])) {
            return true;
        }
        $numbers = array_map(fn ($n) => (float) str_replace(',', '.', $n), preg_match_all('/\d+(?:[.,]\d+)?/', $prompt, $m) ? $m[0] : []);
        foreach (self::givens($figure) as [$v, $isLength]) {
            $found = false;
            foreach ($numbers as $n) {
                $found = $found || abs($n - $v) < 1e-6 || ($isLength && abs($n - $v * 100) < 1e-6);
            }
            if (! $found) {
                return false;
            }
        }

        return true;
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

        return match ($f['machine']) {
            'pulley' => 'Ideal pulleys ('.$f['setup'].', '.$f['ropes'].' rope(s) holding the load): load P = '.$n($f['load']).' N, pull F = '.$n($f['effort']).' N.'.$asked,
            'incline' => "An ideal inclined plane {$n($f['length'])} m long and {$n($f['height'])} m high: a load P = {$n($f['load'])} N pulled up along it by F = {$n($f['effort'])} N.".$asked,
            'spring' => "A spring with k = {$n($f['k'])} N/m stretched by F = {$n($f['force'])} N: x = {$n($f['x'])} m (".$n($f['x'] * 100).' cm).'.$asked,
            default => "A balanced lever {$n($f['length'])} m long, pivot {$n($f['pivot'])} m from the left end; forces from the left: "
                .implode('; ', array_map(fn ($g, $i) => 'F'.($i + 1)." = {$n($g['size'])} N ".($g['up'] ? 'up' : 'down')." at {$n($g['at'])} m, arm l".($i + 1)." = {$n($g['arm'])} m", $f['forces'], array_keys($f['forces']))).'.'.$asked,
        };
    }
}
