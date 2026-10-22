<?php

namespace App\Support;

/**
 * Heat transfer, as the frontend draws it (lib/figures/heat.ts): a
 * calorimeter's final temperature t = (c₁m₁t₁ + c₂m₂t₂)/(c₁m₁ + c₂m₂) and the
 * heat passed; conduction, convection and radiation are pictures.
 */
final class Heat
{
    /** @return array{value: ?float, words: string, givens: list<float>} */
    public static function facts(array $f): array
    {
        if (($f['setup'] ?? 'calorimeter') !== 'calorimeter') {
            return ['value' => null, 'words' => 'A picture of heat transfer by '.($f['setup'] ?? 'conduction').'.', 'givens' => []];
        }
        $bodies = array_values((array) ($f['bodies'] ?? [['m' => 0.2, 'c' => 4200, 't' => 80], ['m' => 0.3, 'c' => 4200, 't' => 20]]));
        [$a, $b] = [$bodies[0], $bodies[1] ?? ['m' => 0.3, 'c' => 4200, 't' => 20]];
        $t = ($a['c'] * $a['m'] * $a['t'] + $b['c'] * $b['m'] * $b['t']) / ($a['c'] * $a['m'] + $b['c'] * $b['m']);
        $q = abs($a['c'] * $a['m'] * ($a['t'] - $t));

        return ['value' => ['t' => $t, 'Q' => $q][$f['unknown'] ?? ''] ?? null,
            'words' => "A calorimeter: {$a['m']} kg (c = {$a['c']}) at {$a['t']} °C and {$b['m']} kg (c = {$b['c']}) at {$b['t']} °C come to {$t} °C; heat passed {$q} J.",
            'givens' => [(float) $a['m'], (float) $a['t'], (float) $b['m'], (float) $b['t']]];
    }
}
