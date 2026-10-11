<?php

namespace Tests\Feature;

use App\Jobs\WarmMathImages;
use App\Models\Material;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExamExport;
use App\Services\MaterialExport;
use App\Support\ExamMarkup;
use App\Support\MathImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Formulas in exports: fetched once ever, in parallel, never as remote URLs.
 */
class MathImagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.math.enabled' => true, 'services.math.render_url' => 'https://math.test/png?']);
        Storage::fake('local');
        MathImages::flushMemory();
    }

    /** A renderer-style PNG: ink in the middle of a white border, like CodeCogs. */
    private function png(): string
    {
        $im = imagecreatetruecolor(120, 60);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagefilledrectangle($im, 30, 15, 89, 44, imagecolorallocate($im, 0, 0, 0));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function fakeRenderer(): void
    {
        Http::fake(['math.test/*' => Http::response($this->png(), 200, ['Content-Type' => 'image/png'])]);
    }

    private function set(array $questions): QuestionSet
    {
        $set = QuestionSet::create([
            'user_id' => User::factory()->create()->id, 'group_id' => (string) Str::uuid(), 'variant_number' => 1,
            'title' => 'Roots', 'language' => 'Azerbaijani', 'num_mcq' => 1, 'num_open' => 0,
            'status' => 'completed', 'credits_spent' => 0,
        ]);
        foreach ($questions as $i => $q) {
            $set->questions()->create(['type' => 'mcq', 'position' => $i + 1, 'points' => 1, 'answer' => '', ...$q]);
        }

        return $set;
    }

    public function test_formulas_are_fetched_once_each_and_then_served_from_disk(): void
    {
        $this->fakeRenderer();

        MathImages::prefetch(['\sqrt{25}', 'x^3', '\sqrt{25}', '  x^3 ']);
        Http::assertSentCount(2);

        // A new process (or a new download) reads the disk, not the renderer.
        MathImages::flushMemory();
        MathImages::prefetch(['\sqrt{25}', 'x^3']);
        Http::assertSentCount(2);

        $img = MathImages::img('\sqrt{25}');
        $this->assertStringContainsString('src="data:image/png;base64,', $img);
        // 60x30 px of ink after trimming the border, shown at a third: 20 x 10 — in em for the
        // PDF (13.5 px text), and as attributes for Word, which reads nothing else.
        $this->assertStringContainsString('width="20" height="10"', $img);
        $this->assertStringContainsString('width:1.481em;height:0.741em', $img);
    }

    public function test_a_failing_formula_is_retried_once_then_shown_as_text_not_a_remote_url(): void
    {
        Http::fake(['math.test/*' => Http::response('nope', 500)]);

        MathImages::prefetch(['\frac{a}{b}']);
        Http::assertSentCount(2); // first try + one retry

        $out = MathImages::img('\frac{a}{b}');
        $this->assertStringContainsString('math-fallback', $out);
        $this->assertStringContainsString('\frac{a}{b}', $out);
        $this->assertStringNotContainsString('http', $out);

        // Given up for this process: rendering again doesn't hit the renderer.
        MathImages::img('\frac{a}{b}');
        Http::assertSentCount(2);
    }

    public function test_switched_off_it_never_calls_the_renderer(): void
    {
        config(['services.math.enabled' => false]);
        Http::fake();

        $this->assertStringContainsString('math-fallback', MathImages::img('x^2'));
        Http::assertNothingSent();
    }

    public function test_latex_is_found_in_markup_editor_html_options_and_pairs(): void
    {
        $set = $this->set([
            ['prompt' => 'Hesablayın: $\sqrt{25}$', 'options' => ['$5$', '6'], 'explanation' => '<p>Çünki <span data-latex="5^2=25" class="math-node"></span></p>'],
            ['prompt' => '<p>Uyğunlaşdırın</p>', 'type' => 'matching', 'options' => [['l' => '$\sqrt[3]{8}$', 'r' => '2']]],
        ]);

        $this->assertEqualsCanonicalizing(['\sqrt{25}', '5', '5^2=25', '\sqrt[3]{8}'], ExamExport::latexIn([$set]));
        $this->assertSame(['a^2'], ExamMarkup::latexInMarkdown("Kvadrat: \$a^2\$\n"));
    }

    public function test_an_exam_pdf_fetches_its_formulas_in_one_batch_and_the_next_download_fetches_none(): void
    {
        $this->fakeRenderer();
        $set = $this->set([
            ['prompt' => 'Hesablayın: $\sqrt{25} + \sqrt[3]{-8}$', 'options' => ['$3$', '$7$']],
            ['prompt' => 'Kub: $x^3 = 27$', 'options' => ['$3$', '$9$']],
        ]);
        $export = app(ExamExport::class);

        $test = $export->pdf($set, false);
        $this->assertStringStartsWith('%PDF', $test);
        // Five distinct formulas (\sqrt{25}+\sqrt[3]{-8}, 3, 7, x^3 = 27, 9):
        // the shared "3" is fetched once.
        Http::assertSentCount(5);

        MathImages::flushMemory();
        $export->pdf($set, true);
        $export->docx($set, true);
        Http::assertSentCount(5);
    }

    public function test_material_exports_prefetch_their_formulas_too(): void
    {
        $this->fakeRenderer();
        $material = Material::create([
            'user_id' => User::factory()->create()->id, 'title' => 'Köklər', 'kind' => 'notes',
            'language' => 'Azerbaijani', 'status' => Material::STATUS_COMPLETED, 'credits_spent' => 0,
            'content' => "# Köklər\n\n\$\\sqrt{49} = 7\$ və \$x^3\$.",
        ]);

        $this->assertStringStartsWith('%PDF', app(MaterialExport::class)->pdf($material));
        Http::assertSentCount(2);
    }

    public function test_a_grey_formula_is_stored_compact_with_the_same_pixels(): void
    {
        // Ink with many grey levels, like a renderer's antialiased edges.
        mt_srand(7);
        $im = imagecreatetruecolor(90, 40);
        for ($x = 0; $x < 90; $x++) {
            for ($y = 0; $y < 40; $y++) {
                $v = mt_rand(0, 255);
                imagesetpixel($im, $x, $y, imagecolorallocate($im, $v, $v, $v));
            }
        }
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();

        $small = MathImages::compact($png);

        $this->assertNotNull($small);
        $this->assertLessThan(strlen($png), strlen($small));
        $back = imagecreatefromstring($small);
        $this->assertFalse(imageistruecolor($back));
        foreach ([[5, 5], [20, 20], [50, 20], [70, 35]] as [$x, $y]) {
            $want = imagecolorat($im, $x, $y) & 0xFF;
            $got = imagecolorsforindex($back, imagecolorat($back, $x, $y));
            $this->assertSame([$want, $want, $want], [$got['red'], $got['green'], $got['blue']]);
        }
    }

    public function test_a_coloured_image_is_left_as_it_is(): void
    {
        $im = imagecreatetruecolor(20, 20);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagesetpixel($im, 3, 3, imagecolorallocate($im, 200, 30, 30));
        ob_start();
        imagepng($im);

        $this->assertNull(MathImages::compact((string) ob_get_clean()));
    }

    public function test_exports_embed_only_the_glyphs_they_use(): void
    {
        $this->fakeRenderer();
        $set = $this->set([['prompt' => 'Ədədin kökü: $\sqrt{25}$', 'options' => ['$5$', 'Şəkildəki çoxluq']]]);

        $pdf = app(ExamExport::class)->pdf($set, false);

        // Three whole DejaVu fonts made a one-question exam about a megabyte.
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertLessThan(200 * 1024, strlen($pdf));
    }

    public function test_saving_an_exam_queues_a_warm_up_that_fills_the_cache(): void
    {
        Queue::fake();
        $set = $this->set([['prompt' => 'Old', 'options' => ['a', 'b']]]);

        $this->actingAs($set->user, 'sanctum')->putJson("/api/question-sets/{$set->id}", ['questions' => [
            ['type' => 'mcq', 'prompt' => 'Kub kökü: $\sqrt[3]{27}$', 'options' => ['3', '9'], 'answer' => '3', 'points' => 1],
        ]])->assertOk();

        Queue::assertPushed(WarmMathImages::class, fn ($job) => $job->kind === 'set' && $job->id === $set->id);

        $this->fakeRenderer();
        (new WarmMathImages('set', $set->id))->handle();
        Http::assertSentCount(1);
        $this->assertNotEmpty(Storage::disk('local')->allFiles('math-cache'));
    }
}
