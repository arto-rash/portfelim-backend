<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Voice input on the new-exam page. */
class TranscribeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // OpenRouter only, unless a test turns Google on.
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.transcribe_model' => 'google/gemini-2.5-flash',
            'services.gemini.key' => null,
        ]);
    }

    /** A tiny valid WAV: header plus a little silence. */
    private function wav(): UploadedFile
    {
        $pcm = str_repeat("\0", 3200);
        $header = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            .'data'.pack('V', strlen($pcm));

        return UploadedFile::fake()->createWithContent('voice.wav', $header.$pcm);
    }

    public function test_a_recording_comes_back_as_text(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => '"7-ci sinif riyaziyyat, 20 sual"']]]])]);

        $this->post('/api/transcribe', ['audio' => $this->wav()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertExactJson(['text' => '7-ci sinif riyaziyyat, 20 sual']);

        Http::assertSent(function (ClientRequest $r) {
            $part = $r['messages'][1]['content'][0] ?? [];

            return $r['model'] === 'google/gemini-2.5-flash'
                && ($part['type'] ?? null) === 'input_audio'
                && $part['input_audio']['format'] === 'wav'
                && str_starts_with(base64_decode($part['input_audio']['data']), 'RIFF');
        });
    }

    public function test_live_previews_use_the_faster_model(): void
    {
        config(['services.openrouter.transcribe_live_model' => 'google/gemini-2.5-flash-lite']);
        Sanctum::actingAs(User::factory()->create());
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => '7-ci sinif']]]])]);

        $this->post('/api/transcribe', ['audio' => $this->wav(), 'live' => '1'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertExactJson(['text' => '7-ci sinif']);

        Http::assertSent(fn (ClientRequest $r) => $r['model'] === 'google/gemini-2.5-flash-lite');
    }

    public function test_google_is_asked_first_when_its_key_is_set(): void
    {
        config(['services.gemini.key' => 'g-key', 'services.gemini.transcribe_model' => 'gemini-3.1-flash-lite']);
        Sanctum::actingAs(User::factory()->create());
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['choices' => [['message' => ['content' => '8 класс, физика']]]]),
            'openrouter.ai/*' => Http::response('should not be asked', 500),
        ]);

        $this->post('/api/transcribe', ['audio' => $this->wav()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertExactJson(['text' => '8 класс, физика']);

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'generativelanguage.googleapis.com')
            && $r['model'] === 'gemini-3.1-flash-lite' && $r->header('Authorization')[0] === 'Bearer g-key');
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'openrouter.ai'));
    }

    public function test_openrouter_takes_over_when_google_fails(): void
    {
        config(['services.gemini.key' => 'g-key']);
        Sanctum::actingAs(User::factory()->create());
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 429]], 429),
            'openrouter.ai/*' => Http::response(['choices' => [['message' => ['content' => '20 sual']]]]),
        ]);

        $this->post('/api/transcribe', ['audio' => $this->wav()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertExactJson(['text' => '20 sual']);

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'openrouter.ai') && $r['model'] === 'google/gemini-2.5-flash');
    }

    public function test_anything_but_a_wav_is_refused_without_calling_the_model(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake();

        $this->post('/api/transcribe', ['audio' => UploadedFile::fake()->createWithContent('x.wav', 'not audio')], ['Accept' => 'application/json'])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_a_model_outage_says_so(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake(['*/chat/completions' => Http::response('down', 502)]);

        $this->post('/api/transcribe', ['audio' => $this->wav()], ['Accept' => 'application/json'])->assertStatus(503);
    }

    public function test_signed_out_visitors_cannot_use_it(): void
    {
        $this->post('/api/transcribe', ['audio' => $this->wav()], ['Accept' => 'application/json'])->assertUnauthorized();
    }
}
