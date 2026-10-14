<?php

namespace App\Support;

/**
 * The distributions a statistics figure can draw besides the normal curve and
 * the skew shape: probabilities, cumulative probabilities, means, variances
 * and critical values, to the four digits the tables print. Mirrors the
 * frontend's lib/figures/distMath.ts, which draws them with the same numbers.
 */
class DistMath
{
    public const DISCRETE = ['binomial', 'poisson', 'geometric', 'hypergeometric', 'negbinomial', 'duniform', 'bernoulli'];

    public const CONTINUOUS = ['t', 'chi2', 'f', 'uniform', 'exponential', 'gamma', 'beta', 'lognormal'];

    private const LANCZOS = [
        0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059,
        12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7,
    ];

    public static function isDiscrete(?string $dist): bool
    {
        return in_array($dist, self::DISCRETE, true);
    }

    public static function isContinuous(?string $dist): bool
    {
        return in_array($dist, self::CONTINUOUS, true) || $dist === 'normal';
    }

    // ---- special functions --------------------------------------------------

    public static function lnGamma(float $x): float
    {
        if ($x < 0.5) {
            return log(M_PI / sin(M_PI * $x)) - self::lnGamma(1 - $x);
        }
        $x -= 1;
        $a = self::LANCZOS[0];
        $t = $x + 7.5;
        for ($i = 1; $i < 9; $i++) {
            $a += self::LANCZOS[$i] / ($x + $i);
        }

        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($a);
    }

    private static function lnChoose(float $n, float $k): float
    {
        return self::lnGamma($n + 1) - self::lnGamma($k + 1) - self::lnGamma($n - $k + 1);
    }

    /** The regularised lower incomplete gamma P(a, x). */
    public static function gammaP(float $a, float $x): float
    {
        if ($x <= 0) {
            return 0.0;
        }
        if ($x < $a + 1) {
            $sum = $term = 1 / $a;
            for ($n = 1; $n < 500; $n++) {
                $term *= $x / ($a + $n);
                $sum += $term;
                if (abs($term) < abs($sum) * 1e-15) {
                    break;
                }
            }

            return min(1.0, $sum * exp(-$x + $a * log($x) - self::lnGamma($a)));
        }
        $b = $x + 1 - $a;
        $c = 1e300;
        $d = 1 / $b;
        $h = $d;
        for ($i = 1; $i < 500; $i++) {
            $an = -$i * ($i - $a);
            $b += 2;
            $d = $an * $d + $b;
            if (abs($d) < 1e-300) {
                $d = 1e-300;
            }
            $c = $b + $an / $c;
            if (abs($c) < 1e-300) {
                $c = 1e-300;
            }
            $d = 1 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1) < 1e-15) {
                break;
            }
        }

        return max(0.0, 1 - exp(-$x + $a * log($x) - self::lnGamma($a)) * $h);
    }

    private static function betaCf(float $x, float $a, float $b): float
    {
        $qab = $a + $b;
        $qap = $a + 1;
        $qam = $a - 1;
        $c = 1.0;
        $d = 1 - $qab * $x / $qap;
        if (abs($d) < 1e-300) {
            $d = 1e-300;
        }
        $d = 1 / $d;
        $h = $d;
        for ($m = 1; $m < 500; $m++) {
            $m2 = 2 * $m;
            $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
            $d = 1 + $aa * $d;
            $d = abs($d) < 1e-300 ? 1e-300 : $d;
            $c = 1 + $aa / $c;
            $c = abs($c) < 1e-300 ? 1e-300 : $c;
            $d = 1 / $d;
            $h *= $d * $c;
            $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
            $d = 1 + $aa * $d;
            $d = abs($d) < 1e-300 ? 1e-300 : $d;
            $c = 1 + $aa / $c;
            $c = abs($c) < 1e-300 ? 1e-300 : $c;
            $d = 1 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1) < 1e-15) {
                break;
            }
        }

        return $h;
    }

    /** The regularised incomplete beta I_x(a, b). */
    public static function betaI(float $x, float $a, float $b): float
    {
        if ($x <= 0) {
            return 0.0;
        }
        if ($x >= 1) {
            return 1.0;
        }
        $front = exp(self::lnGamma($a + $b) - self::lnGamma($a) - self::lnGamma($b) + $a * log($x) + $b * log(1 - $x));

        return $x < ($a + 1) / ($a + $b + 2) ? $front * self::betaCf($x, $a, $b) / $a : 1 - $front * self::betaCf(1 - $x, $b, $a) / $b;
    }

    // ---- parameters -----------------------------------------------------------

    /**
     * Each distribution's parameters with the book's defaults, kept in range
     * (the same defaults and limits as the drawing).
     *
     * @param  array<string, mixed>  $p
     * @return array<string, float|int>
     */
    public static function params(string $dist, array $p = []): array
    {
        $num = fn ($v, $d) => is_numeric($v) ? (float) $v : (float) $d;
        $int = fn ($v, $d, $lo, $hi) => (int) min($hi, max($lo, round($num($v, $d))));
        $prob = fn ($v, $d) => min(0.999, max(0.001, $num($v, $d)));
        $pos = fn ($v, $d) => $num($v, $d) > 0 ? $num($v, $d) : (float) $d;
        $N = $int($p['N'] ?? null, 20, 2, 500);
        $K = $int($p['K'] ?? null, 7, 1, $N);
        $du = $dist === 'duniform';
        $a = $du ? round($num($p['a'] ?? null, 1)) : $num($p['a'] ?? null, 0);
        $b = $du ? max($a + 1, round($num($p['b'] ?? null, 6))) : max($a + 1e-6, $num($p['b'] ?? null, $a + 1));

        return [
            'n' => $int($p['n'] ?? null, $dist === 'hypergeometric' ? 5 : 10, 1, $dist === 'hypergeometric' ? $N : 200),
            'p' => $prob($p['p'] ?? null, $dist === 'geometric' ? 0.3 : 0.5),
            'lambda' => $pos($p['lambda'] ?? null, $dist === 'exponential' ? 1 : 3),
            'df' => $int($p['df'] ?? null, in_array($dist, ['chi2', 'f'], true) ? 5 : 10, 1, 1000),
            'df2' => $int($p['df2'] ?? null, 10, 1, 1000),
            'a' => $a,
            'b' => $b,
            'N' => $N,
            'K' => $K,
            'r' => $int($p['r'] ?? null, 3, 1, 100),
            'alpha' => $pos($p['alpha'] ?? null, 2),
            'beta' => $pos($p['beta'] ?? null, $dist === 'beta' ? 5 : 2),
            'mu' => $num($p['mu'] ?? null, 0),
            'sigma' => $pos($p['sigma'] ?? null, 1),
        ];
    }

    // ---- discrete ---------------------------------------------------------------

    /** @return array{0: int, 1: float|int} [first, last]; last may be INF */
    public static function support(string $dist, array $params = []): array
    {
        $q = self::params($dist, $params);

        return match ($dist) {
            'binomial' => [0, $q['n']],
            'poisson' => [0, INF],
            'geometric' => [1, INF],
            'hypergeometric' => [max(0, $q['n'] - ($q['N'] - $q['K'])), min($q['n'], $q['K'])],
            'negbinomial' => [$q['r'], INF],
            'duniform' => [(int) $q['a'], (int) $q['b']],
            'bernoulli' => [0, 1],
        };
    }

    public static function pmf(string $dist, array $params, int $k): float
    {
        $q = self::params($dist, $params);
        [$lo, $hi] = self::support($dist, $params);
        if ($k < $lo || $k > $hi) {
            return 0.0;
        }

        return match ($dist) {
            'binomial' => exp(self::lnChoose($q['n'], $k) + $k * log($q['p']) + ($q['n'] - $k) * log(1 - $q['p'])),
            'poisson' => exp($k * log($q['lambda']) - $q['lambda'] - self::lnGamma($k + 1)),
            'geometric' => (1 - $q['p']) ** ($k - 1) * $q['p'],
            'hypergeometric' => exp(self::lnChoose($q['K'], $k) + self::lnChoose($q['N'] - $q['K'], $q['n'] - $k) - self::lnChoose($q['N'], $q['n'])),
            'negbinomial' => exp(self::lnChoose($k - 1, $q['r'] - 1) + $q['r'] * log($q['p']) + ($k - $q['r']) * log(1 - $q['p'])),
            'duniform' => 1 / ($q['b'] - $q['a'] + 1),
            'bernoulli' => $k === 1 ? $q['p'] : 1 - $q['p'],
        };
    }

    // ---- continuous -------------------------------------------------------------

    /** P(X ≤ x) for any of them (a discrete one sums its probabilities). */
    public static function cdf(string $dist, array $params, float $x): float
    {
        if (self::isDiscrete($dist)) {
            [$lo, $hi] = self::support($dist, $params);
            $top = min(floor($x), $hi);
            if ($top < $lo) {
                return 0.0;
            }
            if ($top >= $hi) {
                return 1.0;
            }
            $s = 0.0;
            for ($k = $lo; $k <= $top; $k++) {
                $s += self::pmf($dist, $params, (int) $k);
            }

            return min(1.0, $s);
        }
        $q = self::params($dist, $params);

        return match ($dist) {
            'normal' => StatsMath::normalCdf($x, $q['mu'], $q['sigma']),
            't' => (function () use ($q, $x) {
                $v = $q['df'];
                $tail = 0.5 * self::betaI($v / ($v + $x * $x), $v / 2, 0.5);

                return $x >= 0 ? 1 - $tail : $tail;
            })(),
            'chi2' => self::gammaP($q['df'] / 2, max(0, $x) / 2),
            'f' => $x <= 0 ? 0.0 : self::betaI($q['df'] * $x / ($q['df'] * $x + $q['df2']), $q['df'] / 2, $q['df2'] / 2),
            'uniform' => min(1.0, max(0.0, ($x - $q['a']) / ($q['b'] - $q['a']))),
            'exponential' => $x <= 0 ? 0.0 : 1 - exp(-$q['lambda'] * $x),
            'gamma' => self::gammaP($q['alpha'], max(0, $x) / $q['beta']),
            'beta' => self::betaI($x, $q['alpha'], $q['beta']),
            'lognormal' => $x <= 0 ? 0.0 : StatsMath::normalCdf(log($x), $q['mu'], $q['sigma']),
            default => NAN,
        };
    }

    /** The smallest x with P(X ≤ x) ≥ $prob. */
    public static function quantile(string $dist, array $params, float $prob): float
    {
        if (self::isDiscrete($dist)) {
            [$lo, $hi] = self::support($dist, $params);
            $s = 0.0;
            for ($k = $lo; $k <= min($hi, $lo + 10000); $k++) {
                $s += self::pmf($dist, $params, (int) $k);
                if ($s >= $prob - 1e-12) {
                    return (float) $k;
                }
            }

            return (float) $hi;
        }
        $lo = -1.0;
        $hi = 1.0;
        while (self::cdf($dist, $params, $lo) > $prob && $lo > -1e9) {
            $lo *= 2;
        }
        while (self::cdf($dist, $params, $hi) < $prob && $hi < 1e9) {
            $hi *= 2;
        }
        for ($i = 0; $i < 200; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::cdf($dist, $params, $mid) < $prob) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
            if ($hi - $lo < 1e-10 * max(1, abs($mid))) {
                break;
            }
        }

        return ($lo + $hi) / 2;
    }

    /** @return array{mean: ?float, variance: ?float} */
    public static function moments(string $dist, array $params = []): array
    {
        $q = self::params($dist, $params);
        $m = fn ($mean, $var) => ['mean' => $mean === null ? null : (float) $mean, 'variance' => $var === null ? null : (float) $var];
        $s = $q['alpha'] + $q['beta'];

        return match ($dist) {
            'binomial' => $m($q['n'] * $q['p'], $q['n'] * $q['p'] * (1 - $q['p'])),
            'poisson' => $m($q['lambda'], $q['lambda']),
            'geometric' => $m(1 / $q['p'], (1 - $q['p']) / $q['p'] ** 2),
            'hypergeometric' => $m($q['n'] * $q['K'] / $q['N'], $q['N'] > 1 ? $q['n'] * $q['K'] / $q['N'] * (1 - $q['K'] / $q['N']) * ($q['N'] - $q['n']) / ($q['N'] - 1) : 0),
            'negbinomial' => $m($q['r'] / $q['p'], $q['r'] * (1 - $q['p']) / $q['p'] ** 2),
            'duniform' => $m(($q['a'] + $q['b']) / 2, (($q['b'] - $q['a'] + 1) ** 2 - 1) / 12),
            'bernoulli' => $m($q['p'], $q['p'] * (1 - $q['p'])),
            'normal' => $m($q['mu'], $q['sigma'] ** 2),
            't' => $m($q['df'] > 1 ? 0 : null, $q['df'] > 2 ? $q['df'] / ($q['df'] - 2) : null),
            'chi2' => $m($q['df'], 2 * $q['df']),
            'f' => $m(
                $q['df2'] > 2 ? $q['df2'] / ($q['df2'] - 2) : null,
                $q['df2'] > 4 ? 2 * $q['df2'] ** 2 * ($q['df'] + $q['df2'] - 2) / ($q['df'] * ($q['df2'] - 2) ** 2 * ($q['df2'] - 4)) : null,
            ),
            'uniform' => $m(($q['a'] + $q['b']) / 2, ($q['b'] - $q['a']) ** 2 / 12),
            'exponential' => $m(1 / $q['lambda'], 1 / $q['lambda'] ** 2),
            'gamma' => $m($q['alpha'] * $q['beta'], $q['alpha'] * $q['beta'] ** 2),
            'beta' => $m($q['alpha'] / $s, $q['alpha'] * $q['beta'] / ($s * $s * ($s + 1))),
            'lognormal' => $m(exp($q['mu'] + $q['sigma'] ** 2 / 2), (exp($q['sigma'] ** 2) - 1) * exp(2 * $q['mu'] + $q['sigma'] ** 2)),
            default => $m(null, null),
        };
    }

    /**
     * The probability a figure's shading stands for; a discrete range counts
     * its ends in ("X ≤ 3", "X ≥ 3", "2 ≤ X ≤ 5", the listed k).
     *
     * @param  array{mode?: string, a?: float|int, b?: float|int, k?: list<int>}|null  $shade
     */
    public static function shaded(string $dist, array $params, ?array $shade): ?float
    {
        if (! $shade) {
            return null;
        }
        $a = $shade['a'] ?? null;
        $b = $shade['b'] ?? null;
        $disc = self::isDiscrete($dist);
        $F = fn ($x) => self::cdf($dist, $params, (float) $x);
        $below = fn ($x) => $disc ? $F(ceil($x) - 1) : $F($x);

        return match ($shade['mode'] ?? null) {
            'points' => $disc && ! empty($shade['k']) ? array_sum(array_map(fn ($k) => self::pmf($dist, $params, (int) $k), array_unique($shade['k']))) : null,
            'left' => $a !== null ? $F($a) : null,
            'right' => $a !== null ? 1 - $below($a) : null,
            'between' => $a !== null && $b !== null ? max(0.0, $F(max($a, $b)) - $below(min($a, $b))) : null,
            'tails' => $a !== null && $b !== null ? $F(min($a, $b)) + 1 - $below(max($a, $b)) : null,
            default => null,
        };
    }

    public static function criticalSide(string $dist, ?array $shade): string
    {
        $mode = $shade['mode'] ?? null;
        if (in_array($mode, ['left', 'right', 'tails'], true)) {
            return $mode;
        }

        return in_array($dist, ['t', 'normal'], true) ? 'tails' : 'right';
    }

    /** @return list<float> one value for a tail, two (α/2 each) for both */
    public static function critical(string $dist, array $params, float $level = 0.05, string $side = 'right'): array
    {
        $alpha = min(0.5, max(0.0001, $level));
        if ($side === 'tails') {
            return [self::quantile($dist, $params, $alpha / 2), self::quantile($dist, $params, 1 - $alpha / 2)];
        }

        return [self::quantile($dist, $params, $side === 'left' ? $alpha : 1 - $alpha)];
    }

    /** How the books name it: Bin(10; 0.5), Po(3), t(10), χ²(5)… */
    public static function name(string $dist, array $params = []): string
    {
        $q = self::params($dist, $params);
        $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');

        return match ($dist) {
            'binomial' => "Bin({$q['n']}; {$f($q['p'])})",
            'poisson' => "Po({$f($q['lambda'])})",
            'geometric' => "Geom({$f($q['p'])})",
            'hypergeometric' => "H({$q['N']}; {$q['K']}; {$q['n']})",
            'negbinomial' => "NB({$q['r']}; {$f($q['p'])})",
            'duniform' => "U{{$f($q['a'])}…{$f($q['b'])}}",
            'bernoulli' => "Bern({$f($q['p'])})",
            't' => "t({$q['df']})",
            'chi2' => "χ²({$q['df']})",
            'f' => "F({$q['df']}; {$q['df2']})",
            'uniform' => "U({$f($q['a'])}; {$f($q['b'])})",
            'exponential' => "Exp({$f($q['lambda'])})",
            'gamma' => "Γ({$f($q['alpha'])}; {$f($q['beta'])})",
            'beta' => "B({$f($q['alpha'])}; {$f($q['beta'])})",
            'lognormal' => "LN({$f($q['mu'])}; {$f($q['sigma'])})",
            'normal' => "N({$f($q['mu'])}; {$f($q['sigma'])})",
            default => $dist,
        };
    }
}
