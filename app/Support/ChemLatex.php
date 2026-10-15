<?php

namespace App\Support;

/**
 * Chemistry formulas (mhchem's \ce{…}, as the web draws them with KaTeX)
 * turned into plain LaTeX any renderer draws the same way — the PDF and Word
 * formula images come from a service we cannot rely on to know \ce.
 *
 * Covered: coefficients ("2H2O"), elements upright with their subscripts,
 * parentheses ("Ca(OH)2"), charges ("Fe^3+", "SO4^2-", "Fe3+"), states
 * ("(aq)", "(g)"), hydrates (" * 5H2O", "·"), arrows (->, <-, <->, <=>) with
 * a condition over them ("->[t°]", "<=>[kat.]"), gas " ^" (↑) and a
 * precipitate " v" (↓). Anything else is written upright as it stands.
 */
final class ChemLatex
{
    /** Every \ce{…} in a LaTeX string replaced by its plain LaTeX. */
    public static function expand(string $latex): string
    {
        if (! str_contains($latex, '\\ce')) {
            return $latex;
        }
        $out = '';
        $len = strlen($latex);
        for ($i = 0; $i < $len; $i++) {
            if (! preg_match('/\G\\\\ce\s*\{/', $latex, $m, 0, $i)) {
                $out .= $latex[$i];

                continue;
            }
            $start = $i + strlen($m[0]);
            $depth = 1;
            for ($j = $start; $j < $len && $depth > 0; $j++) {
                $depth += $latex[$j] === '{' ? 1 : ($latex[$j] === '}' ? -1 : 0);
            }
            if ($depth > 0) {
                $out .= substr($latex, $i);
                break;
            }
            $out .= '{'.self::toLatex(substr($latex, $start, $j - 1 - $start)).'}';
            $i = $j - 1;
        }

        return $out;
    }

    /** One \ce body ("2H2 + O2 -> 2H2O") as plain LaTeX. */
    public static function toLatex(string $ce): string
    {
        $ce = ChemMath::tidy(trim(str_replace(['·', '→', '⇌', '↑', '↓'], [' * ', ' -> ', ' <=> ', ' ^', ' v'], $ce)));
        $parts = [];
        // Arrows (with a condition in [ ]) split the equation; the rest are terms joined by + or *.
        foreach (preg_split('/(\s*(?:<=>|<->|->|<-)(?:\[[^\]]*\])?\s*)/u', $ce, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $chunk) {
            if (preg_match('/^\s*(<=>|<->|->|<-)(?:\[([^\]]*)\])?\s*$/u', $chunk, $a)) {
                $arrow = ['->' => '\\rightarrow', '<-' => '\\leftarrow', '<->' => '\\leftrightarrow', '<=>' => '\\rightleftharpoons'][$a[1]];
                $over = isset($a[2]) && trim($a[2]) !== '' ? '\\text{'.self::text(trim($a[2])).'}' : null;
                $parts[] = $over === null ? $arrow : ($a[1] === '->' ? '\\xrightarrow{'.$over.'}' : '\\overset{'.$over.'}{'.$arrow.'}');

                continue;
            }
            $parts[] = self::side($chunk);
        }

        return implode('\\;', $parts);
    }

    /** One side of an equation: terms joined by " + " or a hydrate's " * ". */
    private static function side(string $s): string
    {
        $out = [];
        foreach (preg_split('/(\s+\+\s+|\s*\*\s*)/u', trim($s), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $t) {
            if (preg_match('/^\s*\+\s*$/', $t)) {
                $out[] = '+';
            } elseif (preg_match('/^\s*\*\s*$/', $t)) {
                $out[] = '\\cdot';
            } else {
                $out[] = self::term(trim($t));
            }
        }

        return implode('\\,', $out);
    }

    /** A term: an optional coefficient, a formula, a gas ↑ or precipitate ↓ mark. */
    private static function term(string $t): string
    {
        $mark = '';
        if (preg_match('/\s+\^$/', $t)) {
            [$t, $mark] = [rtrim(substr($t, 0, -1)), '\\uparrow'];
        } elseif (preg_match('/\s+v$/', $t)) {
            [$t, $mark] = [rtrim(substr($t, 0, -1)), '\\downarrow'];
        }
        $coef = '';
        if (preg_match('#^(\d+(?:/\d+)?)\s*(?=[A-Z(\[])#', $t, $c)) {
            $coef = $c[1].'\\,';
            $t = substr($t, strlen($c[0]));
        }

        return $coef.self::formula($t).$mark;
    }

    /** A formula: elements upright, numbers after them as subscripts, a charge as a superscript, states upright. */
    private static function formula(string $f): string
    {
        $out = '';
        $len = strlen($f);
        for ($i = 0; $i < $len;) {
            $rest = substr($f, $i);
            if (preg_match('/^\((aq|g|s|l|ж|г|тв|р-р)\)/u', $rest, $m)) {
                $out .= '\\mathrm{('.$m[1].')}';
                $i += strlen($m[0]);
            } elseif (preg_match('/^\^\{?([0-9]*[+-])\}?/', $rest, $m) || preg_match('/^([0-9]*[+-])$/', $rest, $m)) {
                // "Fe^3+", "SO4^{2-}", and a bare charge at the end ("Fe3+" reads as Fe³⁺ after the digits below).
                $out .= '^{'.$m[1].'}';
                $i += strlen($m[0]);
            } elseif (preg_match('/^[A-Z][a-z]?/', $rest, $m)) {
                $out .= '\\mathrm{'.$m[0].'}';
                $i += strlen($m[0]);
                // Digits right after an element (or a bracket) are its count; digits then a sign at the end are a charge.
                if (preg_match('/^([0-9]+)([+-])$/', substr($f, $i), $q)) {
                    $out .= '^{'.$q[1].$q[2].'}';
                    $i += strlen($q[0]);
                } elseif (preg_match('/^[0-9]+/', substr($f, $i), $d)) {
                    $out .= '_{'.$d[0].'}';
                    $i += strlen($d[0]);
                }
            } elseif ($f[$i] === ')' || $f[$i] === ']') {
                $out .= $f[$i];
                $i++;
                if (preg_match('/^[0-9]+/', substr($f, $i), $d)) {
                    $out .= '_{'.$d[0].'}';
                    $i += strlen($d[0]);
                }
            } elseif ($f[$i] === '(' || $f[$i] === '[') {
                $out .= $f[$i];
                $i++;
            } elseif (preg_match('/^[a-z]+/u', $rest, $m)) {
                $out .= '\\mathrm{'.$m[0].'}';
                $i += strlen($m[0]);
            } elseif ($f[$i] === ' ') {
                $out .= '\\ ';
                $i++;
            } else {
                $ch = mb_substr($rest, 0, 1);
                $out .= in_array($ch, ['{', '}', '\\', '$', '#', '%', '&', '_'], true) ? '' : $ch;
                $i += strlen($ch);
            }
        }

        return $out;
    }

    /** Text for \text{…}: braces and backslashes taken out, ° kept. */
    private static function text(string $s): string
    {
        return str_replace(['\\', '{', '}', '$'], '', $s);
    }
}
