<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Services\OpenRouterService;
use App\Support\CodeMarkup;
use App\Support\ExamMarkup;
use App\Support\QuestionGrading;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Code in exam questions — a Python quiz, an SQL query — kept as code from
 * the model's JSON to the PDF and the Word file: indentation intact, never
 * read as maths, highlighted by its language.
 */
class CodeMarkupTest extends TestCase
{
    private const PROMPT = "Nə çap olunacaq?\n```python\nx = \"\$HOME\"  # şərh\nfor i in range(3):\n    print(i ** 2, a_{1})\n```\nVə `len(xs)` nədir? \$x^2\$";

    public function test_a_fenced_block_is_highlighted_by_its_language_with_indentation_kept(): void
    {
        $html = ExamMarkup::render(self::PROMPT);

        $this->assertStringContainsString('<pre class="code"', $html);
        $this->assertStringContainsString('<span style="color: #cf222e;">for</span>', $html);
        $this->assertStringContainsString('<span style="color: #6e7781; font-style: italic;"># şərh</span>', $html);
        $this->assertStringContainsString("\n    ", $html, 'indentation survives');
        // No blank line between the sentence and the block.
        $this->assertStringNotContainsString('<br />'."\n".'<pre', $html);
    }

    public function test_code_is_never_read_as_maths_or_markup(): void
    {
        $html = ExamMarkup::render(self::PROMPT);

        $this->assertStringContainsString('$HOME', $html);
        $this->assertStringContainsString('a_{', $html, '_{ inside code is not a subscript');
        $this->assertStringContainsString('len(xs)</code>', $html);
        // The real formula outside the code is still maths.
        $this->assertSame(['x^2'], ExamMarkup::latexIn(self::PROMPT));
        $this->assertFalse(ExamMarkup::hasMath("```bash\necho \$A \$B\n```"));
    }

    public function test_latex_repairs_leave_code_byte_for_byte(): void
    {
        $code = "```bash\necho \$A\nls \$B\n```";

        $this->assertSame($code, ExamMarkup::fixMathControlChars($code));
        $this->assertSame($code, ExamMarkup::normalizeMarkup($code));
        $this->assertSame('\(x\)', CodeMarkup::extract('`\(x\)`', $slots) === "\x00C0\x00" ? $slots[0]['code'] : null);
    }

    public function test_a_question_about_html_is_still_markup(): void
    {
        $html = ExamMarkup::render('Bu teq nə edir? `<p>salam</p>`');

        $this->assertStringContainsString('&lt;p&gt;salam&lt;/p&gt;</code>', $html);
    }

    public function test_the_editors_code_block_is_highlighted_too(): void
    {
        $html = ExamMarkup::render('<p>Nədir?</p><pre><code class="language-python">if a &lt; b:'."\n".'    pass</code></pre><p>və <code>x</code></p>');

        $this->assertStringContainsString('<span style="color: #cf222e;">if</span> a &lt; b:', $html);
        $this->assertStringContainsString('x</code>', $html);
        $this->assertStringNotContainsString('%%CODE', $html);
    }

    public function test_a_code_block_without_a_language_is_guessed_and_prose_stays_plain(): void
    {
        $cpp = CodeMarkup::highlight("int main() {\n  int a, b;\n  cin >> a >> b;\n  cout << a + b;\n  return 0;\n}", null);
        $this->assertStringContainsString('<span style="color: #cf222e;">return</span>', $cpp);

        $pascal = CodeMarkup::highlight("var a: integer;\nbegin\n  readln(a);\n  writeln(a*2);\nend.", null);
        $this->assertStringContainsString('<span style="color: #cf222e;">begin</span>', $pascal);

        $this->assertSame('Bu sual haqqında düşünün.', CodeMarkup::highlight('Bu sual haqqında düşünün.', null));
    }

    public function test_a_whole_answer_wrapped_in_a_json_fence_is_unwrapped_but_code_stays(): void
    {
        $this->assertSame('Salam', CodeMarkup::unwrap("```json\nSalam\n```"));
        $this->assertSame("```python\nprint(1)\n```", CodeMarkup::unwrap("```python\nprint(1)\n```"));
    }

    public function test_word_gets_one_paragraph_per_line_with_hard_spaces(): void
    {
        $word = CodeMarkup::forWord('<p><strong>1. </strong>'.ExamMarkup::render("Q\n```python\ndef f():\n    \"\"\"a\n    b\"\"\"\n```").'</p>');

        $this->assertStringNotContainsString('<pre', $word);
        $this->assertStringContainsString('&nbsp;&nbsp;&nbsp;&nbsp;', $word);
        // A string spanning two lines is closed and reopened, so each paragraph is balanced.
        foreach (explode('</p>', $word) as $paragraph) {
            $this->assertSame(substr_count($paragraph, '<span'), substr_count($paragraph, '</span>'), $paragraph);
        }
        $this->assertStringNotContainsString('<p></p>', $word);
    }

    public function test_generation_keeps_code_and_strips_marks_from_typed_answers(): void
    {
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);

        $inner = json_encode(['language' => 'Azerbaijani', 'questions' => [
            ['type' => 'mcq', 'prompt' => "Nə çap olunacaq?\n```python\nfor i in range(2):\n    print(i)\n```", 'passage' => '',
                'options' => ['`0 1`', '`1 2`', '`0 1 2`', '`x_1`'], 'pairs' => [], 'answer' => '`0 1`', 'accept' => [],
                'explanation' => '', 'bloom' => 'apply', 'difficulty' => 'easy', 'skill' => 'trace', 'points' => 1],
            ['type' => 'fill_blank', 'prompt' => 'Uzunluq: `____(xs)`', 'passage' => '', 'options' => [], 'pairs' => [],
                'answer' => '`len`', 'accept' => ['`len()`'], 'explanation' => '', 'bloom' => 'remember',
                'difficulty' => 'easy', 'skill' => 'syntax', 'points' => 1],
        ]], JSON_UNESCAPED_UNICODE);

        Http::fake(['*' => Http::response(['model' => 'test-model', 'choices' => [['message' => ['content' => $inner]]]], 200)]);

        $result = app(OpenRouterService::class)->generateQuestions(collect(), ['language' => 'Azerbaijani', 'counts' => ['mcq' => 1, 'fill_blank' => 1]]);
        [$mcq, $fill] = $result['questions'];

        $this->assertStringContainsString("```python\nfor i in range(2):\n    print(i)\n```", $mcq['prompt']);
        $this->assertContains('`x_1`', $mcq['options'], 'code options are not wrapped as maths');
        $this->assertContains($mcq['answer'], $mcq['options']);
        $this->assertSame('len', $fill['answer']);
        $this->assertSame(['len()'], $fill['meta']['accept']);

        Http::assertSent(fn ($request) => str_contains(json_encode($request->data()), 'fenced block'));
    }

    public function test_names_in_code_are_ascii_while_strings_and_comments_keep_any_alphabet(): void
    {
        $source = "Siyahı nədir?\n```python\nsiyahı = ['alma', \"Əli\"]  # meyvə siyahısı\nfor ədəd in siyahı:\n    print(f\"Salam, {ədəd}! сумма\")\n```\nVə `len(siyahı)`?";

        $this->assertSame(
            "Siyahı nədir?\n```python\nsiyahi = ['alma', \"Əli\"]  # meyvə siyahısı\nfor eded in siyahi:\n    print(f\"Salam, {eded}! сумма\")\n```\nVə `len(siyahi)`?",
            CodeMarkup::asciiNames($source),
        );
        $this->assertSame('`summa = 0`', CodeMarkup::asciiNames('`сумма = 0`'));
        $this->assertSame('Kod yoxdur, siyahı sözdür.', CodeMarkup::asciiNames('Kod yoxdur, siyahı sözdür.'));
    }

    public function test_a_typed_answer_matches_with_or_without_backticks(): void
    {
        $q = new Question(['type' => 'fill_blank', 'prompt' => '____', 'answer' => '`len`', 'options' => []]);

        $this->assertTrue(QuestionGrading::isCorrect($q, 'len'));
        $this->assertTrue(QuestionGrading::isCorrect($q, '`len`'));
    }
}
