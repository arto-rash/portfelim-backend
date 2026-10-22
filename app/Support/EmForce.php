<?php

namespace App\Support;

/**
 * Magnetic forces and induction, as the frontend draws them
 * (lib/figures/emforce.ts): F = BIL on a current, F = qvB on a charge (q in
 * μC), the force's direction by the left-hand rule, a coil's near pole by
 * Lenz's law, a transformer's U₂ = U₁·N₂/N₁.
 */
final class EmForce
{
    public const UNKNOWNS = ['F', 'B', 'I', 'L', 'v', 'q', 'U2', 'N2', 'dir'];

    private const VEC = ['right' => [1, 0], 'left' => [-1, 0], 'up' => [0, 1], 'down' => [0, -1]];

    /** @return array{value: ?float, force: string, near: string, words: string, givens: list<float>} */
    public static function facts(array $f): array
    {
        $setup = $f['setup'] ?? 'current';
        [$dx, $dy] = self::VEC[$f['dir'] ?? 'right'] ?? self::VEC['right'];
        $sign = (($f['field'] ?? 'out') !== 'in' ? 1 : -1) * ($setup === 'charge' && (float) ($f['q'] ?? 1) < 0 ? -1 : 1);
        [$fx, $fy] = [$dy * $sign, -$dx * $sign];
        $force = abs($fx) > abs($fy) ? ($fx > 0 ? 'right' : 'left') : ($fy > 0 ? 'up' : 'down');
        [$b, $i, $l, $q, $v] = [(float) ($f['b'] ?? 0.5), (float) ($f['i'] ?? 2), (float) ($f['l'] ?? 0.4), abs((float) ($f['q'] ?? 1)), (float) ($f['speed'] ?? 1e6)];
        $fv = $setup === 'charge' ? $q * 1e-6 * $v * $b : $b * $i * $l;
        [$n1, $n2, $u1] = [(float) ($f['n1'] ?? 100), (float) ($f['n2'] ?? 500), (float) ($f['u1'] ?? 220)];
        $u2 = $u1 * $n2 / $n1;
        $near = (($f['motion'] ?? 'in') !== 'out') === (($f['pole'] ?? 'N') !== 'S') ? 'N' : 'S';
        $all = $setup === 'transformer' ? ['U2' => $u2, 'N2' => $n2] : ($setup === 'charge' ? ['F' => $fv, 'B' => $b, 'v' => $v, 'q' => $q] : ['F' => $fv, 'B' => $b, 'I' => $i, 'L' => $l]);
        $u = (string) ($f['unknown'] ?? '');
        $givens = match ($setup) {
            'transformer' => array_values(array_diff_key(['N1' => $n1, 'U1' => $u1, 'N2' => $n2, 'U2' => $u2], [$u => 1])),
            'charge' => array_values(array_diff_key(['B' => $b, 'v' => $v, 'q' => $q], [$u => 1])),
            'current' => array_values(array_diff_key(['B' => $b, 'I' => $i, 'L' => $l], [$u => 1])),
            default => [],
        };
        $words = match ($setup) {
            'transformer' => "A transformer: N1 = {$n1} turns at U1 = {$u1} V, N2 = {$n2} turns: U2 = {$u2} V.",
            'induction' => 'A magnet\'s '.($f['pole'] ?? 'N').' pole '.(($f['motion'] ?? 'in') === 'out' ? 'pulled out of' : 'pushed into')." a coil: the coil's near end becomes {$near} (Lenz's law).",
            default => ($setup === 'charge' ? 'A charge of '.($f['q'] ?? 1)." μC moving {$f['dir']} at {$v} m/s" : "A current of {$i} A flowing ".($f['dir'] ?? 'right')." along {$l} m").' in a field of '.$b.' T '.(($f['field'] ?? 'out') === 'in' ? 'into' : 'out of')." the page: the force is {$fv} N, {$force}.",
        };

        return ['value' => $all[$u] ?? null, 'force' => $force, 'near' => $near, 'words' => $words, 'givens' => $givens];
    }
}
