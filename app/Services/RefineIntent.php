<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Whether a refine instruction asks to change this test ("make question 3
 * harder") or for new variants of it ("создай второй вариант, похожий но
 * другой", "2-ci variantı da hazırla", "another version"). A new variant
 * must never rewrite the test the teacher already has.
 *
 * Words that could mean a variant send the instruction to a small structured
 * call; anything else is an edit without asking. When the model cannot be
 * reached, only a plain "variant/вариант/version" with a "new/another/2"
 * counts as a variant request.
 */
final class RefineIntent
{
    /** Stems that may ask for another copy of the test, in AZ/RU/EN. */
    private const MAYBE = '/variant|вариант|верси|version|nüsx|nusx|копи|copy|такой же|такой-же|похож|bənzər|benzer|similar|another|ещё один|еще один|başqa|basqa|yeni test|new test|второй|ikinci|second/iu';

    private const SURE_KIND = '/variant|вариант|верси|version|nüsx|nusx/iu';

    /** Words that make "variant" an answer option ("hər sualda 5 variant", "варианты ответов"). */
    private const OPTION_WORDS = '/cavab|sualda|sualın|ответ|вопрос|option|qarış|перемеш|düzgün|duzgun|правильн/iu';

    private const SURE_NEW = '/new|another|second|more|\d|ещё|еще|друг|втор|нов|yeni|başqa|basqa|ikinci|daha|bir\b/iu';

    private const RULES = <<<'TXT'
    A teacher has a finished test and typed one instruction about it. Decide what they want:
    - "edit": change THIS test – rewrite, translate, add or remove questions, change difficulty, add pictures, fix a question. Even "make it different" or "change the numbers" about this test is an edit.
    - "new_variants": keep this test as it is and make one or more NEW parallel variants (versions) of it for other students – "создай второй вариант", "ещё 2 варианта", "2-ci variantı da hazırla", "B variantı", "make another version", "one more variant, similar but different".
    Careful: in Azerbaijani and Russian "variant"/"вариант" also means an ANSWER OPTION of a question. Instructions about options are edits: "variantları qarışdır", "düzgün variantı dəyiş", "hər sualda 5 variant olsun", "cavab variantlarını artır", "добавь вариант ответа", "перемешай варианты ответов". Only a new version of the whole test is new_variants.
    For new_variants, "count" is how many NEW variants (a "second variant" or "another one" is 1; "ещё 2 варианта" is 2; "3 variant olsun" when the test is one is 2 new ones – but when unsure, 1). For edit, count is 0.
    "note": for new_variants, any extra wish for the new variants in the teacher's words ("but harder", "with pictures"), WITHOUT the request itself ("similar but different" is the request, not a wish); else "".
    TXT;

    public function __construct(private readonly OpenRouterService $ai) {}

    /**
     * @return array{kind: 'edit'|'new_variants', count: int, note: string}
     */
    public function classify(string $instruction): array
    {
        $edit = ['kind' => 'edit', 'count' => 0, 'note' => ''];
        $text = trim(preg_replace('/\s+/u', ' ', $instruction) ?? $instruction);

        if ($text === '' || preg_match(self::MAYBE, $text) !== 1) {
            return $edit;
        }

        $key = 'refine-intent:v2:'.sha1($text);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $answer = empty(config('services.openrouter.key')) ? null : $this->ai->structured(
            (string) (config('services.openrouter.interpret_model') ?: config('services.openrouter.model')),
            self::RULES,
            json_encode(['instruction' => $text], JSON_UNESCAPED_UNICODE),
            'refine_intent',
            [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['edit', 'new_variants']],
                    'count' => ['type' => 'integer'],
                    'note' => ['type' => 'string'],
                ],
                'required' => ['kind', 'count', 'note'],
            ],
            maxTokens: 200,
            timeout: 8,
        );

        $data = $answer['data'] ?? null;
        if (! is_array($data) || ! in_array($data['kind'] ?? null, ['edit', 'new_variants'], true)) {
            if ($answer !== null) {
                Log::warning('refine intent: rejected answer', ['answer' => $data]);
            }

            // No usable answer: only the plain words count, and not cached.
            return preg_match(self::SURE_KIND, $text) === 1 && preg_match(self::SURE_NEW, $text) === 1
                && preg_match(self::OPTION_WORDS, $text) !== 1
                ? ['kind' => 'new_variants', 'count' => 1, 'note' => '']
                : $edit;
        }

        $result = $data['kind'] === 'edit' ? $edit : [
            'kind' => 'new_variants',
            'count' => max(1, min(ExamRequestInterpreter::MAX_VARIANTS - 1, is_int($data['count'] ?? null) ? $data['count'] : 1)),
            'note' => mb_substr(trim((string) ($data['note'] ?? '')), 0, 500),
        ];

        Cache::put($key, $result, now()->addMinutes(10));

        return $result;
    }
}
