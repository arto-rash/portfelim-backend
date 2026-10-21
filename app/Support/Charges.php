<?php

namespace App\Support;

/**
 * Electric charges, as the frontend draws them (lib/figures/charges.ts): the
 * Coulomb force between the first two point charges (q in nC, places in cm),
 * or a uniform field between plates (U in V, d in cm) and the force qE.
 */
final class Charges
{
    public const UNKNOWNS = ['F', 'E', 'r'];

    /** @return array<string, mixed> */
    public static function facts(array $f): array
    {
        $u = (string) ($f['unknown'] ?? '');
        if (($f['setup'] ?? 'points') === 'plates') {
            $e = (float) ($f['voltage'] ?? 100) / ((float) ($f['gap'] ?? 2) / 100);
            $force = abs((float) ($f['charge'] ?? 2)) * 1e-9 * $e;

            return ['setup' => 'plates', 'E' => $e, 'F' => $force, 'r' => null, 'value' => match ($u) {
                'E' => $e, 'F' => $force, default => null
            }];
        }
        $c = array_values((array) ($f['charges'] ?? []));
        if (count($c) < 2) {
            return ['setup' => 'points', 'E' => null, 'F' => null, 'r' => null, 'value' => null];
        }
        $r = hypot((float) $c[1]['x'] - (float) $c[0]['x'], (float) $c[1]['y'] - (float) $c[0]['y']);
        $force = $r > 0 ? 9e9 * abs((float) $c[0]['q'] * (float) $c[1]['q']) * 1e-18 / ($r / 100) ** 2 : null;

        return ['setup' => 'points', 'E' => null, 'F' => $force, 'r' => $r, 'value' => match ($u) {
            'F' => $force, 'r' => $r, default => null
        }];
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'charges' ? self::facts($figure)['value'] : null;
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'charges') {
            return null;
        }
        $f = self::facts($figure);
        $n = fn (?float $v) => $v === null ? '—' : (abs($v) < 0.01 || abs($v) >= 1e6 ? sprintf('%.3g', $v) : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.'));
        $asked = ! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].' = '.$n($f['value']).'.' : '';
        if ($f['setup'] === 'plates') {
            return 'A uniform field between plates: U = '.$n((float) ($figure['voltage'] ?? 100)).' V, d = '.$n((float) ($figure['gap'] ?? 2)).' cm, E = '.$n($f['E']).' V/m; a charge of '.$n((float) ($figure['charge'] ?? 2)).' nC feels F = '.$n($f['F']).' N.'.$asked;
        }

        return 'Point charges (nC, at x; y in cm): '.implode(', ', array_map(fn ($c) => $n((float) $c['q']).' at ('.$n((float) $c['x']).'; '.$n((float) $c['y']).')', (array) ($figure['charges'] ?? [])))
            .'; the first two are '.$n($f['r']).' cm apart, the Coulomb force between them '.$n($f['F']).' N.'.$asked;
    }
}
