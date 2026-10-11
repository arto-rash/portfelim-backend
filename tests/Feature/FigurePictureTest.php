<?php

namespace Tests\Feature;

use App\Jobs\RefineExamJob;
use App\Models\User;
use App\Services\FigurePictures;
use App\Services\OpenRouterService;
use App\Support\FigureImages;
use App\Support\FigureSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pictures under questions: always our own resized copy, found by a web
 * image search (or, without its key, among openly licensed images),
 * credited, never fetched from a private address, and served without a login.
 */
class FigurePictureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.serper.key' => null]);
    }

    private function jpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
        ob_start();
        imagejpeg($im);

        return (string) ob_get_clean();
    }

    private function openverse(): array
    {
        return ['results' => [
            ['id' => 'nc', 'title' => 'Not for reuse', 'creator' => 'X', 'license' => 'by-nc', 'license_version' => '2.0', 'url' => 'https://93.184.216.34/nc.jpg', 'thumbnail' => 'https://api.openverse.org/v1/images/nc/thumb/', 'foreign_landing_url' => 'https://example.org/nc'],
            ['id' => 'ok', 'title' => 'Heart', 'creator' => 'Wapcaplet', 'license' => 'by-sa', 'license_version' => '3.0', 'url' => 'https://93.184.216.34/heart.jpg', 'thumbnail' => 'https://api.openverse.org/v1/images/ok/thumb/', 'foreign_landing_url' => 'https://commons.wikimedia.org/x'],
        ]];
    }

    /** Google Images through Serper; public IPs as hosts, so the private-address guard needs no DNS. */
    private function serper(): array
    {
        return ['images' => [
            ['title' => 'C++ classes and objects', 'imageUrl' => 'https://93.184.216.34/cpp-class.png', 'thumbnailUrl' => 'https://93.184.216.35/thumb-cpp.jpg', 'link' => 'https://www.geeksforgeeks.org/cpp-classes', 'domain' => 'www.geeksforgeeks.org'],
            ['title' => 'Local file', 'imageUrl' => 'file:///etc/passwd', 'thumbnailUrl' => 'https://93.184.216.35/x.jpg', 'link' => 'https://evil.example/x'],
            ['title' => 'Inside', 'imageUrl' => 'http://169.254.169.254/latest/meta-data.jpg', 'thumbnailUrl' => 'https://127.0.0.1/thumb.jpg', 'link' => 'https://evil.example/y', 'domain' => 'evil.example'],
        ]];
    }

    public function test_a_stored_picture_is_resized_and_named_by_its_content(): void
    {
        $stored = FigurePictures::store($this->jpeg(3200, 1600));

        $this->assertSame([1600, 800], [$stored['width'], $stored['height']]);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{40}\.jpg$/', $stored['file']);
        $this->assertNotNull(FigurePictures::bytes($stored['file']));
        $this->assertNull(FigurePictures::store('not an image'));
        $this->assertNull(FigurePictures::bytes('../../.env'));
    }

    public function test_a_teacher_uploads_a_picture_and_the_quiz_can_show_it_without_a_login(): void
    {
        $teacher = User::factory()->create();
        $file = UploadedFile::fake()->createWithContent('heart.jpg', $this->jpeg(800, 600));

        $figure = $this->actingAs($teacher, 'sanctum')->postJson('/api/figures/pictures', ['file' => $file])->assertOk()->json();
        $this->assertSame('image', $figure['kind']);

        $this->app['auth']->forgetGuards();
        $this->get('/api/public/figures/'.$figure['file'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->get('/api/public/figures/'.str_repeat('0', 40).'.jpg')->assertNotFound();
    }

    public function test_search_offers_only_reusable_licenses_and_import_fetches_only_what_was_found(): void
    {
        $teacher = User::factory()->create();
        Http::fake([
            'api.openverse.org/v1/images/*' => Http::response($this->openverse()),
            '93.184.216.34/heart.jpg' => Http::response($this->jpeg(1200, 900), 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $results = $this->actingAs($teacher, 'sanctum')->getJson('/api/figures/pictures/search?q=heart')->assertOk()->json();
        $this->assertSame(['ok'], array_column($results, 'id'));
        $this->assertSame('CC BY-SA 3.0', $results[0]['credit']['license']);

        $figure = $this->postJson('/api/figures/pictures/import', ['id' => 'ok'])->assertOk()->json();
        $this->assertSame('Wapcaplet', $figure['credit']['author']);
        $this->assertSame([1200, 900], [$figure['width'], $figure['height']]);

        // Something we never offered cannot be imported.
        $this->postJson('/api/figures/pictures/import', ['id' => 'nc'])->assertNotFound();
    }

    public function test_the_model_picks_a_picture_and_is_told_the_answer_to_avoid(): void
    {
        config(['services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        Http::fake([
            'api.openverse.org/v1/images/*' => Http::response($this->openverse()),
            '93.184.216.34/heart.jpg' => Http::response($this->jpeg(900, 900), 200, ['Content-Type' => 'image/jpeg']),
            'openrouter.example/*' => Http::response(['choices' => [['message' => ['content' => '{"index": 0}']]]]),
        ]);

        $figure = FigurePictures::find('human heart diagram', 'Ürək', app(OpenRouterService::class), 'sol mədəcik');

        $this->assertSame('image', $figure['kind']);
        $this->assertNotNull(FigureSpec::clean($figure));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'openrouter') && str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'sol mədəcik'));
    }

    public function test_nothing_suitable_means_no_picture(): void
    {
        config(['services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        Http::fake([
            'api.openverse.org/v1/images/*' => Http::response($this->openverse()),
            'openrouter.example/*' => Http::response(['choices' => [['message' => ['content' => '{"index": -1}']]]]),
        ]);

        $this->assertNull(FigurePictures::find('human heart diagram', '', app(OpenRouterService::class)));
    }

    public function test_exports_embed_the_picture_with_its_credit(): void
    {
        $stored = FigurePictures::store($this->jpeg(800, 600));
        $figure = FigureSpec::clean(['kind' => 'image'] + $stored + ['credit' => ['author' => 'NASA', 'license' => 'CC BY 2.0', 'source_url' => 'https://flickr.com/x']]);

        $html = FigureImages::html($figure);

        $this->assertStringContainsString('data:image/jpeg;base64,', $html);
        $this->assertStringContainsString('NASA · CC BY 2.0', $html);
    }

    public function test_a_registered_key_signs_searches(): void
    {
        config(['services.openverse.client_id' => 'id', 'services.openverse.client_secret' => 'sec']);
        Http::fake([
            'api.openverse.org/v1/auth_tokens/token/' => Http::response(['access_token' => 'tok', 'expires_in' => 43200]),
            'api.openverse.org/v1/images/*' => Http::response(['results' => []]),
        ]);

        FigurePictures::search('human heart');
        FigurePictures::search('volcano');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/images/') && $r->header('Authorization') === ['Bearer tok']);
        Http::assertSentCount(3);                                         // one token, two searches
    }

    public function test_a_key_openverse_refuses_leaves_searches_anonymous(): void
    {
        config(['services.openverse.client_id' => 'id', 'services.openverse.client_secret' => 'sec']);
        Http::fake(['api.openverse.org/v1/auth_tokens/token/' => Http::response(['detail' => 'unverified'], 401), 'api.openverse.org/v1/images/*' => Http::response(['results' => []])]);
        FigurePictures::search('lung');
        FigurePictures::search('kidney');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/images/') && $r->header('Authorization') === []);
        Http::assertSentCount(3);                                         // the refusal is remembered: one token request
    }

    public function test_with_a_serper_key_search_is_google_images_credited_by_site(): void
    {
        config(['services.serper.key' => 'sk']);
        $teacher = User::factory()->create();
        Http::fake(['google.serper.dev/images' => Http::response($this->serper())]);

        $results = $this->actingAs($teacher, 'sanctum')->getJson('/api/figures/pictures/search?q='.urlencode('C++ class'))->assertOk()->json();

        $this->assertCount(2, $results);                                  // the file: URL is dropped
        $this->assertStringStartsWith('g', $results[0]['id']);
        $this->assertSame('https://93.184.216.35/thumb-cpp.jpg', $results[0]['preview']);
        $this->assertSame(['author' => 'geeksforgeeks.org', 'source_url' => 'https://www.geeksforgeeks.org/cpp-classes'], $results[0]['credit']);
        Http::assertSent(fn ($r) => $r->url() === 'https://google.serper.dev/images' && $r->method() === 'POST'
            && $r->header('X-API-KEY') === ['sk'] && $r['q'] === 'C++ class' && $r['num'] === 20 && ! isset($r['gl']));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'openverse'));
    }

    public function test_azerbaijani_and_russian_queries_search_their_market(): void
    {
        config(['services.serper.key' => 'sk']);
        Http::fake(['google.serper.dev/images' => Http::response(['images' => []])]);

        FigurePictures::search('insan ürəyi');
        FigurePictures::search('сердце человека');

        Http::assertSent(fn ($r) => $r['q'] === 'insan ürəyi' && $r['gl'] === 'az' && $r['hl'] === 'az');
        Http::assertSent(fn ($r) => $r['q'] === 'сердце человека' && $r['hl'] === 'ru' && ! isset($r['gl']));
    }

    public function test_import_downloads_the_original_as_a_browser_would(): void
    {
        config(['services.serper.key' => 'sk']);
        $teacher = User::factory()->create();
        Http::fake([
            'google.serper.dev/images' => Http::response($this->serper()),
            '93.184.216.34/cpp-class.png' => Http::response($this->jpeg(1200, 900), 200, ['Content-Type' => 'application/octet-stream']),
        ]);
        $id = $this->actingAs($teacher, 'sanctum')->getJson('/api/figures/pictures/search?q=cpp')->json('0.id');

        $figure = $this->postJson('/api/figures/pictures/import', ['id' => $id])->assertOk()->json();

        $this->assertSame([1200, 900], [$figure['width'], $figure['height']]);
        $this->assertSame('geeksforgeeks.org', $figure['credit']['author']);
        $this->assertArrayNotHasKey('license', $figure['credit']);
        $this->assertNotNull(FigureSpec::clean($figure));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'cpp-class.png')
            && str_starts_with($r->header('User-Agent')[0] ?? '', 'Mozilla/5.0')
            && $r->header('Referer') === ['https://www.geeksforgeeks.org/cpp-classes']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'thumb-cpp'));
    }

    public function test_a_refused_original_falls_back_to_the_thumbnail(): void
    {
        config(['services.serper.key' => 'sk']);
        Http::fake([
            'google.serper.dev/images' => Http::response($this->serper()),
            '93.184.216.34/cpp-class.png' => Http::response('hotlinking forbidden', 403, ['Content-Type' => 'text/html']),
            '93.184.216.35/thumb-cpp.jpg' => Http::response($this->jpeg(200, 150), 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $stored = FigurePictures::import(FigurePictures::search('cpp')[0]);

        $this->assertSame([200, 150], [$stored['width'], $stored['height']]);
    }

    public function test_nothing_is_fetched_from_a_private_address(): void
    {
        config(['services.serper.key' => 'sk']);
        $teacher = User::factory()->create();
        Http::fake(['google.serper.dev/images' => Http::response($this->serper()), '*' => Http::response($this->jpeg(100, 100), 200, ['Content-Type' => 'image/jpeg'])]);
        $results = $this->actingAs($teacher, 'sanctum')->getJson('/api/figures/pictures/search?q=x')->json();

        $this->postJson('/api/figures/pictures/import', ['id' => $results[1]['id']])->assertStatus(422);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '169.254.169.254') || str_contains($r->url(), '127.0.0.1'));
        $this->assertFalse(FigurePictures::publicUrl('http://localhost/x.jpg'));
        $this->assertFalse(FigurePictures::publicUrl('http://10.0.0.5/x.jpg'));
        $this->assertFalse(FigurePictures::publicUrl('http://[::1]/x.jpg'));
        $this->assertFalse(FigurePictures::publicUrl('ftp://93.184.216.34/x.jpg'));
        $this->assertFalse(FigurePictures::publicUrl('http://user@93.184.216.34/x.jpg'));
        $this->assertTrue(FigurePictures::publicUrl('https://93.184.216.34/x.jpg'));
    }

    public function test_the_model_picks_among_web_results_when_the_key_is_set(): void
    {
        config(['services.serper.key' => 'sk', 'services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        Http::fake([
            'google.serper.dev/images' => Http::response($this->serper()),
            '93.184.216.34/cpp-class.png' => Http::response($this->jpeg(900, 600), 200, ['Content-Type' => 'image/png']),
            'openrouter.example/*' => Http::response(['choices' => [['message' => ['content' => '{"index": 0}']]]]),
        ]);

        $figure = FigurePictures::find('C++ class diagram', 'Sinif', app(OpenRouterService::class));

        $this->assertSame('image', $figure['kind']);
        $this->assertSame('geeksforgeeks.org', $figure['credit']['author']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'openrouter') && str_contains(json_encode($r->data()), 'thumb-cpp.jpg'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'openverse'));
    }

    public function test_the_tests_language_chooses_the_market(): void
    {
        config(['services.serper.key' => 'sk']);
        Http::fake(['google.serper.dev/images' => Http::response(['images' => []])]);

        FigurePictures::search('photosynthesis', 8, 'Russian');
        FigurePictures::search('fotosintez', 8, 'Azerbaijani');
        // English is worldwide, whatever the letters.
        FigurePictures::search('сердце', 8, 'English');

        Http::assertSent(fn ($r) => $r['q'] === 'photosynthesis' && $r['hl'] === 'ru' && ! isset($r['gl']));
        Http::assertSent(fn ($r) => $r['q'] === 'fotosintez' && $r['hl'] === 'az' && $r['gl'] === 'az');
        Http::assertSent(fn ($r) => $r['q'] === 'сердце' && ! isset($r['hl']) && ! isset($r['gl']));
    }

    public function test_a_russian_test_searches_in_russian_first_then_english_worldwide(): void
    {
        config(['services.serper.key' => 'sk', 'services.openrouter.key' => 'k', 'services.openrouter.model' => 'm', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        Http::fake([
            'google.serper.dev/images' => fn ($r) => Http::response(str_contains($r['q'], 'heart') ? $this->serper() : ['images' => []]),
            '93.184.216.34/cpp-class.png' => Http::response($this->jpeg(900, 600), 200, ['Content-Type' => 'image/png']),
            'openrouter.example/*' => Http::response(['choices' => [['message' => ['content' => '{"index": 0}']]]]),
        ]);

        $figure = FigurePictures::find('строение сердца человека схема | human heart diagram', 'Сердце', app(OpenRouterService::class), '', 'Russian');

        $this->assertSame('image', $figure['kind']);
        // The test's own words are what the picture is filed under.
        $this->assertSame('строение сердца человека схема', $figure['query']);
        $sent = Http::recorded(fn ($r) => str_contains($r->url(), 'serper'))->map(fn ($pair) => [$pair[0]['q'], $pair[0]['hl'] ?? null])->all();
        $this->assertSame(['строение сердца человека схема', 'ru'], $sent[0]);
        $this->assertSame(['сердца человека', 'ru'], $sent[1]);
        $this->assertSame(['human heart diagram', null], end($sent));
        // The picker ranks pictures labelled in the test's language first.
        Http::assertSent(fn ($r) => str_contains($r->url(), 'openrouter') && str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'The test is in Russian'));
    }

    public function test_a_refine_asking_for_the_picture_a_question_has_keeps_it(): void
    {
        $this->assertTrue(RefineExamJob::sameSubject('пищевод человека схема', 'пищевод человека схема | human esophagus diagram'));
        $this->assertTrue(RefineExamJob::sameSubject('схема пищеварительной системы человека', 'пищеварительная система человека схема'));
        $this->assertFalse(RefineExamJob::sameSubject('желудок человека схема', 'тонкий кишечник человека схема'));
        $this->assertFalse(RefineExamJob::sameSubject('', 'желудок'));
    }

    public function test_plainer_queries_drop_russian_and_azerbaijani_filler(): void
    {
        $this->assertSame(['строение сердца человека схема', 'сердца человека', 'сердца'], FigurePictures::queries('строение сердца человека схема'));
        $this->assertSame(['insan ürəyinin quruluşu sxemi', 'insan ürəyinin', 'insan'], FigurePictures::queries('insan ürəyinin quruluşu sxemi'));
    }
}
