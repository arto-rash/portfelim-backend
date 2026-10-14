<?php

namespace Tests\Unit;

use App\Support\MatrixMath;
use App\Support\QuestionGrading;
use PHPUnit\Framework\TestCase;

class MatrixMathTest extends TestCase
{
    private const A = '\begin{pmatrix}1&2\\\\3&4\end{pmatrix}';

    private const B = '\begin{pmatrix}0&1\\\\1&0\end{pmatrix}';

    private function m(string $s): array
    {
        return MatrixMath::parse($s);
    }

    public function test_numbers_as_written(): void
    {
        $this->assertSame([-2, 1], MatrixMath::number('$-2$'));
        $this->assertSame([1, 2], MatrixMath::number('\dfrac{1}{2}'));
        $this->assertSame([1, 2], MatrixMath::number('0,5'));
        $this->assertSame([-3, 4], MatrixMath::number('−3/4'));
        $this->assertNull(MatrixMath::number('x'));
        $this->assertNull(MatrixMath::number('2 3'));
    }

    public function test_reading_every_way_a_matrix_is_written(): void
    {
        $want = [[[1, 1], [2, 1]], [[3, 1], [4, 1]]];
        foreach ([self::A, '\begin{bmatrix}1 & 2 \\\\ 3 & 4\end{bmatrix}', '[[1,2],[3,4]]', '[[1, 2], [3, 4]]', '1 2; 3 4', "1 2\n3 4", '(1,2),(3,4)'] as $s) {
            $this->assertSame($want, $this->m($s), $s);
        }
        $this->assertNull(MatrixMath::parse('5'));
        $this->assertNull(MatrixMath::parse('\begin{pmatrix}x&2\\\\3&4\end{pmatrix}'));
        $this->assertTrue(MatrixMath::inText('$\begin{vmatrix}1&2\\\\3&4\end{vmatrix}$')[0]['det']);
    }

    public function test_operations(): void
    {
        $a = $this->m(self::A);
        $this->assertSame([-2, 1], MatrixMath::det($a));
        $this->assertSame([0, 1], MatrixMath::det($this->m('[[1,2],[2,4]]')));
        $this->assertSame([6, 1], MatrixMath::det($this->m('[[2,0,1],[1,3,2],[1,1,2]]')));
        $this->assertSame($this->m('[[-2,1],[3/2,-1/2]]'), MatrixMath::inverse($a));
        $this->assertNull(MatrixMath::inverse($this->m('[[1,2],[2,4]]')));
        $this->assertSame($this->m('[[2,1],[4,3]]'), MatrixMath::product($a, $this->m(self::B)));
        $this->assertSame($this->m('[[1,3],[2,4]]'), MatrixMath::transpose($a));
        $this->assertSame(1, MatrixMath::rank($this->m('[[1,2],[2,4]]')));
        $this->assertSame(2, MatrixMath::rank($a));
    }

    public function test_what_a_question_asks(): void
    {
        $A = 'A = $'.self::A.'$';
        $B = 'B = $'.self::B.'$';
        $this->assertSame(['kind' => 'number', 'value' => [-2, 1]], MatrixMath::asked("$A matrisinin determinantını tapın."));
        $this->assertSame(['kind' => 'number', 'value' => [-2, 1]], MatrixMath::asked('Hesablayın: $\begin{vmatrix}1&2\\\\3&4\end{vmatrix}$'));
        $this->assertSame($this->m('[[2,1],[4,3]]'), MatrixMath::asked("$A, $B. ".'$A\cdot B$ hasilini tapın.')['value']);
        $this->assertSame($this->m('[[3,4],[1,2]]'), MatrixMath::asked("$A, $B. ".'$B\cdot A$ hasilini tapın.')['value'], 'order as written');
        $this->assertSame($this->m('[[-2,1],[3/2,-1/2]]'), MatrixMath::asked("$A. ".'$A^{-1}$ tərs matrisini tapın.')['value']);
        $this->assertSame(['kind' => 'number', 'value' => [2, 1]], MatrixMath::asked("$A, $B. ".'$\det(A\cdot B)$ — determinantı tapın.'));
        $this->assertSame(['kind' => 'number', 'value' => [2, 1]], MatrixMath::asked("$A matrisinin rankı neçədir?"));

        // Not computed: a scalar, a power, a letter in a cell, a bare matrix.
        $this->assertNull(MatrixMath::asked("$A, $B. ".'$2A + B$ matrisini tapın.'));
        $this->assertNull(MatrixMath::asked("$A. ".'$A^2$ matrisini tapın.'));
        $this->assertNull(MatrixMath::asked('$\begin{vmatrix}x&2\\\\3&4\end{vmatrix} = 0$ olarsa, x = ?'));
        $this->assertNull(MatrixMath::asked("$A verilib. Bu matris kvadratdırmı?"));
        $this->assertNull(MatrixMath::asked("$A olarsa, ".'$A + A^T$ matrisinin determinantı ___ olar.'), 'a sum with a transpose');
        $this->assertNull(MatrixMath::asked("$A, $B. ".'$A \cdot B^{-1}$ matrisini tapın.'));
        $this->assertNull(MatrixMath::asked("$A, $B. ".'$A + B - A$ matrisini tapın.'));
        $this->assertSame([[[6, 1], [8, 1]], [[10, 1], [12, 1]]], MatrixMath::asked('Əgər $A = \begin{pmatrix} 1 & 2 \\\\ 3 & 4 \end{pmatrix}$ və $B = \begin{pmatrix} 5 & 6 \\\\ 7 & 8 \end{pmatrix}$ olarsa, $A+B$ matrisi _______ bərabərdir.')['value']);
    }

    public function test_a_student_types_a_matrix_answer_any_way(): void
    {
        foreach (['[[-2,1],[3/2,-1/2]]', '-2 1; 1,5 -0,5', "-2 1\n3/2 -1/2", '$\begin{pmatrix}-2&1\\\\\frac{3}{2}&-\frac{1}{2}\end{pmatrix}$'] as $typed) {
            $this->assertTrue(QuestionGrading::sameAnswer($typed, '$\begin{pmatrix}-2&1\\\\\frac{3}{2}&-\frac{1}{2}\end{pmatrix}$'), $typed);
        }
        $this->assertFalse(QuestionGrading::sameAnswer('[[-2,1],[3/2,1/2]]', '[[-2,1],[3/2,-1/2]]'));
        $this->assertTrue(QuestionGrading::sameAnswer('5', '5'), 'numbers unchanged');
    }
}
