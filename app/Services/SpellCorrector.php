<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Normalizer;
use Throwable;

/**
 * Cleans up a teacher's typed topic before it's used for curriculum/exemplar
 * retrieval. Two layers, both best-effort:
 *   1. normalize() — always-on, dependency-free: Unicode NFC, whitespace, and the
 *      Azerbaijani dotted-İ combining-mark quirk.
 *   2. correct() — adds SymSpell Azerbaijani spelling/diacritic correction via the
 *      sidecar when configured; silently keeps the normalized text if it's down.
 * Applied only to short retrieval queries, never to stored text or bulk corpus.
 */
class SpellCorrector
{
    public function remoteEnabled(): bool
    {
        return (bool) config('services.embed.url') && (bool) config('services.embed.spell', true);
    }

    /** Safe, deterministic normalization that never needs the network. */
    public function normalize(string $text): string
    {
        if (class_exists(Normalizer::class)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
        }
        // Azerbaijani "İ" lowercases to "i" + U+0307 (combining dot) — drop the
        // stray combining mark so it doesn't leak into matching.
        $text = str_replace("\u{0307}", '', $text);
        // Collapse whitespace.
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text;
    }

    /** Normalize, then spell-correct via the sidecar when available. */
    public function correct(string $text): string
    {
        $normalized = $this->normalize($text);
        if ($normalized === '' || ! $this->remoteEnabled()) {
            return $normalized;
        }

        try {
            $url = rtrim((string) config('services.embed.url'), '/').'/spell';
            $response = Http::timeout((int) config('services.embed.timeout', 30))
                ->acceptJson()
                ->post($url, ['texts' => [$normalized]]);

            if ($response->successful()) {
                $corrected = $response->json('corrected.0');
                if (is_string($corrected) && trim($corrected) !== '') {
                    return trim($corrected);
                }
            }
        } catch (Throwable) {
            // Sidecar down — fall through to the normalized text.
        }

        return $normalized;
    }
}
