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
