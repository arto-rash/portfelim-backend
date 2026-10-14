<?php

namespace App\Support;

use App\Services\ExamRequestInterpreter;

/**
 * Matrices as a question writes them — LaTeX (pmatrix, bmatrix, vmatrix,
 * array) or brackets ([[1,2],[3,4]], "1 2; 3 4") — and the school
 * operations on them, computed exactly in fractions: determinant, sum,
 * difference, product, transpose, inverse, rank.
 *
 * A number is [numerator, denominator] in lowest terms, denominator > 0;
 * a matrix is a list of rows of numbers.
 */
class MatrixMath
{
    private const ENV = '/\\\\begin\{([pbvBV]?)matrix\}(.*?)\\\\end\{\1matrix\}|\\\\begin\{array\}\{[^{}]*\}(.*?)\\\\end\{array\}/s';

    // ---- numbers ------------------------------------------------------------

    /** @return array{0: int, 1: int} */
    public static function frac(int $n, int $d = 1): array
    {
        if ($d < 0) {
            [$n, $d] = [-$n, -$d];
        }
        $g = self::gcd(abs($n), $d) ?: 1;

        return [intdiv($n, $g), intdiv($d, $g)];
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }

    private static function add(array $a, array $b): array
    {
        return self::frac($a[0] * $b[1] + $b[0] * $a[1], $a[1] * $b[1]);
    }

    private static function mul(array $a, array $b): array
    {
        return self::frac($a[0] * $b[0], $a[1] * $b[1]);
    }

    private static function neg(array $a): array
    {
        return [-$a[0], $a[1]];
    }

    private static function div(array $a, array $b): ?array
    {
        return $b[0] === 0 ? null : self::frac($a[0] * $b[1], $a[1] * $b[0]);
    }

    /**
     * One number as written: 3, −2, 0,5, 1/2, \frac{1}{2}, -\dfrac{3}{4},
     * {-2}, $5$. Null for anything else (a letter, two numbers).
     *
     * @return array{0: int, 1: int}|null
     */
    public static function number(string $s): ?array
    {
        if (preg_match('/\d\s+[\d.,]|[\d.,]\s+\d/', strip_tags($s))) {
            return null;
        }
        $s = trim(str_replace(['$', '\\left', '\\right', '\\,', '\\!', '\\ ', ' ', "\u{2212}", "\u{2013}"], ['', '', '', '', '', '', '', '-', '-'], strip_tags($s)));
        $s = preg_replace('/\\\\[dt]frac/', '\\frac', $s) ?? $s;
        while (preg_match('/^\{(.*)\}$/', $s, $m) || preg_match('/^\((.*)\)$/', $s, $m)) {
            $s = $m[1];
        }
        $sign = 1;
        while (str_starts_with($s, '-') || str_starts_with($s, '+')) {
            $sign *= $s[0] === '-' ? -1 : 1;
            $s = substr($s, 1);
        }
        if (preg_match('/^\\\\frac\{(-?\d+)\}\{(-?\d+)\}$/', $s, $m) || preg_match('/^(\d+)\/(\d+)$/', $s, $m)) {
            return (int) $m[2] === 0 ? null : self::frac($sign * (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^(\d+)(?:[.,](\d{1,6}))?$/', $s, $m)) {
            $dec = $m[2] ?? '';
            $d = (int) (10 ** strlen($dec));

            return self::frac($sign * ((int) $m[1] * $d + (int) ($dec === '' ? 0 : $dec)), $d);
        }

        return null;
    }

    // ---- reading matrices ---------------------------------------------------

    /**
     * Every matrix written in the text, in order: its cells and whether it
     * stands for its determinant (| |). A matrix with a cell that is not a
     * number (x, a) is null in its place, so positions still line up.
     *
     * @return list<array{cells: list<list<array{0:int,1:int}>>|null, det: bool}>
     */
    public static function inText(string $text): array
    {
        preg_match_all(self::ENV, $text, $all, PREG_SET_ORDER);

        return array_map(fn ($m) => [
            'cells' => self::grid($m[2] !== '' || ($m[3] ?? '') === '' ? $m[2] : $m[3]),
            'det' => ($m[1] ?? '') === 'v',
        ], $all);
    }

    /** A LaTeX body (1&2\\3&4) as cells, or null. */
    private static function grid(string $body): ?array
    {
        $rows = array_values(array_filter(array_map('trim', preg_split('/\\\\\\\\(?:\[[^\]]*\])?/', $body) ?: []), fn ($r) => $r !== '' && $r !== '\\hline'));
        $out = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach (explode('&', $row) as $cell) {
                if (($n = self::number($cell)) === null) {
                    return null;
                }
                $cells[] = $n;
            }
            $out[] = $cells;
        }

        return self::rectangular($out) ? $out : null;
    }

    /**
     * An answer as a matrix: LaTeX, [[1,2],[3,4]], (1,2),(3,4), or rows
     * split by ";" or new lines with cells split by spaces or commas.
     */
    public static function parse(string $s): ?array
    {
        $s = trim(str_replace('$', '', strip_tags($s)));
        if ($s === '') {
            return null;
        }
        if (count($found = self::inText($s)) === 1) {
            return $found[0]['cells'];
        }
        if (preg_match_all('/[\[(]([^\[\]()]*)[\])]/', $s, $m) && count($m[1]) >= 1 && preg_match('/^[\[(]?\s*[\[(]/', $s)) {
            $rows = array_map(fn ($r) => preg_split('/\s*[,;]\s*|\s+/', trim($r)) ?: [], $m[1]);
        } elseif (preg_match('/[;\n]/', $s)) {
            // Cells apart by spaces ("1,5 -0,5": decimal commas) or, with no spaces, by commas.
            $rows = array_map(fn ($r) => preg_split(preg_match('/\s/', trim($r)) ? '/\s*,\s+|\s+/' : '/,/', trim($r)) ?: [], preg_split('/\s*[;\n]\s*/', trim($s, " ;\n")) ?: []);
        } else {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $cell) {
                if ($cell === '') {
                    continue;
                }
                if (($n = self::number($cell)) === null) {
                    return null;
                }
                $cells[] = $n;
            }
            $out[] = $cells;
        }

        return self::rectangular($out) && (count($out) > 1 || count($out[0]) > 1) ? $out : null;
    }

    private static function rectangular(array $m): bool
    {
        return $m !== [] && $m[0] !== [] && count(array_unique(array_map('count', $m))) === 1;
    }

    // ---- operations ---------------------------------------------------------

    public static function det(array $m): ?array
    {
        $n = count($m);
        if ($n !== count($m[0])) {
            return null;
        }
        $det = [1, 1];
        for ($c = 0; $c < $n; $c++) {
            $p = null;
            for ($r = $c; $r < $n; $r++) {
                if ($m[$r][$c][0] !== 0) {
                    $p = $r;
                    break;
                }
            }
            if ($p === null) {
                return [0, 1];
            }
            if ($p !== $c) {
                [$m[$p], $m[$c]] = [$m[$c], $m[$p]];
                $det = self::neg($det);
            }
            $det = self::mul($det, $m[$c][$c]);
            for ($r = $c + 1; $r < $n; $r++) {
                $f = self::div($m[$r][$c], $m[$c][$c]);
                for ($k = $c; $k < $n; $k++) {
                    $m[$r][$k] = self::add($m[$r][$k], self::neg(self::mul($f, $m[$c][$k])));
                }
            }
        }

        return $det;
    }

    public static function sum(array $a, array $b, int $sign = 1): ?array
    {
        if (count($a) !== count($b) || count($a[0]) !== count($b[0])) {
            return null;
        }
        foreach ($a as $r => $row) {
            foreach ($row as $c => $v) {
                $a[$r][$c] = self::add($v, $sign > 0 ? $b[$r][$c] : self::neg($b[$r][$c]));
            }
        }

        return $a;
    }

    public static function product(array $a, array $b): ?array
    {
        if (count($a[0]) !== count($b)) {
            return null;
        }
        $out = [];
        foreach ($a as $r => $row) {
            foreach (array_keys($b[0]) as $c) {
                $s = [0, 1];
                foreach ($row as $k => $v) {
                    $s = self::add($s, self::mul($v, $b[$k][$c]));
                }
                $out[$r][$c] = $s;
            }
        }

        return $out;
    }

    public static function transpose(array $m): array
    {
        $out = [];
        foreach ($m as $r => $row) {
            foreach ($row as $c => $v) {
                $out[$c][$r] = $v;
            }
        }

        return $out;
    }

    /** Gauss–Jordan; null when the matrix is not square or has no inverse. */
    public static function inverse(array $m): ?array
    {
        $n = count($m);
        if ($n !== count($m[0])) {
            return null;
        }
        foreach ($m as $r => $row) {
            foreach (range(0, $n - 1) as $c) {
                $m[$r][] = $r === $c ? [1, 1] : [0, 1];
            }
        }
        $m = self::reduced($m, $n);
        if ($m === null) {
            return null;
        }

        return array_map(fn ($row) => array_slice($row, $n), $m);
    }

    public static function rank(array $m): int
    {
        $rows = count($m);
        $cols = count($m[0]);
        $rank = 0;
        for ($c = 0; $c < $cols && $rank < $rows; $c++) {
            $p = null;
            for ($r = $rank; $r < $rows; $r++) {
                if ($m[$r][$c][0] !== 0) {
                    $p = $r;
                    break;
                }
            }
            if ($p === null) {
                continue;
            }
            [$m[$p], $m[$rank]] = [$m[$rank], $m[$p]];
            for ($r = $rank + 1; $r < $rows; $r++) {
                $f = self::div($m[$r][$c], $m[$rank][$c]);
                foreach (array_keys($m[$r]) as $k) {
                    $m[$r][$k] = self::add($m[$r][$k], self::neg(self::mul($f, $m[$rank][$k])));
                }
            }
            $rank++;
        }

        return $rank;
    }

    /** The left n columns brought to the identity, or null when singular. */
    private static function reduced(array $m, int $n): ?array
    {
        for ($c = 0; $c < $n; $c++) {
            $p = null;
            for ($r = $c; $r < $n; $r++) {
                if ($m[$r][$c][0] !== 0) {
                    $p = $r;
                    break;
                }
            }
            if ($p === null) {
                return null;
            }
            [$m[$p], $m[$c]] = [$m[$c], $m[$p]];
            $pivot = $m[$c][$c];
            $m[$c] = array_map(fn ($v) => self::div($v, $pivot), $m[$c]);
            for ($r = 0; $r < $n; $r++) {
                if ($r === $c || $m[$r][$c][0] === 0) {
                    continue;
                }
                $f = $m[$r][$c];
                foreach (array_keys($m[$r]) as $k) {
                    $m[$r][$k] = self::add($m[$r][$k], self::neg(self::mul($f, $m[$c][$k])));
                }
            }
        }

        return $m;
    }

    // ---- what a question asks -----------------------------------------------

    /**
     * The value a question asks for, computed from the matrices it writes:
     * a number (determinant, rank) or a matrix. Null when it asks anything
     * else, more than one thing, or with letters or powers we don't compute
     * (2A + B, A², a cell x) — then nothing is checked.
     *
     * @return array{kind: 'number', value: array{0:int,1:int}}|array{kind: 'matrix', value: list<list<array{0:int,1:int}>>}|null
     */
    public static function asked(string $prompt): ?array
    {
        $found = self::inText($prompt);
        if ($found === [] || in_array(null, array_column($found, 'cells'), true)) {
            return null;
        }
        // The words around the matrices: what is asked.
        $words = preg_replace(self::ENV, ' M ', $prompt) ?? $prompt;
        $plain = strip_tags($words);
        // A scalar times a matrix, or a power: not computed here.
        if (preg_match('/(?<![\w.,])\d+\s*(?:\\\\cdot\s*)?[A-Z](?![a-z])|[A-Z]\s*\^\s*\{?\s*[2-9]/', $plain)) {
            return null;
        }
        $t = ExamRequestInterpreter::fold($plain);
        $ops = array_keys(array_filter([
            'inverse' => preg_match('/\^\s*\{\s*-\s*1\s*\}|\^\s*-\s*1/', $plain) || preg_match('/\bters\b|обратн|inverse/u', $t),
            'transpose' => preg_match('/\^\s*\{?\s*(?:T|\\\\top)\b/', $plain) || preg_match('/transpon|transpos|транспон/u', $t),
            'rank' => preg_match('/\brank|\branq|ранг/u', $t),
            'product' => preg_match('/\bA\s*(?:\\\\cdot|\\\\times|·)?\s*B\b|\bB\s*(?:\\\\cdot|\\\\times|·)?\s*A\b/', $plain) || preg_match('/hasil|произведен|product|multipl/u', $t),
            'sum' => preg_match('/\bA\s*\+\s*B\b/', $plain) || preg_match('/\bcem(in|i|ini)?\b|сумм|\bsum\b/u', $t),
            'difference' => preg_match('/\b[AB]\s*[-−]\s*[AB]\b/u', $plain) || preg_match('/\bferq|разност|difference/u', $t),
        ]));
        $det = preg_match('/determinant|определител|\bdet\b/u', $t) || (count($found) === 1 && $found[0]['det']);
        $cells = array_column($found, 'cells');

        // A + Aᵀ, A·B⁻¹, 3 terms…: an expression of matrices joined by signs is
        // computed only when it is exactly the one sum, difference or product.
        $joined = preg_match_all('/[A-Z]\s*(?:\^\s*(?:\{[^{}]*\}|\S))?\s*(?:[+\-−]|\\\\cdot|\\\\times|·)\s*(?=[A-Z])/u', $plain);
        $marked = preg_match('/\^\s*(?:\{\s*(?:-\s*1|T|\\\\top)\s*\}|-\s*1|T\b|\\\\top)/u', $plain) === 1;
        if (count($ops) > 1 || $joined > 1 || ($joined === 1 && ($marked || ! in_array($ops[0] ?? null, ['sum', 'difference', 'product'], true)))) {
            return null;
        }
        $op = $ops[0] ?? null;
        $result = match ($op) {
            null => count($cells) === 1 ? $cells[0] : null,
            'inverse' => count($cells) === 1 ? self::inverse($cells[0]) : null,
            'transpose' => count($cells) === 1 ? self::transpose($cells[0]) : null,
            'rank' => count($cells) === 1 && ! $det ? $cells[0] : null,
            'product' => count($cells) === 2 ? self::ordered($plain, $cells, fn ($a, $b) => self::product($a, $b)) : null,
            'sum' => count($cells) === 2 ? self::sum($cells[0], $cells[1]) : null,
            'difference' => count($cells) === 2 ? self::ordered($plain, $cells, fn ($a, $b) => self::sum($a, $b, -1)) : null,
        };
        if ($result === null) {
            return null;
        }
        if ($op === 'rank') {
            return ['kind' => 'number', 'value' => [self::rank($result), 1]];
        }
        if ($det) {
            return ($d = self::det($result)) === null ? null : ['kind' => 'number', 'value' => $d];
        }

        // A bare matrix with nothing asked of it is not a question we check.
        return $op === null ? null : ['kind' => 'matrix', 'value' => $result];
    }

    /** A·B or B·A, A − B or B − A, as the question writes it (A first by default). */
    private static function ordered(string $plain, array $cells, callable $op): ?array
    {
        $ba = preg_match('/\bB\s*(?:\\\\cdot|\\\\times|·|-|−)?\s*A\b/u', $plain) === 1;
        $ab = preg_match('/\bA\s*(?:\\\\cdot|\\\\times|·|-|−)?\s*B\b/u', $plain) === 1;
        if ($ab && $ba) {
            return null;
        }

        return $ba ? $op($cells[1], $cells[0]) : $op($cells[0], $cells[1]);
    }

    // ---- comparing and writing ----------------------------------------------

    /**
     * Whether a written answer (an option, a key, a student's answer) is the
     * value: a number for a number, a matrix of equal cells for a matrix.
     * Null when the text is neither, so it cannot be judged.
     */
    public static function equals(string $written, array $asked): ?bool
    {
        if ($asked['kind'] === 'number') {
            $n = self::number($written);

            return $n === null ? null : $n === $asked['value'];
        }
        $m = self::parse($written);

        return $m === null ? null : $m === $asked['value'];
    }

    /** -2, 1/2 */
    public static function format(array $n): string
    {
        return $n[1] === 1 ? (string) $n[0] : $n[0].'/'.$n[1];
    }

    /** \begin{pmatrix}1&\frac{1}{2}\\0&1\end{pmatrix} */
    public static function latex(array $m): string
    {
        $cell = fn ($n) => $n[1] === 1 ? (string) $n[0] : ($n[0] < 0 ? '-' : '').'\\frac{'.abs($n[0]).'}{'.$n[1].'}';

        return '\\begin{pmatrix}'.implode('\\\\', array_map(fn ($row) => implode('&', array_map($cell, $row)), $m)).'\\end{pmatrix}';
    }

    /** [[1,1/2],[0,1]] — what a student types. */
    public static function brackets(array $m): string
    {
        return '['.implode(',', array_map(fn ($row) => '['.implode(',', array_map(self::format(...), $row)).']', $m)).']';
    }
}
