<?php

namespace App\Support;

/**
 * Archimedes' force, as the frontend draws it (lib/figures/buoyancy.ts):
 * a floating body's part under the surface (ρ/ρ_liquid), the buoyant force
 * ρ_liquid·g·V_under, a dynamometer's reading in air and in a liquid, a
 * measuring cylinder's rise. Volumes in cm³.
 */
final class Buoyancy
{
    public const UNKNOWNS = ['FA', 'rho', 'V', 'P1', 'P2', 'part'];

    /** @return array<string, mixed> */
    public static function facts(array $f): array
    {
        $g = (float) ($f['g'] ?? 10) === 9.8 ? 9.8 : 10.0;
        $setup = $f['setup'] ?? 'float';
        $liquid = (float) ($f['liquid'] ?? 1000);
        $volume = (float) ($f['volume'] ?? 200);
        $vm3 = $volume / 1e6;
        $rho = (float) ($f['rho'] ?? ($setup === 'float' ? 600 : 2700));
        $p1 = $rho * $g * $vm3;
        if ($setup !== 'float' && (float) ($f['p1'] ?? 0) > 0) {
            $p1 = (float) $f['p1'];
            $rho = $p1 / ($g * $vm3);
        }
        $part = $setup === 'float' && $rho < $liquid ? $rho / $liquid : 1.0;
        $fa = $liquid * $g * $vm3 * $part;
        $all = ['FA' => $fa, 'rho' => $rho, 'V' => $volume, 'P1' => $p1, 'P2' => max(0.0, $p1 - $fa), 'part' => $part];

        return ['setup' => $setup, 'liquid' => $liquid, 'v1' => (float) ($f['v1'] ?? 100)] + $all + ['value' => $all[$f['unknown'] ?? ''] ?? null];
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'buoyancy' ? self::facts($figure)['value'] : null;
    }

    /** The numbers the question must give. @return list<array{0: float, 1: string}> */
    public static function givens(array $figure): array
    {
        $f = self::facts($figure);
        $u = (string) ($figure['unknown'] ?? '');
        $keys = match ($f['setup']) {
            'hang' => ['P1' => $f['P1'], 'V' => $f['V']],
            'cylinder' => ['v1' => $f['v1']],
            default => ['rho' => $f['rho'], 'V' => $f['V']],
        };
        unset($keys[$u]);

        return array_values(array_map(fn ($v) => [(float) $v, 'n'], $keys));
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'buoyancy') {
            return null;
        }
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        $f = self::facts($figure);
        $asked = ! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].' = '.$n((float) $f['value']).'.' : '';

        return match ($f['setup']) {
            'hang' => "A body of volume {$n($f['V'])} cm³ on a dynamometer: {$n($f['P1'])} N in air, {$n($f['P2'])} N in a liquid of density {$n($f['liquid'])} kg/m³; buoyant force {$n($f['FA'])} N, body's density {$n($f['rho'])} kg/m³.".$asked,
            'cylinder' => "A measuring cylinder: {$n($f['v1'])} cm³ of liquid, ".$n($f['v1'] + $f['V'])." cm³ with the body in it: the body's volume {$n($f['V'])} cm³.".$asked,
            default => "A body of density {$n($f['rho'])} kg/m³ and volume {$n($f['V'])} cm³ in a liquid of {$n($f['liquid'])} kg/m³: ".($f['part'] < 1 ? 'it floats, '.$n($f['part']).' of it under the surface' : 'it sinks').", buoyant force {$n($f['FA'])} N.".$asked,
        };
    }
}
