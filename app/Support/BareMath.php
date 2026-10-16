<?php

namespace App\Support;

/**
 * Maths the model wrote without its $…$ — "Hesablayın: 15 \times 6 - 80 \div 4
 * = \text{____}", an answer "\frac{6}{9}" — shows its LaTeX source in the
 * editor, the quiz and the exports. Each run of maths is put in $…$; prose,
 * maths already marked, code and blanks are left as they are.
 *
 * Only known maths commands count (\times, \frac, \sqrt…): a "\n" in a
 * program's string or a snake_case name is not maths.
 */
class BareMath
{
    private const COMMANDS = 'times|div|cdot|pm|mp|frac|dfrac|tfrac|sqrt|leq|geq|neq|le|ge|ne|approx|equiv|infty|pi|alpha|beta|gamma|delta|Delta|theta|lambda|mu|sigma|omega|Omega|varphi|phi|sin|cos|tan|cot|log|ln|lg|circ|angle|triangle|perp|parallel|degree|text|mathrm|left|right|sum|prod|int|lim|overline|vec|cup|cap|in|notin|subset|cdots|ldots|dots|to|rightarrow|Rightarrow|ce';

    public static function wrap(string $text): string
    {
        if ($text === '' || str_contains($text, '`') || str_contains($text, '<')) {
            return $text;
        }
        // A blank inside a formula ("$x = \text{____}$"): KaTeX cannot draw underscores there, so the
        // formula closes before the blank and opens again after it — a plain blank, the way the quiz finds it.
        $text = (string) preg_replace_callback('/\$([^$]+)\$/', function (array $m) {
            $parts = preg_split('/\s*(?:\\\\(?:text|underline|mathrm)\{\s*_{2,}\s*\}|_{3,})\s*/', $m[1]);
            if (count($parts) < 2) {
                return $m[0];
            }

            return implode(' ____ ', array_map(fn ($p) => trim($p) === '' ? '' : '$'.trim($p).'$', $parts));
        }, $text);
        $text = trim((string) preg_replace('/ {2,}/', ' ', $text));
        if (! preg_match('/\\\\(?:'.self::COMMANDS.')(?![a-zA-Z])/', $text)) {
            return $text;
        }
        // Outside formulas too: a plain blank.
        $text = (string) preg_replace('/\\\\(?:text|underline)\{\s*(_{2,})\s*\}/', '$1', $text);

        // Outside what is already in $…$ / $$…$$ only.
        $parts = preg_split('/(\$\$.+?\$\$|\$[^$]+\$)/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue;
            }
            $parts[$i] = self::wrapRuns($part);
        }

        return implode('', $parts);
    }

    private static function wrapRuns(string $text): string
    {
        $group = '\{(?:[^{}]|\{(?:[^{}]|\{[^{}]*\})*\})*\}';
        $token = '\\\\[a-zA-Z]+(?:'.$group.')*|'.$group.'|\d+(?:[.,]\d+)?|(?<![\p{L}\d])\p{L}{1,2}(?![\p{L}\d])|(?<!_)_(?!_)|[+\-=*\/^()\[\]|<>!%]|[ \t]+';

        return (string) preg_replace_callback('/(?:'.$token.')+/u', function (array $m) {
            $run = $m[0];
            if (! preg_match('/\\\\(?:'.self::COMMANDS.')(?![a-zA-Z])/', $run)) {
                return $run;
            }
            preg_match('/^(\s*)(.*?)(\s*)$/s', $run, $p);

            return $p[1].'$'.$p[2].'$'.$p[3];
        }, $text);
    }

    /**
     * A fraction answer and what else is the same number: "6/9" or
     * "\frac{6}{9}" → ["2/3"]; "8/4" → ["2"]. Nothing for one already in
     * lowest terms or anything that is not a plain fraction.
     *
     * @return list<string>
     */
    public static function equivalentFractions(string $answer): array
    {
        $f = self::fraction($answer);
        if ($f === null) {
            return [];
        }
        [$n, $d] = $f;
        $g = self::gcd(abs($n), abs($d));
        if ($g <= 1) {
            return [];
        }
        [$n, $d] = [intdiv($n, $g), intdiv($d, $g)];

        return $d === 1 ? [(string) $n] : ["{$n}/{$d}"];
    }

    /** "6/9", "$\frac{6}{9}$", "\dfrac{-6}{9}" → [6, 9]; anything else null. */
    public static function fraction(string $text): ?array
    {
        $t = trim(str_replace(['$', ' '], '', $text));
        if (preg_match('/^(-?\d+)\/(\d+)$/', $t, $m) || preg_match('/^(-?)\\\\[dt]?frac\{(-?\d+)\}\{(\d+)\}$/', $t, $m2)) {
            if (isset($m2)) {
                $n = (int) $m2[2] * ($m2[1] === '-' ? -1 : 1);
                $d = (int) $m2[3];
            } else {
                [$n, $d] = [(int) $m[1], (int) $m[2]];
            }

            return $d === 0 ? null : [$n, $d];
        }

        return null;
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }
}
