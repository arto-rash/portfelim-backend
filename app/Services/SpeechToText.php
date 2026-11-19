<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A teacher's spoken request, written down.
 *
 * Done on the server, not with the browser's own speech recognition: Safari
 * on iPhones has no Azerbaijani, and Chrome's sends the audio to Google with
 * no say over the result. The phone records a short 16 kHz mono WAV and the
 * same model family that reads the sentence afterwards writes it down.
 */
class SpeechToText
{
    private const SYSTEM = <<<'TXT'
You transcribe a teacher's short voice note for a school test generator.
Write down exactly what is said, in the language it is spoken: Azerbaijani (Latin alphabet, with ə ğ ı ö ü ş ç), Russian or English, or a mix.
Write numbers as digits ("20 sual", "10 qapalı", "7-ci sinif").
Fix nothing, add nothing, translate nothing, and do not answer the request.
Output only the transcript as plain text, with no quotes or labels. If nothing is said, output nothing.
TXT;

    /** The transcript, '' for silence, or null when the model could not be reached. */
    public function transcribe(string $wav): ?string
    {
        $apiKey = config('services.openrouter.key');
        if (empty($apiKey)) {
            return null;
        }

        $payload = [
            'model' => config('services.openrouter.transcribe_model'),
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEM],
                ['role' => 'user', 'content' => [
                    ['type' => 'input_audio', 'input_audio' => ['data' => base64_encode($wav), 'format' => 'wav']],
                    ['type' => 'text', 'text' => 'Transcribe this voice note.'],
                ]],
            ],
            'temperature' => 0,
            'max_tokens' => 800,
        ];

        $started = microtime(true);
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(4)->timeout(30)->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException $e) {
            Log::error('speech-to-text: no answer', ['seconds' => round(microtime(true) - $started, 1), 'error' => $e->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            Log::error('speech-to-text: request failed', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

            return null;
        }

        $text = trim((string) $response->json('choices.0.message.content'));

        // Models sometimes wrap the answer in quotes despite being told not to.
        return trim($text, " \t\n\r\"'«»“”");
    }
}
