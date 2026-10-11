<?php

namespace Tests\Unit;

use App\Support\QuestionGrading;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Fill-in-the-blank: a student's typed answer against a key written in LaTeX.
 */
class FillAnswerMathTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function same(): array
    {
        return [
            'power' => ['x^2', '$x^2$'],
            'superscript digit' => ['x²', '$x^2$'],
            'braced power' => ['x^2', '$x^{2}$'],
            'fraction' => ['1/2', '$\frac{1}{2}$'],
            'dfrac with letters' => ['a/b', '$\dfrac{a}{b}$'],
            'root' => ['√3', '$\sqrt{3}$'],
            'root typed as sqrt' => ['sqrt(3)', '$\sqrt{3}$'],
            'coefficient' => ['2x', '$2 \cdot x$'],
            'times sign' => ['2*x', '$2x$'],
            'decimal comma' => ['3,5', '$3.5$'],
            'spaces' => ['x + 1', '$x+1$'],
            'pi' => ['2π', '$2\pi$'],
            'variable given' => ['x = 5', '5'],
            'key with variable' => ['5', '$x=5$'],
            'html key' => ['x^2', '<p>$x^2$</p>'],
            'case' => ['Bakı', 'bakı'],
            'minus sign' => ['−3', '$-3$'],
            'sin' => ['sin x', '$\sin x$'],
            'degrees' => ['90°', '$90^\circ$'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function different(): array
    {
        return [
            'wrong power' => ['x^3', '$x^2$'],
            'other variable' => ['y = 5', '$x=5$'],
            'reversed fraction' => ['2/1', '$\frac{1}{2}$'],
            'other number' => ['3.6', '3,5'],
            'empty-looking key' => ['5', '$$'],
        ];
    }

    #[DataProvider('same')]
    public function test_equal_answers_match(string $given, string $key): void
    {
        $this->assertTrue(QuestionGrading::sameAnswer($given, $key), "\"{$given}\" should match \"{$key}\"");
    }

    #[DataProvider('different')]
    public function test_different_answers_do_not_match(string $given, string $key): void
    {
        $this->assertFalse(QuestionGrading::sameAnswer($given, $key), "\"{$given}\" should not match \"{$key}\"");
    }
}
