<?php

namespace Tests\Unit;

use App\Support\BareMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BareMathTest extends TestCase
{
    public static function wrapped(): array
    {
        return [
            'prompt with a blank' => ['Hesablayın: 15 \times 6 - 80 \div 4 = \text{____}', 'Hesablayın: $15 \times 6 - 80 \div 4 =$ ____'],
            'answer alone' => ['\frac{6}{9}', '$\frac{6}{9}$'],
            'between words' => ['Sadələşdirin: \sqrt{16} + 2 neçədir?', 'Sadələşdirin: $\sqrt{16} + 2$ neçədir?'],
            'already marked' => ['Toplayın: $\frac{4}{9} + \frac{2}{9}$', 'Toplayın: $\frac{4}{9} + \frac{2}{9}$'],
            'mixed' => ['$x$ üçün 3 \cdot x = 12', '$x$ üçün $3 \cdot x = 12$'],
            'blank inside a formula' => ['Hesablayın: $15 \\times 6 - 80 \\div 4 = \\text{____}$', 'Hesablayın: $15 \\times 6 - 80 \\div 4 =$ ____'],
            'blank in the middle' => ['Fill in: $16n - 12m = \\text{___} \\times (4n - 3m)$.', 'Fill in: $16n - 12m =$ ____ $\\times (4n - 3m)$.'],
            'two formulas' => ['Tənliyi həll edin: $4x + 10 = 50$. $x = \\text{____}$', 'Tənliyi həll edin: $4x + 10 = 50$. $x =$ ____'],
            'plain prose' => ['Kökü yoxdur', 'Kökü yoxdur'],
            'code string' => ["print('a\\nb')", "print('a\\nb')"],
            'code marks' => ['`x\times y`', '`x\times y`'],
        ];
    }

    #[DataProvider('wrapped')]
    public function test_bare_maths_is_put_in_dollars(string $in, string $out): void
    {
        $this->assertSame($out, BareMath::wrap($in));
    }

    public function test_fractions_not_in_lowest_terms_get_their_simplest_form(): void
    {
        $this->assertSame(['2/3'], BareMath::equivalentFractions('\frac{6}{9}'));
        $this->assertSame(['2/3'], BareMath::equivalentFractions('$\frac{6}{9}$'));
        $this->assertSame(['2/3'], BareMath::equivalentFractions('6/9'));
        $this->assertSame(['2'], BareMath::equivalentFractions('8/4'));
        $this->assertSame(['-1/2'], BareMath::equivalentFractions('\frac{-3}{6}'));
        $this->assertSame([], BareMath::equivalentFractions('2/3'));
        $this->assertSame([], BareMath::equivalentFractions('sıfır'));
    }
}
