<?php

namespace Tests\Feature;

use App\Services\OpenRouterService;
use Tests\TestCase;

class BareMathQuestionsTest extends TestCase
{
    public function test_generated_questions_keep_no_latex_source_and_fractions_accept_their_simplest_form(): void
    {
        $normalize = new \ReflectionMethod(OpenRouterService::class, 'normalizeQuestions');
        [$calc, $frac] = $normalize->invoke(app(OpenRouterService::class), [
            ['type' => 'fill_blank', 'prompt' => 'Hesablayın: 15 \times 6 - 80 \div 4 = \text{____}', 'answer' => '70'],
            ['type' => 'fill_blank', 'prompt' => 'Kəsrləri toplayın: $\frac{4}{9} + \frac{2}{9} =$ ____', 'answer' => '\frac{6}{9}', 'explanation' => 'Sürətlər toplanır: 4 + 2 = 6, yəni \frac{6}{9}.'],
        ]);

        $this->assertSame('Hesablayın: $15 \times 6 - 80 \div 4 =$ ____', $calc['prompt']);
        $this->assertSame('$\frac{6}{9}$', $frac['answer']);
        $this->assertSame(['2/3'], $frac['meta']['accept']);
        $this->assertStringContainsString('$\frac{6}{9}$', $frac['explanation']);
    }

    public function test_a_true_false_question_says_yanlis_not_yalan(): void
    {
        $normalize = new \ReflectionMethod(OpenRouterService::class, 'normalizeQuestions');
        [$q] = $normalize->invoke(app(OpenRouterService::class), [
            ['type' => 'true_false', 'prompt' => 'Şimal Buzlu okeanı Cənub qütbündədir.', 'options' => ['Doğru', 'Yalan'], 'answer' => 'Yalan'],
        ]);

        $this->assertSame(['Doğru', 'Yanlış'], $q['options']);
        $this->assertSame('Yanlış', $q['answer']);
    }
}
