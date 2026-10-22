<?php

namespace App\Support;

/**
 * Sound, as the frontend draws it (lib/figures/sound.ts): an echo, the way
 * there and back, s = vt/2.
 */
final class Sound
{
    /** @return array{value: ?float, words: string, givens: list<float>} */
    public static function facts(array $f): array
    {
        $uk = (string) ($f['unknown'] ?? '');
        $v = (float) ($f['speed'] ?? 0) > 0 ? (float) $f['speed'] : 340.0;
        $t = $uk === 't' || (float) ($f['time'] ?? 0) <= 0 ? 2 * (float) ($f['distance'] ?? 170) / $v : (float) $f['time'];
        $s = $uk === 's' || (float) ($f['distance'] ?? 0) <= 0 ? $v * $t / 2 : (float) $f['distance'];
        $v = $uk === 'v' ? 2 * $s / $t : $v;
        if (($f['setup'] ?? 'echo') === 'compare') {
            return ['value' => null, 'words' => 'Sound waves compared (amplitude, frequency): '.json_encode($f['waves'] ?? []).'; a larger amplitude is louder, a higher frequency higher.', 'givens' => []];
        }

        return ['value' => ['s' => $s, 't' => $t, 'v' => $v][$uk] ?? null, 'words' => "An echo from a wall {$s} m away, heard after {$t} s, sound at {$v} m/s.", 'givens' => array_values(array_diff_key(['s' => $s, 't' => $t], [$uk => 1]))];
    }
}
