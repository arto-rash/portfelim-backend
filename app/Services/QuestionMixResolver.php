<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads a teacher's instructions into the exam's question-type mix.
 *
 * The form proposes a mix (automatic, or edited by hand), but teachers say
 * what they want in words — "Ümumi 25 sual: 15 qapalı, 6 açıq, 4 ətraflı;
 * boşluğu doldur olmasın", "bütün suallar test olsun" — and the words win.
 * One small structured call turns them into per-type counts, once per exam,
 * so every variant gets the same mix.
 *
 * Nothing here can break a generation: no API key, a timeout, a refusal,
 * malformed JSON or numbers out of bounds all keep the form's mix, and the
 * reason is logged.
 */
final class QuestionMixResolver
{
    /** How each type is named in teachers' own words, for the model to map. */
    public const TYPE_GUIDE = <<<'TXT'
    - mcq: multiple choice, one correct option among several. Called "test", "qapalı sual", "çoxseçimli", "variantlı sual", "test sualı" (az); "тестовые", "закрытые", "с вариантами ответа" (ru); "multiple choice", "closed", "MCQ" (en).
    - open: written answer — short open answers AND extended/long ones (problems with full solutions, essays). Called "açıq", "açıq tipli", "ətraflı", "ətraflı cavablı", "yazılı", "məsələ" (az); "открытые", "развёрнутые", "с развёрнутым ответом" (ru); "open", "open-ended", "extended response", "essay" (en).
    - true_false: true/false statements. "doğru/yanlış", "doğru-səhv" (az); "верно/неверно", "да/нет" (ru); "true/false" (en).
    - fill_blank: fill in the missing word. "boşluğu doldur", "boşluq doldurma", "boşluqlu", "buraxılmış sözü yazın" (az); "заполните пропуск" (ru); "fill in the blank" (en).
    - matching: match items of two columns. "uyğunlaşdırma", "uyğunluq" (az); "на соответствие" (ru); "matching" (en).
    - ordering: put items in order. "sıralama", "ardıcıllıq", "düzgün ardıcıllıqla düzün" (az); "на упорядочение", "последовательность" (ru); "ordering", "sequence" (en).
    TXT;

    private const RULES = <<<'TXT'
    You read a teacher's instructions for an exam and decide how many questions of each type it should have.

    Question types:
    {types}

    Rules:
    1. "overrides" is true ONLY if the instructions say how many questions there should be (in total or of some type), or which types to use, avoid or use only. Instructions about topics, difficulty, style or language alone do not override: then return overrides=false and the requested counts unchanged.
    2. A stated number for a type is used exactly. A type the instructions exclude ("olmasın", "не надо", "no ...") gets 0. If they say to use only some types ("bütün suallar test olsun", "only multiple choice"), every other type gets 0.
    3. Short open and extended ("ətraflı", "развёрнутые") questions are both "open": add them up.
    4. If a total is stated, the counts must add up to it. If stated type numbers fall short of the stated total, give the remainder to types that are neither stated nor excluded, in proportion to the requested counts; if none are left, to the stated types in proportion to their numbers.
    5. If no total is stated but type numbers are, the total is their sum. If only a total is stated, scale the requested counts to it, keeping their proportions, without using excluded types.
    6. Never more than {max} questions in total, never a negative number.
    7. "reason": one short English sentence on what you understood.

    Examples (requested total 12 = mcq 4, true_false 2, fill_blank 2, matching 1, ordering 1, open 2):
    - "Ümumi 25 sual olacaq. 15 qapalı, 6 açıq, 4 ətraflı sual olsun. Boşluğu doldur kimi suallar olmasın. Uyğunlaşdırma olmasın. Sıralama olmasın." → overrides=true, mcq 15, open 10, all others 0.
    - "Bütün suallar 4 variantlı test sualı olsun." → overrides=true, mcq 12, all others 0.
    - "Suallar kvadrat tənliklər mövzusundan olsun, çətin olsun." → overrides=false, the requested counts.
    - "20 sual olsun, doğru/yanlış olmasın." → overrides=true, the requested mix without true_false scaled to 20.
    TXT;

    /**
     * The mix to generate: the instructions' own when they set one, else the
     * requested one, unchanged.
     *
     * @param  array<string, int>  $requested  type => count, the form's mix
     * @return array{counts: array<string, int>, source: 'instructions'|'form', reason: ?string}
     */
    public function resolve(?string $instructions, array $requested, int $max): array
    {
        $keep = ['counts' => $requested, 'source' => 'form', 'reason' => null];
        $instructions = trim((string) $instructions);
        $apiKey = config('services.openrouter.key');

        if ($instructions === '' || empty($apiKey)) {
            return $keep;
        }

        $proposed = $this->ask($instructions, $requested, $max, (string) $apiKey);
        if ($proposed === null) {
            return $keep;
        }

        $counts = $this->validated($proposed, $max);
        if ($counts === null) {
            Log::warning('question mix: rejected the model\'s counts', ['proposed' => $proposed]);

            return $keep;
        }

        if (! ($proposed['overrides'] ?? false) || $counts === array_filter($requested)) {
            return $keep;
        }

        return ['counts' => $counts, 'source' => 'instructions', 'reason' => (string) ($proposed['reason'] ?? '')];
    }

    /** @return array<string, mixed>|null the model's answer, or null on any failure */
    private function ask(string $instructions, array $requested, int $max, string $apiKey): ?array
    {
        $types = Question::TYPES;
        $system = strtr(self::RULES, ['{types}' => self::TYPE_GUIDE, '{max}' => (string) $max]);
        $user = json_encode([
            'instructions' => $instructions,
            'requested_total' => array_sum($requested),
            'requested_counts' => array_merge(array_fill_keys($types, 0), $requested),
        ], JSON_UNESCAPED_UNICODE);

        $payload = [
            'model' => config('services.openrouter.model'),
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'question_mix',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'overrides' => ['type' => 'boolean'],
                            'counts' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => array_fill_keys($types, ['type' => 'integer']),
                                'required' => $types,
                            ],
                            'reason' => ['type' => 'string'],
                        ],
                        'required' => ['overrides', 'counts', 'reason'],
                    ],
                ],
            ],
            'temperature' => 0,
            'max_tokens' => 800,
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])->connectTimeout(5)->timeout(20)->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException $e) {
            Log::warning('question mix: no answer', ['error' => $e->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('question mix: request failed', ['status' => $response->status()]);

            return null;
        }

        try {
            $text = trim((string) $response->json('choices.0.message.content'));
            $text = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);
            $parsed = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            Log::warning('question mix: unreadable answer');

            return null;
        }

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * Counts that are safe to generate, or null. Known types only, whole
     * numbers from 0 to $max, a total from 1 to $max — anything else is a
     * misreading, and the form's mix stands.
     *
     * @return array<string, int>|null type => count, zeros dropped
     */
    private function validated(array $proposed, int $max): ?array
    {
        $raw = $proposed['counts'] ?? null;
        if (! is_array($raw) || array_diff(array_keys($raw), Question::TYPES) !== []) {
            return null;
        }

        $counts = [];
        foreach (Question::TYPES as $type) {
            $n = $raw[$type] ?? 0;
            if (! is_int($n) || $n < 0 || $n > $max) {
                return null;
            }
            if ($n > 0) {
                $counts[$type] = $n;
            }
        }

        $total = array_sum($counts);

        return $total >= 1 && $total <= $max ? $counts : null;
    }
}
