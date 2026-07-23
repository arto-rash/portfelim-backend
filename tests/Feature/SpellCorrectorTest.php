<?php

namespace Tests\Feature;

use App\Services\SpellCorrector;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SpellCorrectorTest extends TestCase
{
    public function test_normalize_collapses_whitespace_and_strips_combining_dot(): void
    {
        $s = app(SpellCorrector::class);
        $this->assertSame('Kvadrat kök', $s->normalize("  Kvadrat   kök  "));
        // "İ" lowercased elsewhere yields "i" + U+0307; the combining mark is dropped.
        $this->assertSame('istilik', $s->normalize("i\u{0307}stilik"));
    }

    public function test_correct_is_local_only_when_service_disabled(): void
    {
        config(['services.embed.url' => null]);
        Http::fake();

        $this->assertSame('Tənliklər', app(SpellCorrector::class)->correct('  Tənliklər '));
        Http::assertNothingSent();
    }

    public function test_correct_uses_sidecar_when_enabled(): void
    {
        config(['services.embed.url' => 'http://embed:8000', 'services.embed.spell' => true]);
        Http::fake(['embed:8000/spell' => Http::response(['corrected' => ['Pifaqor teoremi']], 200)]);

        $this->assertSame('Pifaqor teoremi', app(SpellCorrector::class)->correct('pifaqor teoremi'));
        Http::assertSent(fn ($r) => $r->url() === 'http://embed:8000/spell' && $r['texts'] === ['pifaqor teoremi']);
    }

    public function test_correct_falls_back_to_normalized_on_failure(): void
    {
        config(['services.embed.url' => 'http://embed:8000', 'services.embed.spell' => true]);
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->assertSame('Kvadrat kök', app(SpellCorrector::class)->correct('  Kvadrat   kök '));
    }
}
