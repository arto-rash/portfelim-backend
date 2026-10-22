<?php

namespace App\Support;

/**
 * Electric power, as the frontend draws it (lib/figures/power.ts): P = UI,
 * R = U/I, W = Pt; an energy meter's use (kW·h) and its cost.
 */
final class Power
{
    /** @return array{value: ?float, words: string, givens: list<float>} */
    public static function facts(array $f): array
    {
        [$u, $i, $t] = [(float) ($f['u'] ?? 220), (float) ($f['i'] ?? 0.5), (float) ($f['t'] ?? 3600)];
        [$b, $a, $p] = [(float) ($f['before'] ?? 1250.4), (float) ($f['after'] ?? 1310.9), (float) ($f['price'] ?? 0.08)];
        $used = max(0, $a - $b);
        $all = ['P' => $u * $i, 'I' => $i, 'U' => $u, 'R' => $u / $i, 'W' => $u * $i * $t, 'used' => $used, 'cost' => $used * $p];
        $meter = ($f['setup'] ?? 'lamp') === 'meter';
        $uk = (string) ($f['unknown'] ?? '');

        return [
            'value' => $all[$uk] ?? null,
            'words' => $meter ? "An energy meter: {$b} kW·h before, {$a} kW·h after: {$used} kW·h used, at {$p} AZN each: ".($used * $p).' AZN.' : "A lamp at U = {$u} V with I = {$i} A: P = ".($u * $i).' W, R = '.($u / $i).' Ω; in '.$t.' s it uses '.($u * $i * $t).' J.',
            'givens' => $meter ? [$b, $a] : array_values(array_diff_key(['U' => $u, 'I' => $i] + ($uk === 'W' ? ['t' => $t] : []), [$uk => 1])),
        ];
    }
}
