<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use App\Services\AnswerChecker;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A matrix question's key is computed, not trusted: it moves to the right
 * option, a blank gets the right value, and a question with no right option
 * is replaced.
 */
class MatrixCheckTest extends TestCase
{
    use RefreshDatabase;

    private const DET = 'A = $\begin{pmatrix}2&1\\\\5&3\end{pmatrix}$ matrisinin determinantını tapın.';

    private const INV = 'A = $\begin{pmatrix}1&2\\\\3&4\end{pmatrix}$ matrisinin tərs matrisini tapın.';

    public function test_a_wrong_key_moves_to_the_computed_option(): void
    {
        $checker = app(AnswerChecker::class);
        $q = $checker->checkMatrix(['type' => 'mcq', 'prompt' => self::DET, 'options' => ['1', '-1', '11', '$\frac{1}{2}$'], 'answer' => '11', 'meta' => []], $note);
        $this->assertSame('1', $q['answer']);
        $this->assertSame('calc', $q['meta']['verified']);
        $this->assertTrue($q['meta']['key_fixed']);
        $this->assertNotNull($note);

        $right = $checker->checkMatrix(['type' => 'mcq', 'prompt' => self::DET, 'options' => ['1', '-1', '11', '6'], 'answer' => '1', 'meta' => []], $note);
        $this->assertSame('calc', $right['meta']['verified']);
        $this->assertArrayNotHasKey('key_fixed', $right['meta']);
        $this->assertNull($note);
    }

    public function test_no_right_option_is_replaced_and_an_unreadable_one_leaves_it(): void
    {
        $checker = app(AnswerChecker::class);
        $q = $checker->checkMatrix(['type' => 'mcq', 'prompt' => self::DET, 'options' => ['2', '-1', '11', '6'], 'answer' => '2', 'meta' => []]);
        $this->assertTrue($q['meta']['stats_wrong']);

        $q = $checker->checkMatrix(['type' => 'mcq', 'prompt' => self::DET, 'options' => ['2', '-1', 'Heç biri', '6'], 'answer' => '2', 'meta' => []]);
        $this->assertArrayNotHasKey('stats_wrong', $q['meta'], '"none of these" may be the answer');
    }

    public function test_a_matrix_option_and_a_blank(): void
    {
        $checker = app(AnswerChecker::class);
        $options = ['$\begin{pmatrix}-2&1\\\\1.5&-0.5\end{pmatrix}$', '$\begin{pmatrix}4&-2\\\\-3&1\end{pmatrix}$', '$\begin{pmatrix}1&3\\\\2&4\end{pmatrix}$'];
        $q = $checker->checkMatrix(['type' => 'mcq', 'prompt' => self::INV, 'options' => $options, 'answer' => $options[1], 'meta' => []]);
        $this->assertSame($options[0], $q['answer']);

        $blank = $checker->checkMatrix(['type' => 'fill_blank', 'prompt' => self::DET, 'options' => [], 'answer' => '11', 'meta' => []]);
        $this->assertSame('1', $blank['answer']);

        $blank = $checker->checkMatrix(['type' => 'fill_blank', 'prompt' => self::INV, 'options' => [], 'answer' => '[[1,2],[3,4]]', 'meta' => []]);
        $this->assertSame('$\begin{pmatrix}-2&1\\\\\frac{3}{2}&-\frac{1}{2}\end{pmatrix}$', $blank['answer']);
        $this->assertSame(['[[-2,1],[3/2,-1/2]]'], $blank['meta']['accept']);
    }

    public function test_the_writer_gets_the_matrix_rule_only_for_matrices(): void
    {
        $this->assertTrue(OpenRouterService::isMatrixTopic(['subject' => 'Riyaziyyat', 'topic' => 'Matrislər və determinantlar']));
        $this->assertTrue(OpenRouterService::isMatrixTopic(['instructions' => 'Определители 3-го порядка']));
        $this->assertFalse(OpenRouterService::isMatrixTopic(['subject' => 'Riyaziyyat', 'topic' => 'Kvadrat tənliklər']));
    }

    public function test_a_computed_question_can_be_saved(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create(['user_id' => $teacher->id, 'title' => 'T', 'language' => 'Azerbaijani', 'status' => QuestionSet::STATUS_COMPLETED]);
        $this->actingAs($teacher, 'sanctum')->putJson("/api/question-sets/{$set->id}", ['questions' => [[
            'type' => 'mcq', 'prompt' => self::DET, 'options' => ['1', '-1'], 'answer' => '1', 'points' => 1,
            'meta' => ['verified' => 'calc', 'key_fixed' => true],
        ]]])->assertOk();
        $this->assertSame('calc', $set->questions()->first()->meta['verified']);
    }
}
