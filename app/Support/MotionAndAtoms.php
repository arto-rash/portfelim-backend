<?php

namespace App\Support;

/**
 * Oscillators, the atom and its nucleus, collisions and circular motion worked out as the frontend draws them: an
 * oscillator's period (lib/figures/oscillation.ts), an atom's photon, a
 * half-life and a decay chain (nucleus.ts), a collision (collision.ts),
 * circular motion (circular.ts). Each: its value of the unknown, the givens
 * a question must state, and the figure in words for the answer reviewer.
 */
final class MotionAndAtoms
{
    public const KINDS = ['oscillation', 'nucleus', 'collision', 'circular'];

    /** @return array{value: ?float, givens: list<float>, words: string} */
    public static function facts(array $f): array
    {
        $u = (string) ($f['unknown'] ?? '');
        $n = fn (?float $v) => $v === null ? '—' : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        switch ($f['kind'] ?? null) {
            case 'oscillation':
                $g = (float) ($f['g'] ?? 10) === 9.8 ? 9.8 : 10.0;
                $pend = ($f['setup'] ?? 'pendulum') !== 'spring';
                [$l, $m, $k, $a] = [(float) ($f['length'] ?? 1), (float) ($f['mass'] ?? 0.4), (float) ($f['k'] ?? 40), (float) ($f['amplitude'] ?? 0.05)];
                $t = $pend ? 2 * M_PI * sqrt($l / $g) : 2 * M_PI * sqrt($m / $k);
                $all = ['T' => $t, 'f' => 1 / $t, 'l' => $l, 'm' => $m, 'k' => $k, 'A' => $a];
                $givens = $pend ? ['l' => $l] : ['m' => $m, 'k' => $k];
                // T or f asked from l (or m, k); l (or m, k) asked from T.
                $given = in_array($u, ['T', 'f'], true) ? array_values($givens) : [$t];

                return ['value' => $all[$u] ?? null, 'givens' => $given, 'words' => ($pend ? "A pendulum {$n($l)} m long" : "A {$n($m)} kg mass on a {$n($k)} N/m spring").", amplitude {$n($a)} m: period {$n($t)} s, frequency {$n(1 / $t)} Hz."];
            case 'nucleus':
                $setup = $f['setup'] ?? 'levels';
                if ($setup === 'levels') {
                    $levels = array_map('floatval', (array) ($f['levels'] ?? [-13.6, -3.4, -1.51, -0.85]));
                    sort($levels);
                    $tr = (array) (($f['transitions'] ?? [])[0] ?? ['from' => 3, 'to' => 2]);
                    $e = isset($levels[$tr['from'] - 1], $levels[$tr['to'] - 1]) ? abs($levels[$tr['from'] - 1] - $levels[$tr['to'] - 1]) : null;

                    return ['value' => $u === 'E' ? $e : null, 'givens' => [], 'words' => 'Energy levels '.implode(', ', array_map($n, $levels))." eV; a transition from n = {$tr['from']} to n = {$tr['to']}, photon energy {$n($e)} eV."];
                }
                if ($setup === 'decay') {
                    [$n0, $half] = [(float) ($f['n0'] ?? 1000), (float) ($f['half'] ?? 2)];
                    $at = (float) ($f['at'] ?? $half * 2);
                    $left = $n0 / 2 ** ($at / $half);

                    return ['value' => match ($u) {
                        'N' => $left, 'T' => $half, default => null
                    }, 'givens' => $u === 'N' ? [$n0, $at] : [], 'words' => "A half-life curve: N0 = {$n($n0)}, half-life {$n($half)}; after {$n($at)} there are {$n($left)} left."];
                }
                [$z, $a] = [(int) ($f['z'] ?? 92), (int) ($f['a'] ?? 238)];
                $steps = (array) ($f['steps'] ?? ['alpha', 'beta']);
                foreach ($steps as $s) {
                    [$z, $a] = $s === 'alpha' ? [$z - 2, $a - 4] : [$z + 1, $a];
                }

                return ['value' => match ($u) {
                    'Z' => (float) $z, 'A' => (float) $a, default => null
                }, 'givens' => [], 'words' => 'A decay chain from Z = '.($f['z'] ?? 92).', A = '.($f['a'] ?? 238).' through '.implode(', ', $steps)." decays: it ends at Z = {$z}, A = {$a}."];
            case 'collision':
                [$m1, $m2] = array_map('floatval', (array) ($f['masses'] ?? [2, 1]));
                [$v1, $v2] = array_map('floatval', (array) ($f['before'] ?? [3, 0]));
                $p = $m1 * $v1 + $m2 * $v2;
                $stick = ! empty($f['stick']);
                $joined = $p / ($m1 + $m2);
                [$u1, $u2] = $stick ? [$joined, $joined] : [(($m1 - $m2) * $v1 + 2 * $m2 * $v2) / ($m1 + $m2), (($m2 - $m1) * $v2 + 2 * $m1 * $v1) / ($m1 + $m2)];
                $all = ['u' => $joined, 'u1' => $u1, 'u2' => $u2, 'p' => $p];

                return ['value' => $all[$u] ?? null, 'givens' => array_values(array_filter([$m1, $m2, abs($v1), abs($v2)], fn ($v) => $v > 0)),
                    'words' => "Two bodies, {$n($m1)} kg at {$n($v1)} m/s and {$n($m2)} kg at {$n($v2)} m/s (+ to the right), ".($stick ? "stick together and move at {$n($joined)} m/s" : "collide elastically: after, {$n($u1)} and {$n($u2)} m/s").", total momentum {$n($p)} kg·m/s."];
            case 'circular':
                $r = (float) ($f['radius'] ?? 2);
                $v = (float) ($f['speed'] ?? 0) > 0 ? (float) $f['speed'] : ((float) ($f['period'] ?? 0) > 0 ? 2 * M_PI * $r / (float) $f['period'] : 4);
                $t = 2 * M_PI * $r / $v;
                $all = ['R' => $r, 'v' => $v, 'T' => $t, 'f' => 1 / $t, 'omega' => $v / $r, 'a' => $v * $v / $r];

                return ['value' => $all[$u] ?? null, 'givens' => array_values(array_filter([$u !== 'R' ? $r : null, ! in_array($u, ['v'], true) && isset($f['speed']) ? $v : null])),
                    'words' => "A body going round a circle of radius {$n($r)} m at {$n($v)} m/s: period {$n($t)} s, angular speed {$n($v / $r)} rad/s, acceleration toward the centre {$n($v * $v / $r)} m/s²."];
        }

        return ['value' => null, 'givens' => [], 'words' => ''];
    }

    public static function value(array $figure): ?float
    {
        return self::facts($figure)['value'];
    }

    public static function describe(array $figure): ?string
    {
        if (! in_array($figure['kind'] ?? null, self::KINDS, true)) {
            return null;
        }
        $f = self::facts($figure);

        return $f['words'].(! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].'.' : '');
    }
}
