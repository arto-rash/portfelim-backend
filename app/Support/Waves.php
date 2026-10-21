<?php

namespace App\Support;

/**
 * The numbers a wave figure stands for (frontend lib/figures/wave.ts): its
 * wavelength λ, amplitude A and period T, and what follows from them,
 * f = 1/T and v = λ/T. The figure's `unknown` is what the student finds.
 */
final class Waves
{
    public const UNKNOWNS = ['lambda', 'A', 'T', 'f', 'v'];

    /** @return array{length: float, period: ?float, amplitude: float, frequency: ?float, speed: ?float, value: ?float} */
    public static function facts(array $f): array
    {
        $length = (float) ($f['length'] ?? 2);
        $period = isset($f['period']) && (float) $f['period'] > 0 ? (float) $f['period'] : null;
        $amplitude = (float) ($f['amplitude'] ?? 0.5);
        $frequency = $period ? 1 / $period : null;
        $speed = $period ? $length / $period : null;
        $all = ['lambda' => $length, 'T' => $period, 'A' => $amplitude, 'f' => $frequency, 'v' => $speed];

        return compact('length', 'period', 'amplitude', 'frequency', 'speed') + ['value' => $all[$f['unknown'] ?? ''] ?? null];
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'wave' ? self::facts($figure)['value'] : null;
    }

    /** Whether the unknown is a length (λ, A), which an answer may give in centimetres. */
    public static function isLength(array $figure): bool
    {
        return in_array($figure['unknown'] ?? null, ['lambda', 'A'], true);
    }

    /**
     * The numbers the student needs that are not read off the drawing's
     * axes: the period when the wave is drawn against distance, its length
     * when drawn against time. A question that does not give them is about
     * another wave.
     *
     * @return list<array{0: float, 1: string}>
     */
    public static function givens(array $figure): array
    {
        $w = self::facts($figure);
        $u = (string) ($figure['unknown'] ?? '');
        $byTime = ($figure['axis'] ?? 'x') === 't' && ($figure['wave'] ?? '') !== 'longitudinal';
        $needsT = in_array($u, ['f', 'v'], true);

        return array_values(array_filter([
            ! $byTime && $needsT && $w['period'] !== null ? [$w['period'], 'n'] : null,
            $byTime && $u === 'v' ? [$w['length'], 'len'] : null,
        ]));
    }

    /**
     * A wave that writes its values when the question asks the student to
     * read them off: the values go (the grid still gives them), and the one
     * asked, when it is clear, is written "?".
     */
    public static function withoutAnswers(array $figure, string $prompt): array
    {
        if (($figure['kind'] ?? null) !== 'wave' || empty($figure['show']['values'])) {
            return $figure;
        }
        $w = self::facts($figure);
        $byTime = ($figure['axis'] ?? 'x') === 't';
        $numbers = array_map(fn ($n) => (float) str_replace(',', '.', $n), preg_match_all('/\d+(?:[.,]\d+)?/', $prompt, $m) ? $m[0] : []);
        $given = fn (?float $v) => $v === null || array_filter($numbers, fn ($n) => abs($n - $v) < 1e-6 || abs($n - $v * 100) < 1e-6) !== [];
        // What the drawing writes on itself, and whether the question states it.
        $drawn = array_filter([
            'lambda' => $byTime ? null : $w['length'],
            'A' => ($figure['wave'] ?? '') === 'longitudinal' ? null : $w['amplitude'],
            'T' => $w['period'],
        ], fn ($v) => $v !== null);
        $missing = array_keys(array_filter($drawn, fn ($v) => ! $given($v)));
        if ($missing === []) {
            return $figure;
        }
        $figure['show']['values'] = false;
        if (empty($figure['unknown']) && count($missing) === 1) {
            $figure['unknown'] = $missing[0];
        }

        return $figure;
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'wave') {
            return null;
        }
        $n = fn (?float $v) => $v === null ? 'not given' : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        $w = self::facts($figure);
        $kind = ($figure['wave'] ?? '') === 'longitudinal' ? 'A longitudinal wave' : 'A transverse wave drawn against '.(($figure['axis'] ?? 'x') === 't' ? 'time' : 'distance');

        return "{$kind}: wavelength λ = {$n($w['length'])} m, amplitude A = {$n($w['amplitude'])} m, period T = {$n($w['period'])} s, "
            ."frequency f = {$n($w['frequency'])} Hz, speed v = {$n($w['speed'])} m/s."
            .(! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].' = '.$n($w['value']).'.' : '');
    }
}
