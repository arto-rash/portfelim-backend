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
You transcribe a teacher's short voice note.
Write down exactly what is said, in the language it is spoken: Azerbaijani (Latin alphabet, with ə ğ ı ö ü ş ç), Russian or English, or a mix.
Write numbers as digits.
Fix nothing, add nothing, translate nothing, and do not answer the request.
The recording may be a short piece of a longer note and may end mid-word: write only the words actually heard, never guess what comes before or after.
If the audio is too short or unclear to make out, output nothing.
Output only the transcript as plain text, with no quotes or labels. If nothing is said, output nothing.
TXT;

    /**
     * The transcript, '' for silence, or null when no model could be reached.
     * $live: a preview while the teacher is still talking (shorter wait).
     *
     * Google's own API first (our quota, paid from the Google credit), then
     * OpenRouter with the same model family if Google is missing or fails.
     */
    public function transcribe(string $wav, bool $live = false): ?string
    {
        $messages = [
            ['role' => 'system', 'content' => self::SYSTEM],
            // Audio only: with a text line next to it, near-silent clips came
            // back as that line ("Transcribe this voice note") read aloud.
            ['role' => 'user', 'content' => [
                ['type' => 'input_audio', 'input_audio' => ['data' => base64_encode($wav), 'format' => 'wav']],
            ]],
        ];
        $base = ['messages' => $messages, 'temperature' => 0, 'max_tokens' => 800];

        $routes = [];
        if ($key = config('services.gemini.key')) {
            $routes[] = [
                'via' => 'google',
                'url' => rtrim((string) config('services.gemini.base_url'), '/').'/chat/completions',
                'headers' => ['Authorization' => 'Bearer '.$key],
                // No thinking: a transcript needs none, and it only adds wait.
                'payload' => $base + ['model' => config('services.gemini.transcribe_model'), 'reasoning_effort' => 'none'],
            ];
        }
        if ($key = config('services.openrouter.key')) {
            $routes[] = [
                'via' => 'openrouter',
                'url' => rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions',
                'headers' => [
                    'Authorization' => 'Bearer '.$key,
                    'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                    'X-Title' => (string) config('services.openrouter.app_name'),
                ],
                'payload' => $base + [
                    'model' => config($live ? 'services.openrouter.transcribe_live_model' : 'services.openrouter.transcribe_model'),
                    'usage' => ['include' => true], // the price, for the log line
                ],
            ];
        }

        foreach ($routes as $route) {
            $text = $this->ask($route, $wav, $live);
            if ($text !== null) {
                return $text;
            }
        }

        // Each route's own failure is a warning (one of them may still answer);
        // production logs errors only, so the teacher-facing failure is one.
        Log::error('speech-to-text: no route answered', ['routes' => array_column($routes, 'via'), 'live' => $live]);

        return null;
    }

    /** @param  array{via: string, url: string, headers: array<string, string>, payload: array<string, mixed>}  $route */
    private function ask(array $route, string $wav, bool $live): ?string
    {
        $started = microtime(true);
        try {
            $response = Http::withHeaders($route['headers'])
                ->connectTimeout(4)->timeout($live ? 10 : 30)->acceptJson()
                ->post($route['url'], $route['payload']);
        } catch (ConnectionException $e) {
            Log::warning('speech-to-text: no answer', ['via' => $route['via'], 'seconds' => round(microtime(true) - $started, 1), 'error' => $e->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('speech-to-text: request failed', ['via' => $route['via'], 'status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

            return null;
        }

        $text = trim((string) $response->json('choices.0.message.content'));
        Log::info('speech-to-text', [
            'via' => $route['via'],
            'model' => $route['payload']['model'],
            'live' => $live,
            'audio_seconds' => round(max(0, strlen($wav) - 44) / 32000, 1),
            'seconds' => round(microtime(true) - $started, 2),
            'usd' => $response->json('usage.cost'),
            'tokens' => $response->json('usage.total_tokens'),
        ]);

        // Models sometimes wrap the answer in quotes despite being told not to.
        return trim($text, " \t\n\r\"'«»“”");
    }
}
