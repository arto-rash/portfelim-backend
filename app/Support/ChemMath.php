<?php

namespace App\Support;

/**
 * Chemistry worked out by code: a formula's atoms ("Ca(OH)2", "CuSO4·5H2O",
 * charges), and whether an equation balances (atoms and charge alike on both
 * sides). Calculations from element data come with the periodic table.
 */
final class ChemMath
{
    /**
     * The atoms of one formula and its charge: "Ca(OH)2" → [Ca 1, O 2, H 2], 0;
     * "SO4^2-" → [S 1, O 4], −2. Null when it does not read as a formula.
     *
     * @return array{atoms: array<string, int>, charge: int}|null
     */
    public static function atoms(string $formula): ?array
    {
        $f = trim($formula);
        $f = preg_replace('/\((aq|g|s|l)\)$/', '', $f) ?? $f;
        $charge = 0;
        // A charge at the end: "^2-", "^+", "3+" right after a closing letter or bracket ("Fe3+").
        if (preg_match('/\^?\{?(\d*)([+-])\}?$/', $f, $m) && strlen($m[0]) < strlen($f)) {
            $charge = ($m[2] === '+' ? 1 : -1) * ($m[1] === '' ? 1 : (int) $m[1]);
            $f = substr($f, 0, -strlen($m[0]));
        }
        $total = [];
        // A hydrate: parts joined by · or *, each with its own count in front.
        foreach (preg_split('/\s*[·*.]\s*/u', $f) as $part) {
            if (! preg_match('/^(\d*)(.+)$/', $part, $p)) {
                return null;
            }
            $times = $p[1] === '' ? 1 : (int) $p[1];
            $counts = self::group($p[2]);
            if ($counts === null) {
                return null;
            }
            foreach ($counts as $el => $n) {
                $total[$el] = ($total[$el] ?? 0) + $n * $times;
            }
        }

        return $total === [] ? null : ['atoms' => $total, 'charge' => $charge];
    }

    /** @return array<string, int>|null the atoms of a formula without a coefficient, brackets nested */
    private static function group(string $s): ?array
    {
        $stack = [[]];
        $len = strlen($s);
        for ($i = 0; $i < $len;) {
            $c = $s[$i];
            if ($c === '(' || $c === '[') {
                $stack[] = [];
                $i++;
            } elseif ($c === ')' || $c === ']') {
                if (count($stack) < 2) {
                    return null;
                }
                $i++;
                preg_match('/^\d*/', substr($s, $i), $d);
                $n = $d[0] === '' ? 1 : (int) $d[0];
                $i += strlen($d[0]);
                $inner = array_pop($stack);
                foreach ($inner as $el => $k) {
                    $stack[count($stack) - 1][$el] = ($stack[count($stack) - 1][$el] ?? 0) + $k * $n;
                }
            } elseif (preg_match('/^([A-Z][a-z]?)(\d*)/', substr($s, $i), $m)) {
                $stack[count($stack) - 1][$m[1]] = ($stack[count($stack) - 1][$m[1]] ?? 0) + ($m[2] === '' ? 1 : (int) $m[2]);
                $i += strlen($m[0]);
            } else {
                return null;
            }
        }

        return count($stack) === 1 ? $stack[0] : null;
    }

    /**
     * Whether an equation ("2H2 + O2 -> 2H2O", "\ce{…}", ⇌) balances: the same
     * atoms and the same charge on both sides. Null when it does not read.
     */
    /**
     * A plus typed without spaces between two formulas ("2H2+O2") is "plus",
     * not a charge (frontend lib/katex.ts tidyChem); "Fe3+", "H+ + OH-" stay.
     */
    public static function tidy(string $ce): string
    {
        return preg_replace('/(?<=[A-Za-z0-9)\]])\+(?=\d*[A-Z(\[])/', ' + ', $ce) ?? $ce;
    }

    public static function balanced(string $equation): ?bool
    {
        $e = self::tidy(preg_replace('/\\\\ce\s*\{([\s\S]*)\}/u', '$1', trim(str_replace('$', '', $equation))) ?? $equation);
        $e = str_replace(['→', '⇌', '<=>', '<->', '='], ['->', '->', '->', '->', '->'], $e);
        $e = preg_replace('/->\[[^\]]*\]/u', '->', $e) ?? $e;
        $sides = explode('->', $e);
        if (count($sides) !== 2) {
            return null;
        }
        $sum = [];
        foreach ($sides as $k => $side) {
            $sum[$k] = ['atoms' => [], 'charge' => 0];
            foreach (preg_split('/\s+\+\s+/', trim($side)) as $term) {
                // A gas ↑ or precipitate ↓ mark, a coefficient in front.
                $term = preg_replace('/\s+[\^v]$/', '', trim($term)) ?? $term;
                if (! preg_match('/^(\d*)\s*(.+)$/', $term, $m)) {
                    return null;
                }
                $a = self::atoms($m[2]);
                if ($a === null) {
                    return null;
                }
                $n = $m[1] === '' ? 1 : (int) $m[1];
                foreach ($a['atoms'] as $el => $c) {
                    $sum[$k]['atoms'][$el] = ($sum[$k]['atoms'][$el] ?? 0) + $c * $n;
                }
                $sum[$k]['charge'] += $a['charge'] * $n;
            }
            ksort($sum[$k]['atoms']);
        }

        return $sum[0] === $sum[1];
    }

    /** @return list<string> every equation (\ce{… -> …}) written in a text */
    public static function equationsIn(string $text): array
    {
        preg_match_all('/\\\\ce\s*\{([^{}]*(?:->|<=>)[^{}]*)\}/u', $text, $m);

        return $m[1];
    }
}
