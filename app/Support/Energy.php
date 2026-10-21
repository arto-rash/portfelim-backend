<?php

namespace App\Support;

/**
 * A body sliding along a track without friction, as the frontend draws it
 * (lib/figures/energy.ts): Ep = mgh, Ek = E − Ep, v = √(2Ek/m) at each of
 * its points A, B, C, D.
 */
final class Energy
{
    /** @return array{total: float, points: list<array{name: string, h: float, ep: float, ek: float, v: ?float}>, value: ?float} */
    public static function facts(array $f): array
    {
        $m = (float) ($f['mass'] ?? 1);
        $g = (float) ($f['g'] ?? 10) === 9.8 ? 9.8 : 10.0;
        $pts = array_values(array_slice((array) ($f['points'] ?? []), 0, 4));
        $v0 = (float) ($f['speed'] ?? 0);
        $total = $m * $g * (float) ($pts[0]['h'] ?? 0) + $m * $v0 * $v0 / 2;
        $points = array_map(function ($p, $i) use ($m, $g, $total) {
            $ep = $m * $g * (float) ($p['h'] ?? 0);
            $ek = $total - $ep;

            return ['name' => (string) ($p['name'] ?? 'ABCD'[$i]), 'h' => (float) ($p['h'] ?? 0), 'ep' => $ep, 'ek' => max(0.0, $ek), 'v' => $ek >= -1e-9 ? sqrt(2 * max(0.0, $ek) / $m) : null];
        }, $pts, array_keys($pts));
        $value = null;
        if (preg_match('/^(Ep|Ek|v|h)([A-D])$/', (string) ($f['unknown'] ?? ''), $mm)) {
            foreach ($points as $p) {
                if ($p['name'] === $mm[2]) {
                    $value = match ($mm[1]) {
                        'Ep' => $p['ep'], 'Ek' => $p['v'] === null ? null : $p['ek'], 'v' => $p['v'], default => $p['h'],
                    };
                }
            }
        }

        return ['total' => $total, 'points' => $points, 'value' => $value];
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'energy' ? self::facts($figure)['value'] : null;
    }

    /** The mass and the heights (but the one asked) the question must give. @return list<array{0: float, 1: string}> */
    public static function givens(array $figure): array
    {
        $u = (string) ($figure['unknown'] ?? '');
        $out = [[(float) ($figure['mass'] ?? 1), 'n']];
        foreach ((array) ($figure['points'] ?? []) as $i => $p) {
            $name = (string) ($p['name'] ?? 'ABCD'[$i]);
            if ((float) ($p['h'] ?? 0) > 0 && $u !== 'h'.$name) {
                $out[] = [(float) $p['h'], 'len'];
            }
        }

        return $out;
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'energy') {
            return null;
        }
        $n = fn (?float $v) => $v === null ? 'never reached' : rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
        $f = self::facts($figure);

        return 'A body of mass '.$n((float) ($figure['mass'] ?? 1)).' kg sliding without friction, total energy '.$n($f['total']).' J: '
            .implode('; ', array_map(fn ($p) => "{$p['name']} at {$n($p['h'])} m — Ep {$n($p['ep'])} J, Ek {$n($p['ek'])} J, v {$n($p['v'])} m/s", $f['points'])).'.'
            .(! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].' = '.$n($f['value']).'.' : '');
    }
}
