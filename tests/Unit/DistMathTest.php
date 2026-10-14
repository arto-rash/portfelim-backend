<?php

namespace Tests\Unit;

use App\Support\DistMath;
use PHPUnit\Framework\TestCase;

/** The same table values as the frontend's distMath.test.ts. */
class DistMathTest extends TestCase
{
    public function test_discrete_probabilities(): void
    {
        $this->assertEqualsWithDelta(0.1172, DistMath::pmf('binomial', ['n' => 10, 'p' => 0.5], 3), 5e-4);
        $this->assertEqualsWithDelta(0.3828, DistMath::cdf('binomial', ['n' => 10, 'p' => 0.3], 2), 5e-4);
        $this->assertEqualsWithDelta(0.4232, DistMath::cdf('poisson', ['lambda' => 3], 2), 5e-4);
        $this->assertEqualsWithDelta(0.128, DistMath::pmf('geometric', ['p' => 0.2], 3), 5e-4);
        $this->assertEqualsWithDelta(0.3874, DistMath::pmf('hypergeometric', ['N' => 20, 'K' => 7, 'n' => 5], 2), 5e-4);
        $this->assertEqualsWithDelta(0.1875, DistMath::pmf('negbinomial', ['r' => 3, 'p' => 0.5], 5), 5e-4);
    }

    public function test_critical_values_and_cdfs(): void
    {
        $this->assertEqualsWithDelta(2.228, DistMath::quantile('t', ['df' => 10], 0.975), 5e-4);
        $this->assertEqualsWithDelta(11.070, DistMath::quantile('chi2', ['df' => 5], 0.95), 1e-3);
        $this->assertEqualsWithDelta(3.326, DistMath::quantile('f', ['df' => 5, 'df2' => 10], 0.95), 1e-3);
        $this->assertEqualsWithDelta(0.594, DistMath::cdf('gamma', ['alpha' => 2, 'beta' => 2], 4), 5e-4);
        $this->assertEqualsWithDelta(0.5798, DistMath::cdf('beta', ['alpha' => 2, 'beta' => 5], 0.3), 5e-4);
        $this->assertEqualsWithDelta(-2.228, DistMath::critical('t', ['df' => 10], 0.05, 'tails')[0], 5e-4);
    }

    public function test_shaded_and_moments(): void
    {
        $p = ['n' => 10, 'p' => 0.5];
        $this->assertEqualsWithDelta(0.1719, DistMath::shaded('binomial', $p, ['mode' => 'left', 'a' => 3]), 5e-4);
        $this->assertEqualsWithDelta(0.6562, DistMath::shaded('binomial', $p, ['mode' => 'between', 'a' => 4, 'b' => 6]), 5e-4);
        $this->assertEqualsWithDelta(0.05, DistMath::shaded('chi2', ['df' => 5], ['mode' => 'right', 'a' => 11.07]), 5e-4);
        $this->assertEqualsWithDelta(3.0, DistMath::moments('binomial', ['n' => 10, 'p' => 0.3])['mean'], 1e-9);
        $this->assertNull(DistMath::moments('t', ['df' => 2])['variance']);
        $this->assertSame('χ²(5)', DistMath::name('chi2', ['df' => 5]));
    }
}
