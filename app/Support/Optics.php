<?php

namespace App\Support;

/**
 * Light bending, worked out as the frontend draws it (lib/figures/optics.ts):
 * Snell's law at a boundary (n₁·sin α = n₂·sin β) and its critical angle,
 * a ray's deviation through a prism, the image one or two thin lenses make
 * (1/F = 1/d + 1/f). The figure's `unknown` is what the student finds.
 */
final class Optics
{
    public const UNKNOWNS = ['beta', 'critical', 'deviation', 'image'];

    /** @return array<string, mixed> */
    public static function facts(array $f): array
    {
        $unknown = (string) ($f['unknown'] ?? '');
        $setup = $f['setup'] ?? 'refraction';
        if ($setup === 'prism') {
            $n = (float) ($f['n'] ?? 1.5);
            $apex = (float) ($f['apex'] ?? 60);
            $i = (float) ($f['angle'] ?? 40);
            $r1 = rad2deg(asin(sin(deg2rad($i)) / $n));
            $s = $n * sin(deg2rad($apex - $r1));
            $exit = abs($s) <= 1 ? rad2deg(asin($s)) : null;
            $deviation = $exit === null ? null : $i + $exit - $apex;

            return compact('setup', 'n', 'apex', 'i', 'r1', 'exit', 'deviation') + ['value' => $unknown === 'deviation' ? $deviation : null];
        }
        if ($setup === 'lenses') {
            $lenses = array_slice((array) ($f['lenses'] ?? [['x' => 0, 'f' => 10]]), 0, 2);
            usort($lenses, fn ($a, $b) => $a['x'] <=> $b['x']);
            $from = ['x' => (float) ($f['object']['x'] ?? -30), 'h' => (float) ($f['object']['h'] ?? 4)];
            $images = [];
            foreach ($lenses as $l) {
                $d = (float) $l['x'] - $from['x'];
                $inv = 1 / (float) $l['f'] - 1 / $d;
                if (abs($inv) < 1e-12) {
                    $images[] = null;
                    break;
                }
                $d2 = 1 / $inv;
                $images[] = $from = ['x' => (float) $l['x'] + $d2, 'h' => -$d2 / $d * $from['h'], 'real' => $d2 > 0];
            }
            $last = end($images) ?: null;
            $value = $unknown === 'image' && count($images) === count($lenses) && $last !== null ? $last['x'] - (float) end($lenses)['x'] : null;

            return compact('setup', 'lenses', 'images') + ['value' => $value];
        }
        $n1 = (float) ($f['n1'] ?? 1);
        $n2 = (float) ($f['n2'] ?? 1.5);
        $alpha = (float) ($f['angle'] ?? 40);
        $critical = $n1 > $n2 ? rad2deg(asin($n2 / $n1)) : null;
        $s = $n1 * sin(deg2rad($alpha)) / $n2;
        $beta = $s <= 1 ? rad2deg(asin($s)) : null;

        return compact('setup', 'n1', 'n2', 'alpha', 'beta', 'critical') + ['value' => match ($unknown) {
            'beta' => $beta, 'critical' => $critical, default => null
        }];
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'optics' ? self::facts($figure)['value'] : null;
    }

    /**
     * The numbers the student needs, which the question must give for the
     * drawing to be its own: indices and angles, focal lengths and distances
     * (cm).
     *
     * @return list<float>
     */
    public static function givens(array $figure): array
    {
        $f = self::facts($figure);

        return match ($f['setup']) {
            'prism' => [$f['apex'], $f['n'], $f['i']],
            'lenses' => array_merge(
                array_map(fn ($l) => abs((float) $l['f']), $f['lenses']),
                [(float) $f['lenses'][0]['x'] - (float) ($figure['object']['x'] ?? -30)],
                count($f['lenses']) > 1 ? [(float) $f['lenses'][1]['x'] - (float) $f['lenses'][0]['x']] : [],
            ),
            // Air (n = 1) goes without saying; the angle is not given when the critical angle is asked.
            default => array_values(array_filter([$f['n1'] != 1 ? $f['n1'] : null, $f['n2'] != 1 ? $f['n2'] : null, ($figure['unknown'] ?? '') !== 'critical' ? $f['alpha'] : null], fn ($v) => $v !== null)),
        };
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'optics') {
            return null;
        }
        $n = fn (?float $v) => $v === null ? 'none' : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $f = self::facts($figure);
        $asked = ! empty($figure['unknown']) ? ' The student finds '.$figure['unknown'].' = '.$n($f['value']).'.' : '';

        return match ($f['setup']) {
            'prism' => "A ray into a glass prism (apex angle {$n($f['apex'])}°, n = {$n($f['n'])}) at {$n($f['i'])}° to the normal: inside at {$n($f['r1'])}°, out at {$n($f['exit'])}°, deviated by {$n($f['deviation'])}°.".$asked,
            'lenses' => 'Thin lenses (place, focal length in cm; − diverging): '.implode(', ', array_map(fn ($l) => "({$n((float) $l['x'])}; {$n((float) $l['f'])})", $f['lenses']))
                .'; the object at '.$n((float) ($figure['object']['x'] ?? -30)).' cm; images at '.implode(', ', array_map(fn ($i) => $i === null ? 'infinity' : $n($i['x']).' cm ('.($i['real'] ? 'real' : 'virtual').')', $f['images'])).'.'.$asked,
            default => "A ray from a medium n1 = {$n($f['n1'])} into n2 = {$n($f['n2'])} at α = {$n($f['alpha'])}° to the normal: refracted at β = {$n($f['beta'])}°"
                .($f['critical'] !== null ? ", critical angle {$n($f['critical'])}°" : '').'.'.$asked,
        };
    }
}
