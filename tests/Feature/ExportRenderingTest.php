<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExamExport;
use App\Support\CodeMarkup;
use App\Support\FigureImages;
use App\Support\MathImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * The exported files as a reader gets them: a Word file Word opens, with
 * the editor's formatting, formulas at their size and questions kept whole;
 * a PDF whose code and formulas sit where they belong.
 */
class ExportRenderingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        MathImages::flushMemory();
        FigureImages::flushMemory();
        config([
            'services.math.enabled' => true, 'services.math.render_url' => 'https://math.test/png?',
            'services.figures.render_url' => 'https://app.test/api/figure', 'services.figures.secret' => 's3cret',
        ]);
        Http::fake([
            // A long formula comes back wider than a line, a system tall; anything else small.
            'math.test/*' => fn ($request) => Http::response(match (true) {
                str_contains($request->url(), 'cases') => $this->png(150, 168),
                strlen(urldecode($request->url())) > 160 => $this->png(2400, 30),
                default => $this->png(60, 30),
            }, 200, ['Content-Type' => 'image/png']),
            'app.test/*' => Http::response($this->png(960, 720, false), 200, ['Content-Type' => 'image/png', 'X-Figure-Width' => '480']),
        ]);
    }

    /** Black ink in a white border, as the renderers send (the figure without the border). */
    private function png(int $w, int $h, bool $border = true): string
    {
        $im = imagecreatetruecolor($w + ($border ? 20 : 0), $h + ($border ? 20 : 0));
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagefilledrectangle($im, $border ? 10 : 0, $border ? 10 : 0, $w + ($border ? 9 : -1), $h + ($border ? 9 : -1), imagecolorallocate($im, 0, 0, 0));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function set(array $questions, string $title = 'Yoxlama'): QuestionSet
    {
        $set = QuestionSet::create([
            'user_id' => User::factory()->create()->id, 'group_id' => (string) Str::uuid(), 'variant_number' => 1,
            'title' => $title, 'language' => 'Azerbaijani', 'num_mcq' => count($questions), 'num_open' => 0,
            'status' => 'completed', 'credits_spent' => 0,
        ]);
        foreach ($questions as $i => $q) {
            $set->questions()->create(['type' => 'mcq', 'position' => $i + 1, 'points' => 1, 'answer' => 'a', 'options' => ['a', 'b'], ...$q]);
        }

        return $set;
    }

    private function wordXml(QuestionSet $set, bool $answers = false): string
    {
        $file = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($file, app(ExamExport::class)->docx($set, $answers));
        $zip = new ZipArchive;
        $zip->open($file);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($file);

        return $xml;
    }

    private function assertWellFormed(string $xml): void
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_use_internal_errors($previous);
        $this->assertNotFalse($doc, 'Word refuses a document.xml that is not well-formed XML');
    }

    public function test_a_less_than_or_an_ampersand_no_longer_makes_a_file_word_cannot_open(): void
    {
        $set = $this->set([
            ['prompt' => "Əgər x < 5 & y > 2 olarsa?\n```cpp\n#include <iostream>\nint main() { return a < b && c; }\n```", 'options' => ['a < b', 'R&D'], 'answer' => 'a < b'],
        ], 'Tom & Jerry <test>');

        foreach ([false, true] as $answers) {
            $xml = $this->wordXml($set, $answers);
            $this->assertWellFormed($xml);
            $this->assertStringContainsString('x &lt; 5 &amp; y', $xml);
            $this->assertStringContainsString('&lt;iostream&gt;', $xml);
            $this->assertStringContainsString('Tom &amp; Jerry &lt;test&gt;', $xml);
        }
    }

    public function test_the_editors_paragraphs_lists_and_tables_keep_their_formatting_in_word(): void
    {
        Exceptions::fake();
        $set = $this->set([[
            'prompt' => '<p><strong>Qalın</strong> və <span data-latex="\frac{a}{b}"></span></p><p>İkinci abzas<br>yeni sətir</p>'
                .'<ul><li>birinci bənd<ul><li>içində</li></ul></li><li>ikinci bənd</li></ul><table><tbody><tr><th>x</th><th>y</th></tr><tr><td>1</td><td>2</td></tr></tbody></table>',
        ]]);

        $xml = $this->wordXml($set);

        // A bare <br> or a list inside a paragraph used to throw, and the question fell back to plain text.
        Exceptions::assertNothingReported();
        $this->assertWellFormed($xml);
        $this->assertStringContainsString('<w:b w:val="1"/><w:bCs w:val="1"/></w:rPr><w:t xml:space="preserve">Qalın</w:t>', $xml, 'bold kept');
        $this->assertStringContainsString('<w:numPr>', $xml, 'the list is a list');
        $this->assertStringContainsString('içində', $xml, 'a list inside a list too');
        $this->assertStringContainsString('<w:tblBorders>', $xml, "the editor's table is ruled");
        $this->assertStringContainsString('v:imagedata', $xml, 'the formula is drawn');
    }

    public function test_word_formulas_have_their_size_and_a_question_stays_on_one_page(): void
    {
        $set = $this->set([['prompt' => 'Kök: $\sqrt{25}$', 'options' => ['$5$', '$-5$'], 'answer' => '$5$']]);

        $xml = $this->wordXml($set);

        // 60x30 px of ink at a third, not the 300-dpi image at full size.
        $this->assertStringContainsString('width:20px; height:10px', $xml);
        $this->assertStringContainsString('<w:keepNext w:val="1"/>', $xml);
    }

    public function test_figure_choices_are_two_to_a_row_in_word_and_kept_with_their_question_in_the_pdf(): void
    {
        $graph = ['v' => 1, 'kind' => 'graph', 'functions' => [['expr' => 'x']]];
        $set = $this->set([[
            'prompt' => 'Hansı qrafik?', 'options' => ['I', 'II', 'III', 'IV'], 'answer' => 'I',
            'option_figures' => [$graph, $graph, $graph, $graph],
        ]]);

        $xml = $this->wordXml($set);
        $this->assertWellFormed($xml);
        $this->assertSame(2, substr_count($xml, '<w:tr>') + substr_count($xml, '<w:tr '), 'four figures in two rows');
        $this->assertStringContainsString('<w:cantSplit', $xml, 'a letter never leaves its figure');

        $html = view('pdf.test', ['set' => $set, 'withAnswers' => false])->render();
        $keep = strpos($html, '<div class="keep">');
        $this->assertNotFalse($keep);
        $this->assertGreaterThan($keep, strpos($html, '<table class="option-figures">'));
        $this->assertLessThan(strpos($html, '</div>', strpos($html, '</table>', $keep)), strpos($html, '</table>', $keep), 'the choices close inside the kept block');
        $this->assertStringStartsWith('%PDF', app(ExamExport::class)->pdf($set, false));
    }

    public function test_tall_formulas_keep_their_size_and_long_ones_break_into_lines(): void
    {
        // A 150 x 168 px system at a third: 50 x 56, no longer squeezed into 22 px.
        $tall = MathImages::img('\begin{cases}x=1\\\\y=2\end{cases}');
        $this->assertStringContainsString('width="50" height="56"', $tall);
        $this->assertMatchesRegularExpression('/margin-top:[1-9][0-9.]*em;margin-bottom:-[0-9.]+em/', $tall, 'its line made tall enough, lowered onto the axis');

        // 2400 px of formula: cut at its = and + into runs that fit a line, each its own image.
        $long = '(a+b)^{10}=a^{10}+10a^{9}b+45a^{8}b^{2}+120a^{7}b^{3}+210a^{6}b^{4}+252a^{5}b^{5}+210a^{4}b^{6}+120a^{3}b^{7}+45a^{2}b^{8}+10ab^{9}+b^{10}';
        $pieces = MathImages::pieces($long, 800);
        $this->assertGreaterThan(1, count($pieces));
        $this->assertSame(str_replace(' ', '', $long), implode('', $pieces));
        $this->assertStringStartsWith('+', $pieces[1], 'a run starts with its sign');
        $this->assertSame(['\begin{cases}x+y=3\\\\x-y=1\end{cases}'], MathImages::pieces('\begin{cases}x+y=3\\\\x-y=1\end{cases}', 900), 'a group is never cut');

        MathImages::prefetch([$long]);
        $this->assertGreaterThan(1, substr_count(MathImages::img($long), '<img'));
    }

    public function test_upright_chemistry_is_sent_so_the_renderer_keeps_it_upright(): void
    {
        $this->assertSame('\mathrm{H}_2\mathrm{SO}_4 + \mathrm{2NaOH}', MathImages::forRenderer('\mathrm{H_2SO_4 + 2NaOH}'));
        $this->assertSame('\mathrm{SO}_4^{2-}', MathImages::forRenderer('\mathrm{SO_4^{2-}}'));
        $this->assertSame('\mathrm{d}x + a_{\mathrm{max}}', MathImages::forRenderer('\mathrm{d}x + a_{\mathrm{max}}'), 'nothing to split: as it was');

        MathImages::prefetch(['\mathrm{H_2O}']);
        Http::assertSent(fn ($r) => str_contains(urldecode($r->url()), '\mathrm{H}_2\mathrm{O}'));
    }

    public function test_pdf_inline_code_is_grey_on_its_own_runs_in_the_codes_font(): void
    {
        $inline = CodeMarkup::inline('std::vector<int> v;', 'cpp');
        $pdf = CodeMarkup::forPdf('<p>Kod '.$inline.' burada</p>');

        $this->assertStringContainsString('background: none;">', $pdf, 'no box on the code itself (dompdf drew it a line too high)');
        $this->assertStringContainsString('<span style="'.CodeMarkup::MONO.' background-color: #f0f2f5;">::</span>', $pdf);
        $this->assertSame('<p>'.CodeMarkup::inline('x = 1').'</p>', CodeMarkup::forPdf('<p>'.CodeMarkup::inline('x = 1').'</p>'), 'plain code is left alone');
    }
}
