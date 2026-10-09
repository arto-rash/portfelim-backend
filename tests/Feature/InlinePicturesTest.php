<?php

namespace Tests\Feature;

use App\Jobs\RefineExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\FigurePictures;
use App\Services\OpenRouterService;
use App\Support\ExamMarkup;
use App\Support\InlinePictures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InlinePicturesTest extends TestCase
{
    use RefreshDatabase;

    private function stored(int $w = 400, int $h = 200): string
    {
        Storage::fake('local');
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);

        return FigurePictures::store((string) ob_get_clean())['file'];
    }

    public function test_exports_embed_our_pictures_and_drop_every_other_image(): void
    {
        $file = $this->stored(400, 200);
        $html = '<p>Şəkildəki <img data-picture="'.$file.'" width="200" src="https://evil.example/x.png" onerror="alert(1)"> fiqur.</p>'
            .'<p><img src="https://evil.example/track.gif"><img data-picture="../../etc/passwd" width="99"></p>';

        $out = ExamMarkup::render($html);

        $this->assertSame(1, substr_count($out, '<img'));
        $this->assertStringContainsString('src="data:image/', $out);
        $this->assertStringContainsString('width="200" height="100"', $out);   // the teacher's width, in proportion
        $this->assertStringNotContainsString('evil.example', $out);
        $this->assertStringNotContainsString('onerror', $out);
        $this->assertStringNotContainsString('passwd', $out);
    }

    public function test_a_picture_marker_in_markup_is_embedded_and_a_forged_one_stays_text(): void
    {
        $file = $this->stored(300, 300);

        $out = ExamMarkup::render('Şəkil: [[pic:'.$file.'|500]] və $x^2$. [[pic:../a.jpg|10]]');

        $this->assertSame(1, substr_count($out, 'src="data:image/png;base64,'), 'one embedded picture');
        $this->assertStringContainsString('width="300"', $out);                // never wider than the picture itself
        $this->assertStringContainsString('[[pic:../a.jpg|10]]', $out);
    }

    public function test_markers_come_back_as_pictures_once_and_none_is_ever_lost(): void
    {
        $a = str_repeat('a', 40).'.jpg';
        $b = str_repeat('b', 40).'.png';
        $text = InlinePictures::aside('<p>Bax <img data-picture="'.$a.'" width="160"> və [[pic:'.$b.'|300]].</p>', $pics);

        $this->assertSame('<p>Bax [[picture 1]] və [[picture 2]].</p>', $text);
        $this->assertSame([1 => ['file' => $a, 'width' => 160], 2 => ['file' => $b, 'width' => 300]], $pics);

        // Kept, repeated, invented: back once each; the invented one is gone.
        $back = InlinePictures::back('<p>Look [[picture 1]] [[picture 1]] [[picture 2]] [[picture 7]]</p>', $pics);
        $this->assertSame(1, substr_count($back, $a));
        $this->assertSame(1, substr_count($back, $b));
        $this->assertStringNotContainsString('[[picture', $back);

        // Left out by the model: back at the end, in the form the text is in (markup here).
        $markup = InlinePictures::back('Yeni mətn, şəkilsiz.', $pics);
        $this->assertSame("Yeni mətn, şəkilsiz.\n[[pic:{$a}|160]]\n[[pic:{$b}|300]]", $markup);

        $this->assertSame('Bax [picture] və [picture].', InlinePictures::describe('Bax <img data-picture="'.$a.'" width="1"> və [[pic:'.$b.'|2]].'));
    }

    public function test_a_refine_never_shows_the_model_a_picture_and_keeps_it(): void
    {
        config(['services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        $file = $this->stored();
        $teacher = User::factory()->create();
        $set = QuestionSet::create(['user_id' => $teacher->id, 'title' => 'T', 'language' => 'Azerbaijani', 'num_mcq' => 0, 'num_open' => 2, 'status' => 'processing', 'credits_spent' => 0]);
        foreach ([1, 2] as $n) {
            $set->questions()->create(['type' => 'open', 'position' => $n, 'prompt' => "<p>Sual {$n}: <img data-picture=\"{$file}\" width=\"160\"> nədir?</p>", 'options' => [], 'answer' => 'x', 'points' => 1]);
        }
        $q = fn (string $prompt) => ['type' => 'open', 'prompt' => $prompt, 'passage' => '', 'options' => [], 'pairs' => [], 'answer' => 'x', 'accept' => [], 'explanation' => '', 'bloom' => 'remember', 'difficulty' => 'easy', 'skill' => 's', 'points' => 1];
        // The first rewrite keeps its marker; the second drops it.
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'questions' => [
            $q('Birinci sual: [[picture 1]] nədir? Aydın yazın.'),
            $q('İkinci sual, yenidən yazılmış.'),
        ]])]]]])]);

        (new RefineExamJob($set->id, 'Sualları daha aydın yaz.'))->handle(app(OpenRouterService::class));

        Http::assertSent(fn ($r) => str_contains(json_encode($r->data()), '[[picture 1]]') && ! str_contains(json_encode($r->data()), $file));
        [$first, $second] = $set->fresh()->questions->sortBy('position')->values()->all();
        $this->assertSame("Birinci sual: [[pic:{$file}|160]] nədir? Aydın yazın.", $first->prompt);
        $this->assertStringEndsWith("[[pic:{$file}|160]]", $second->prompt);
    }

    public function test_exported_pictures_stand_on_their_own_lines_without_extra_blank_lines(): void
    {
        $file = $this->stored(200, 100);

        $out = ExamMarkup::render("Birinci sətir.\n\nİkinci sətir [[pic:{$file}|100]]\n[[pic:{$file}|100]]");

        $this->assertStringContainsString('Birinci sətir.<br />'."\n".'<br />'."\n".'İkinci sətir', $out);   // the teacher's blank line stays
        $this->assertSame(2, substr_count($out, '<img'));
        $this->assertDoesNotMatchRegularExpression('#(<br\s*/?>\s*){2,}<br /><img#', $out);
        $this->assertStringEndsWith('/>', trim($out));                                       // no break after the closing picture
    }

    public function test_a_refine_reply_cut_off_mid_way_is_asked_for_once_more(): void
    {
        config(['services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        $q = ['type' => 'open', 'prompt' => 'Sual?', 'passage' => '', 'options' => [], 'pairs' => [], 'answer' => 'x', 'accept' => [], 'explanation' => '', 'bloom' => 'remember', 'difficulty' => 'easy', 'skill' => 's', 'points' => 1];
        Http::fakeSequence()
            ->push(['choices' => [['message' => ['content' => '{"language": "Azerbaijani", "questions": [{"type": "open", "prompt":'], 'finish_reason' => 'error']]])
            ->push(['choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'questions' => [$q]])]]]]);

        $out = app(OpenRouterService::class)->refineQuestions([$q], 'Aydın yaz.');

        $this->assertSame('Sual?', $out['questions'][0]['prompt']);
        Http::assertSentCount(2);
    }
}
