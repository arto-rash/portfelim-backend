<?php

namespace Tests\Feature;

use App\Services\Embedder;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmbedderTest extends TestCase
{
    public function test_disabled_without_url(): void
    {
        config(['services.embed.url' => null]);
        $this->assertFalse(app(Embedder::class)->enabled());
    }

    public function test_embeds_texts_via_sidecar(): void
    {
        config(['services.embed.url' => 'http://embed:8000']);
        Http::fake([
            'embed:8000/embed' => Http::response(['embeddings' => [[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]]], 200),
        ]);

        $embedder = app(Embedder::class);
        $this->assertTrue($embedder->enabled());

        $vectors = $embedder->embed(['salam', 'dünya'], 'document');
        $this->assertCount(2, $vectors);
        $this->assertSame([0.1, 0.2, 0.3], $vectors[0]);

        Http::assertSent(fn ($request) => $request->url() === 'http://embed:8000/embed'
            && $request['kind'] === 'document'
            && $request['texts'] === ['salam', 'dünya']);
    }

    public function test_embed_one_returns_first_vector(): void
    {
        config(['services.embed.url' => 'http://embed:8000']);
        Http::fake(['*' => Http::response(['embeddings' => [[1.5, 2.5]]], 200)]);

        $this->assertSame([1.5, 2.5], app(Embedder::class)->embedOne('sürət'));
    }

    public function test_vector_literal_formatting(): void
    {
        $this->assertSame('[0.1,0.25,1]', Embedder::toVectorLiteral([0.1, 0.25, 1.0]));
        $this->assertSame('[0,-0.5]', Embedder::toVectorLiteral([0.0, -0.5]));
    }

    public function test_throws_when_service_fails(): void
    {
        config(['services.embed.url' => 'http://embed:8000']);
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->expectExceptionMessage('Embedding request failed');
        app(Embedder::class)->embed(['x']);
    }
}
