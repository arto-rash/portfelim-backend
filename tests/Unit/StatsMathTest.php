<?php

namespace Tests\Unit;

use App\Support\StatsMath;
use PHPUnit\Framework\TestCase;

/** The same book examples as frontend lib/figures/statsMath.test.ts: both sides must agree. */
class StatsMathTest extends TestCase
{
    private const SCORES = [13, 9, 18, 15, 14, 21, 7, 10, 11, 20, 5, 18, 37, 16, 17];

    private const SALARIES = [120, 160, 90, 175, 110, 80, 220, 150, 300, 95];

    public function test_quartiles_and_measures_follow_the_book(): void
    {
        $this->assertEquals(['min' => 5, 'q1' => 10, 'q2' => 15, 'q3' => 18, 'max' => 37], StatsMath::fiveNumbers(self::SCORES));
        $this->assertEquals(['min' => 1, 'q1' => 2.5, 'q2' => 4.5, 'q3' => 6.5, 'max' => 8], StatsMath::fiveNumbers([1, 2, 3, 4, 5, 6, 7, 8]));
        $this->assertEquals(150, StatsMath::mean(self::SALARIES));
        $this->assertEquals(135, StatsMath::median(self::SALARIES));
        $this->assertSame([3, 5], StatsMath::modes([2, 3, 3, 5, 5, 7]));
        $this->assertSame([], StatsMath::modes([4, 4, 6, 6]));
        $this->assertEqualsWithDelta(4, StatsMath::variance([2, 4, 4, 4, 5, 5, 7, 9]), 1e-9);
    }

    public function test_classes_and_the_normal_curve_match_the_drawing(): void
    {
        $this->assertEquals(['from' => 0, 'width' => 10, 'counts' => [1, 1, 1, 1, 1, 1, 1]], StatsMath::classes([0, 10, 20, 30, 40, 50, 60]));
        $this->assertEqualsWithDelta(0.6827, StatsMath::normalCdf(1) - StatsMath::normalCdf(-1), 1e-4);
        $this->assertEqualsWithDelta(0.05, StatsMath::shadedNormal(0, 1, ['mode' => 'tails', 'a' => -1.96, 'b' => 1.96]), 1e-4);
        $this->assertEqualsWithDelta(0.8186, StatsMath::shadedNormal(70, 8, ['mode' => 'between', 'a' => 62, 'b' => 86]), 1e-4);
    }

    public function test_facts_and_description_put_the_figure_into_words(): void
    {
        $box = ['kind' => 'stats', 'plot' => 'box', 'data' => self::SCORES, 'show' => ['quartiles' => true]];
        $facts = StatsMath::facts($box);
        $this->assertStringContainsString('median=15', $facts);
        $this->assertStringContainsString('Q1=10', $facts);
        $this->assertStringContainsString('Q3=18', $facts);
        $this->assertStringContainsString('box plot of the data 13, 9', StatsMath::describe($box));
        $this->assertStringContainsString('written on it: quartiles', StatsMath::describe($box));

        $normal = ['kind' => 'stats', 'plot' => 'dist', 'dist' => 'normal', 'params' => ['mu' => 100, 'sigma' => 15], 'shade' => ['mode' => 'right', 'a' => 130]];
        $this->assertStringContainsString('shaded area=0.0228', StatsMath::facts($normal));

        $pie = ['kind' => 'stats', 'plot' => 'pie', 'cats' => [['label' => 'A', 'value' => 1], ['label' => 'B', 'value' => 3]]];
        $this->assertStringContainsString('B=3 (75%, 270°)', StatsMath::facts($pie));
        $this->assertNull(StatsMath::facts(['kind' => 'chart']));
    }
}
