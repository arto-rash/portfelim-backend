<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExamExport;
use App\Support\MathImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * A fill-in's other accepted answers in the answer key (PDF and Word) are
 * rendered like the answer itself: a formula as a formula, not "$x^2$".
 */
class AcceptedAnswersExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.math.enabled' => true, 'services.math.render_url' => 'https://math.test/png?']);
        Storage::fake('local');
        MathImages::flushMemory();
        $im = imagecreatetruecolor(60, 30);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagefilledrectangle($im, 10, 8, 49, 21, imagecolorallocate($im, 0, 0, 0));
        ob_start();
        imagepng($im);
        Http::fake(['math.test/*' => Http::response((string) ob_get_clean(), 200, ['Content-Type' => 'image/png'])]);
    }

    private function set(): QuestionSet
    {
        $set = QuestionSet::create([
            'user_id' => User::factory()->create()->id, 'group_id' => (string) Str::uuid(), 'variant_number' => 1,
            'title' => 'Kvadrat', 'language' => 'Azerbaijani', 'num_mcq' => 0, 'num_open' => 0,
            'status' => 'completed', 'credits_spent' => 0,
        ]);
        $set->questions()->create([
            'type' => 'fill_blank', 'position' => 1, 'points' => 1,
            'prompt' => 'x·x = ____', 'answer' => '$x^2$',
            'meta' => ['accept' => ['$x^2$', 'x^{2}', 'a < b']],
        ]);

        return $set;
    }

    public function test_accepted_answers_render_their_markup_and_stay_escaped(): void
    {
        $html = ExamExport::acceptedHtml(['$x^2$', 'x^{2}', 'a < b', '', 5]);
        $this->assertStringNotContainsString('$x^2$', $html, 'the formula is drawn, not shown raw');
        $this->assertStringContainsString('<img', $html);
        $this->assertStringContainsString('x<sup>2</sup>', $html);
        $this->assertStringContainsString('a &lt; b', $html, 'text is still escaped');
        $this->assertSame(2, substr_count($html, ', '), 'blank and non-text entries are skipped');
    }

    public function test_the_pdf_key_and_the_word_key_render_them(): void
    {
        $set = $this->set();
        $this->assertContains('x^2', ExamExport::latexIn([$set]), 'their formulas are prefetched too');

        $answers = view('pdf.answers', ['set' => $set])->render();
        $this->assertStringNotContainsString('$x^2$', $answers);
        $this->assertStringContainsString('x<sup>2</sup>', $answers);
        $this->assertStringContainsString('a &lt; b', $answers);
        $this->assertStringStartsWith('%PDF', app(ExamExport::class)->pdf($set, true));

        $file = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($file, app(ExamExport::class)->docx($set, true));
        $zip = new ZipArchive;
        $zip->open($file);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($file);
        $this->assertStringNotContainsString('$x^2$', $xml);
        $this->assertStringContainsString('<w:vertAlign w:val="superscript"/></w:rPr><w:t xml:space="preserve">2</w:t>', $xml);
    }
}
