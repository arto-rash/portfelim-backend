<?php

namespace App\Support;

/**
 * Pressure in liquids, as the frontend draws it (lib/figures/pressure.ts):
 * p = ρgh at a depth, a U-tube's ρ₁h₁ = ρ₂h₂, a press's F₁/S₁ = F₂/S₂. The
 * unknown is worked out from the other three.
 */
final class Pressure
{
    public const UNKNOWNS = ['p', 'rho1', 'rho2', 'h1', 'h2', 'f1', 'f2', 's1', 's2'];

    /** @return array<string, mixed> */
    public static function facts(array $f): array
    {
        $u = (string) ($f['unknown'] ?? '');
        $g = (float) ($f['g'] ?? 10) === 9.8 ? 9.8 : 10.0;
        $setup = $f['setup'] ?? 'vessels';
        if ($setup === 'utube') {
            [$r1, $r2, $h1, $h2] = [(float) ($f['rho1'] ?? 800), (float) ($f['rho2'] ?? 1000), (float) ($f['h1'] ?? 0.1), (float) ($f['h2'] ?? 0.08)];
            match ($u) {
                'rho1' => $r1 = $r2 * $h2 / $h1,
                'rho2' => $r2 = $r1 * $h1 / $h2,
                'h1' => $h1 = $r2 * $h2 / $r1,
                default => $h2 = $r1 * $h1 / $r2,
            };
            $all = ['rho1' => $r1, 'rho2' => $r2, 'h1' => $h1, 'h2' => $h2];

            return ['setup' => 'utube'] + $all + ['value' => $all[$u] ?? null];
        }
        if ($setup === 'press') {
            [$f1, $f2, $s1, $s2] = [(float) ($f['f1'] ?? 100), (float) ($f['f2'] ?? 2000), (float) ($f['s1'] ?? 5), (float) ($f['s2'] ?? 100)];
            match ($u) {
                'f1' => $f1 = $f2 * $s1 / $s2,
                's1' => $s1 = $f1 * $s2 / $f2,
                's2' => $s2 = $f2 * $s1 / $f1,
                default => $f2 = $f1 * $s2 / $s1,
            };
            $all = ['f1' => $f1, 'f2' => $f2, 's1' => $s1, 's2' => $s2];

            return ['setup' => 'press'] + $all + ['value' => $all[$u] ?? null];
        }
        $rho = (float) ($f['rho'] ?? 1000);
        $depth = (float) ($f['depth'] ?? 0.3);
        $p = $rho * $g * $depth;

        return ['setup' => 'vessels', 'rho' => $rho, 'depth' => $depth, 'p' => $p, 'value' => $u === 'p' ? $p : null];
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'pressure' ? self::facts($figure)['value'] : null;
    }

    public static function isLength(array $figure): bool
    {
        return in_array($figure['unknown'] ?? null, ['h1', 'h2'], true);
    }

    /** The numbers the question must give: every quantity but the one asked (lengths in m or cm). @return list<array{0: float, 1: string}> */
    public static function givens(array $figure): array
    {
        $f = self::facts($figure);
        $u = (string) ($figure['unknown'] ?? '');
        $keys = match ($f['setup']) {
            'utube' => ['rho1' => 'n', 'rho2' => 'n', 'h1' => 'len', 'h2' => 'len'],
            'press' => ['f1' => 'n', 'f2' => 'n', 's1' => 'n', 's2' => 'n'],
            default => ['rho' => 'n', 'depth' => 'len'],
        };
        unset($keys[$u]);

        return array_values(array_map(fn ($k, $kind) => [$f[$k], $kind], array_keys($keys), $keys));
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'pressure') {
            return null;
        }
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        $f = self::facts($figure);
        $asked = ! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].' = '.$n((float) $f['value']).'.' : '';

        return match ($f['setup']) {
            'utube' => "A U-tube: a liquid of density ρ1 = {$n($f['rho1'])} kg/m³ stands h1 = {$n($f['h1'])} m over its boundary with one of ρ2 = {$n($f['rho2'])} kg/m³, which stands h2 = {$n($f['h2'])} m over it on the other side.".$asked,
            'press' => "A hydraulic press: F1 = {$n($f['f1'])} N on S1 = {$n($f['s1'])} cm², F2 = {$n($f['f2'])} N on S2 = {$n($f['s2'])} cm².".$asked,
            default => "Connected vessels with a liquid of density {$n($f['rho'])} kg/m³ at one level; a point {$n($f['depth'])} m deep, pressure there {$n($f['p'])} Pa.".$asked,
        };
    }
}
