<?php

namespace App\Support;

/**
 * Vectors, as the frontend draws them (lib/figures/vectors.ts): the
 * resultant of two (its size and angle from the x axis), or one's x and y
 * components.
 */
final class Vectors
{
    /** @return array{value: ?float, words: string, givens: list<float>} */
    public static function facts(array $f): array
    {
        $vs = array_slice((array) ($f['vectors'] ?? []), 0, ($f['setup'] ?? 'add') === 'components' ? 1 : 2);
        [$x, $y] = [0.0, 0.0];
        foreach ($vs as $v) {
            $x += (float) $v['size'] * cos(deg2rad((float) ($v['angle'] ?? 0)));
            $y += (float) $v['size'] * sin(deg2rad((float) ($v['angle'] ?? 0)));
        }
        $size = hypot($x, $y);
        $angle = rad2deg(atan2($y, $x));

        return ['value' => ['R' => $size, 'angle' => $angle, 'x' => $x, 'y' => $y][$f['unknown'] ?? ''] ?? null,
            'words' => 'Vectors '.implode(', ', array_map(fn ($v) => $v['size'].' at '.($v['angle'] ?? 0).'°', $vs)).": resultant {$size} at {$angle}°, components x = {$x}, y = {$y}.",
            'givens' => array_map(fn ($v) => (float) $v['size'], $vs)];
    }
}
