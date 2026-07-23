<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for the LocRet-small embedding sidecar (deploy/embed). Turns text
 * into 384-dim unit vectors for pgvector cosine search. Disabled (enabled()
 * false) when no URL is configured, so callers transparently fall back to the
 * lexical matcher.
 */
class Embedder
{
    public function enabled(): bool
    {
        return (bool) config('services.embed.url');
    }

    /**
     * @param  array<int, string>  $texts
     * @param  string  $kind  "query" (short topic) | "document" (chapter text)
     * @return array<int, array<int, float>>  one vector per input, in order
     */
    public function embed(array $texts, string $kind = 'query'): array
    {
        if ($texts === []) {
            return [];
        }
        if (! $this->enabled()) {
            throw new RuntimeException('Embedding service is not configured (EMBED_URL).');
        }

        $url = rtrim((string) config('services.embed.url'), '/').'/embed';

        $response = Http::timeout((int) config('services.embed.timeout', 30))
            ->acceptJson()
            ->post($url, ['texts' => array_values($texts), 'kind' => $kind]);

        if ($response->failed()) {
            throw new RuntimeException('Embedding request failed: HTTP '.$response->status());
        }

        $embeddings = $response->json('embeddings');
        if (! is_array($embeddings)) {
            throw new RuntimeException('Embedding service returned an unexpected response.');
        }

        return $embeddings;
    }

    /** @return array<int, float> */
    public function embedOne(string $text, string $kind = 'query'): array
    {
        return $this->embed([$text], $kind)[0] ?? [];
    }

    /**
     * Format a vector as a pgvector literal: [0.1,0.2,…]. Trailing zeros trimmed
     * to keep the bound parameter compact.
     *
     * @param  array<int, float>  $vector
     */
    public static function toVectorLiteral(array $vector): string
    {
        $parts = array_map(
            fn ($f) => rtrim(rtrim(sprintf('%.7f', (float) $f), '0'), '.'),
            $vector,
        );

        return '['.implode(',', $parts).']';
    }
}
