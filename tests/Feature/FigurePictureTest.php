<?php

namespace Tests\Feature;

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
 * Pictures under questions: always our own resized copy, found only among
 * openly-licensed images, credited, and served without a login.
 */
class FigurePictureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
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
            ['id' => 'nc', 'title' => 'Not for reuse', 'creator' => 'X', 'license' => 'by-nc', 'license_version' => '2.0', 'url' => 'https://img.example/nc.jpg', 'thumbnail' => 'https://api.openverse.org/v1/images/nc/thumb/', 'foreign_landing_url' => 'https://example.org/nc'],
            ['id' => 'ok', 'title' => 'Heart', 'creator' => 'Wapcaplet', 'license' => 'by-sa', 'license_version' => '3.0', 'url' => 'https://img.example/heart.jpg', 'thumbnail' => 'https://api.openverse.org/v1/images/ok/thumb/', 'foreign_landing_url' => 'https://commons.wikimedia.org/x'],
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
            'img.example/heart.jpg' => Http::response($this->jpeg(1200, 900), 200, ['Content-Type' => 'image/jpeg']),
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
            'img.example/heart.jpg' => Http::response($this->jpeg(900, 900), 200, ['Content-Type' => 'image/jpeg']),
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
}
