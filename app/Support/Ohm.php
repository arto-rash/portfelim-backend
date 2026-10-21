<?php

namespace App\Support;

/**
 * A circuit's numbers, as the frontend draws it (lib/figures/ohm.ts): a
 * source and 1–3 resistors in series or parallel, I = U/R. The unknown is
 * the quantity the drawing writes "?" for.
 */
final class Ohm
{
    public const UNKNOWNS = ['I', 'U', 'U1', 'R', 'R1', 'R2', 'R3', 'I1', 'I2', 'I3'];

    /** @return array<string, mixed> */
    public static function facts(array $f): array
    {
        $rs = array_map('floatval', array_slice((array) ($f['resistors'] ?? [4, 6]), 0, 3)) ?: [4.0, 6.0];
        $u = (float) ($f['voltage'] ?? 12);
        $parallel = ($f['wiring'] ?? 'series') === 'parallel';
        $total = $parallel ? 1 / array_sum(array_map(fn ($r) => 1 / $r, $rs)) : array_sum($rs);
        $i = $u / $total;
        $all = ['I' => $i, 'U' => $u, 'R' => $total, 'U1' => ($parallel ? $u / $rs[0] : $i) * $rs[0]];
        foreach ($rs as $k => $r) {
            $all['R'.($k + 1)] = $r;
            $all['I'.($k + 1)] = $parallel ? $u / $r : $i;
        }

        return ['wiring' => $parallel ? 'parallel' : 'series', 'resistors' => $rs, 'all' => $all, 'value' => $all[$f['unknown'] ?? ''] ?? null];
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'ohm' ? self::facts($figure)['value'] : null;
    }

    /** What the question gives: the resistors (but the one asked) and the voltage (unless asked or read off a meter). @return list<array{0: float, 1: string}> */
    public static function givens(array $figure): array
    {
        $f = self::facts($figure);
        $u = (string) ($figure['unknown'] ?? '');
        $out = [];
        foreach ($f['resistors'] as $k => $r) {
            if ($u !== 'R'.($k + 1) && $u !== 'R') {
                $out[] = [$r, 'n'];
            }
        }
        if (! in_array($u, ['U', 'R'], true) && ! str_starts_with($u, 'R')) {
            $out[] = [$f['all']['U'], 'n'];
        }

        return $out;
    }

    /**
     * A circuit whose marked unknown the question itself gives (the model's
     * slip: "I = ?" on a question stating 4 A and asking R): the "?" moves to
     * the one quantity the question leaves out — the total R when it names
     * the whole circuit's resistance.
     */
    public static function withAskedUnknown(array $figure, string $prompt): array
    {
        if (($figure['kind'] ?? null) !== 'ohm') {
            return $figure;
        }
        $f = self::facts($figure);
        $numbers = array_map(fn ($n) => (float) str_replace(',', '.', $n), preg_match_all('/\d+(?:[.,]\d+)?/', $prompt, $m) ? $m[0] : []);
        $given = fn (float $v) => array_filter($numbers, fn ($n) => abs($n - $v) < 1e-6) !== [];
        $u = (string) ($figure['unknown'] ?? '');
        if ($u !== '' && ! $given((float) $f['value'])) {
            return $figure;
        }
        $missing = array_keys(array_filter($f['all'], fn ($v, $k) => $k !== $u && ! $given($v), ARRAY_FILTER_USE_BOTH));
        $total = preg_match('/ümumi\s+müqavimət|ekvivalent|общее\s+сопротивлен|эквивалентн|total\s+resistance|equivalent/iu', $prompt) === 1;
        $pick = $total && in_array('R', $missing, true) ? 'R' : (count($missing) === 1 ? $missing[0] : null);

        return $pick !== null ? ['unknown' => $pick] + $figure : $figure;
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'ohm') {
            return null;
        }
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        $f = self::facts($figure);
        $a = $f['all'];

        return "A circuit: a source of U = {$n($a['U'])} V, resistors ".implode(', ', array_map($n, $f['resistors']))." Ω in {$f['wiring']}; total R = {$n($a['R'])} Ω, current I = {$n($a['I'])} A"
            .($f['wiring'] === 'series' ? ", the voltmeter across R1 reads {$n($a['U1'])} V" : ', the voltmeter across the source reads '.$n($a['U']).' V').'.'
            .(! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].' = '.$n((float) $f['value']).'.' : '');
    }
}
