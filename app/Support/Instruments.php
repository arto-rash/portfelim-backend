<?php

namespace App\Support;

/**
 * A measuring instrument's reading and scale division, as the frontend draws
 * it (lib/figures/instrument.ts): each instrument's usual scale unless the
 * figure gives its own.
 */
final class Instruments
{
    public const KINDS = ['cylinder', 'dynamometer', 'thermometer', 'ammeter', 'voltmeter', 'ruler', 'stopwatch'];

    /** From, to, numbered every, divisions between. */
    private const SCALES = [
        'cylinder' => [0, 100, 20, 4], 'dynamometer' => [0, 5, 1, 5], 'thermometer' => [-20, 50, 10, 5], 'ammeter' => [0, 3, 1, 5],
        'voltmeter' => [0, 6, 2, 4], 'ruler' => [0, 10, 1, 10], 'stopwatch' => [0, 60, 5, 5],
    ];

    private const UNITS = ['cylinder' => 'mL', 'dynamometer' => 'N', 'thermometer' => '°C', 'ammeter' => 'A', 'voltmeter' => 'V', 'ruler' => 'cm', 'stopwatch' => 's'];

    /** @return array{reading: float, division: float, value: ?float} */
    public static function facts(array $f): array
    {
        [$min, , $step, $minor] = self::SCALES[$f['instrument'] ?? 'cylinder'] ?? self::SCALES['cylinder'];
        $step = (float) ($f['step'] ?? $step);
        $minor = max(1, min(10, (int) round((float) ($f['minor'] ?? $minor))));
        $reading = (float) $f['value'] - (($f['instrument'] ?? '') === 'ruler' ? (float) ($f['start'] ?? 0) : 0);
        $division = $step / $minor;

        return ['reading' => $reading, 'division' => $division, 'value' => match ($f['unknown'] ?? '') {
            'reading' => $reading, 'division' => $division, default => null
        }];
    }

    public static function value(array $figure): ?float
    {
        return ($figure['kind'] ?? null) === 'instrument' ? self::facts($figure)['value'] : null;
    }

    public static function describe(array $figure): ?string
    {
        if (($figure['kind'] ?? null) !== 'instrument') {
            return null;
        }
        $f = self::facts($figure);
        $u = self::UNITS[$figure['instrument']] ?? '';
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');

        return "A {$figure['instrument']} showing {$n($f['reading'])} {$u}; its scale division is {$n($f['division'])} {$u}.";
    }
}
