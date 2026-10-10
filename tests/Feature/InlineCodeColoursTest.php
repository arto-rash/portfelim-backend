<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\User;
use App\Services\ExamExport;
use App\Support\CodeLanguage;
use App\Support\CodeMarkup;
use App\Support\ExamMarkup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * Inline code — `num = int(input())` as a choice — coloured in the question's
 * language: its first code block's, else the test's most common one, else
 * none. The PDF, the Word file and the student's quiz all agree with the editor.
 */
class InlineCodeColoursTest extends TestCase
{
    use RefreshDatabase;

    private const INPUT = "`num = int(input('Ədəd daxil edin: '))`";

    private const BUILT_IN = '<span style="color: #8250df;">';

    public function test_inline_code_in_a_language_is_coloured_and_without_one_stays_plain(): void
    {
        $html = ExamMarkup::render('A) '.self::INPUT, 'python');
        $this->assertStringContainsString(self::BUILT_IN.'int</span>('.self::BUILT_IN.'input</span>(', $html);
        $this->assertStringContainsString("<span style=\"color: #0a3069;\">'Ədəd daxil edin: '</span>", $html);
        $this->assertSame($html, ExamMarkup::render('A) '.self::INPUT, 'py'), 'aliases colour the same');

        $plain = ExamMarkup::render('A) '.self::INPUT);
        $this->assertStringNotContainsString('<span', $plain, 'a short snippet is never guessed');
        $this->assertStringContainsString('num = int(input(&#039;Ədəd daxil edin: &#039;))</code>', $plain);

        // The editor's HTML: inline <code> the same way.
        $editor = ExamMarkup::render('<p>Hansı? <code>print(len(xs))</code></p>', 'python');
        $this->assertStringContainsString(self::BUILT_IN.'print</span>', $editor);
        $this->assertStringNotContainsString('<span style', CodeMarkup::inline('print(x)'));
    }

    public function test_a_question_takes_its_first_block_then_the_tests_most_common_then_none(): void
    {
        $block = fn (string $lang): string => "Nə çap olunur?\n```{$lang}\nx\n```";

        $this->assertSame([0 => 'python', 1 => 'java', 2 => 'python', 3 => 'cpp', 4 => 'python'], CodeLanguage::forQuestions([
            ['prompt' => $block('py')],
            ['prompt' => 'Nə çap olunur?', 'options' => ['`a`'], 'explanation' => $block('java')],
            ['prompt' => 'Hansı doğrudur?', 'options' => [self::INPUT, '`print(num)`']],
            ['prompt' => '<p>Kod:</p><pre><code class="language-cpp">int a;</code></pre>'],
            ['prompt' => "Nə çap olunur?\n```\nfor i in range(3):\n    print(i)\n```"],
        ]));
        $this->assertSame([null], CodeLanguage::forQuestions([['prompt' => 'Sual', 'options' => [self::INPUT]]]));
        $this->assertSame('sql', CodeLanguage::ofQuestion(['prompt' => 'Uyğunlaşdırın', 'options' => [['l' => '`a`', 'r' => $block('sql')]]]));
    }

    public function test_the_pdf_and_word_colour_inline_choices_like_the_editor(): void
    {
        $set = $this->set([
            ['prompt' => "Nə çap olunur?\n```python\nx = 1\n```", 'options' => ['1', '2'], 'answer' => '1'],
            ['prompt' => 'Hansı sətir ədəd oxuyur?', 'options' => [self::INPUT, '`num = input()`'], 'answer' => self::INPUT],
        ]);

        $pdfHtml = view('pdf.test', ['set' => $set, 'withAnswers' => false])->render();
        $this->assertStringContainsString(self::BUILT_IN.'int</span>', $pdfHtml);
        $answersHtml = view('pdf.answers', ['set' => $set])->render();
        $this->assertStringContainsString(self::BUILT_IN.'int</span>', $answersHtml, 'the answer key too');
        $this->assertStringStartsWith('%PDF', app(ExamExport::class)->pdf($set, false));

        // Only the inline choices have a built-in (int, input): its colour in Word comes from them.
        $this->assertStringContainsStringIgnoringCase('8250df', $this->wordXml($set));

        $plain = $this->set([['prompt' => 'Hansı sətir ədəd oxuyur?', 'options' => [self::INPUT, '`x`'], 'answer' => '`x`']]);
        $this->assertStringNotContainsStringIgnoringCase('8250df', $this->wordXml($plain));
        $this->assertStringNotContainsString(self::BUILT_IN, view('pdf.test', ['set' => $plain, 'withAnswers' => false])->render());
    }

    public function test_the_students_quiz_is_told_the_language_its_missing_explanation_gives(): void
    {
        $set = $this->set([
            ['prompt' => 'Hansı doğrudur?', 'options' => [self::INPUT, '`x`'], 'answer' => '`x`', 'explanation' => "Belə:\n```python\nx = 1\n```"],
            ['prompt' => 'Sual', 'options' => ['`a`', '`b`'], 'answer' => '`a`'],
        ]);
        $quiz = Quiz::create([
            'user_id' => $set->user_id, 'group_id' => $set->group_id, 'title' => 'Kod', 'code' => 'KOD123',
            'is_open' => true, 'password_required' => false, 'show_results' => true,
        ]);

        $questions = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])->assertOk()->json('questions');

        $this->assertSame(['python', 'python'], array_column($questions, 'code_lang'));
        $this->assertArrayNotHasKey('explanation', $questions[0]);
    }

    private function set(array $questions): QuestionSet
    {
        $set = QuestionSet::create([
            'user_id' => User::factory()->create()->id, 'group_id' => (string) Str::uuid(), 'variant_number' => 1,
            'title' => 'Python', 'language' => 'Azerbaijani', 'num_mcq' => count($questions), 'num_open' => 0,
            'status' => 'completed', 'credits_spent' => 0,
        ]);
        foreach ($questions as $i => $q) {
            $set->questions()->create(['type' => 'mcq', 'position' => $i + 1, 'points' => 1, ...$q]);
        }

        return $set;
    }

    private function wordXml(QuestionSet $set): string
    {
        $file = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($file, app(ExamExport::class)->docx($set, false));
        $zip = new ZipArchive;
        $zip->open($file);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($file);

        return $xml;
    }
}
