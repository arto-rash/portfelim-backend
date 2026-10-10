<?php

namespace App\Support;

/**
 * Which language a question's `inline code` is coloured in. A snippet like
 * `num = int(input())` is too short to guess, so it borrows a language:
 *   1. the first code block in the question (prompt, passage, choices, explanation, answer);
 *   2. else the test's most common one (one vote per question that has a block);
 *   3. else none — inline code stays plain.
 *
 * The web frontend mirrors this in lib/codeLanguage.ts; payloads that leave
 * out fields the rule reads (the student's quiz has no explanation) carry the
 * answer as `code_lang`, so every screen colours alike.
 */
final class CodeLanguage
{
    /** @var array<string, ?string> one answer per field, for the run */
    private static array $cache = [];

    /**
     * Each question's language, in the order given (keys kept).
     *
     * @param  iterable<mixed>  $questions  Question models or arrays
     * @return array<array-key, ?string>
     */
    public static function forQuestions(iterable $questions): array
    {
        $own = [];
        foreach ($questions as $key => $q) {
            $own[$key] = self::ofQuestion($q);
        }

        $votes = array_count_values(array_filter($own, fn (?string $l): bool => $l !== null));
        // The most votes; on a tie, the first seen (array_count_values keeps that order).
        $test = $votes === [] ? null : array_search(max($votes), $votes, true);

        return array_map(fn (?string $l): ?string => $l ?? ($test === false ? null : $test), $own);
    }

    /** The question's own language: its first code block's, or null. */
    public static function ofQuestion(mixed $q): ?string
    {
        foreach (['prompt', 'passage', 'options', 'explanation', 'answer'] as $field) {
            foreach (self::texts(data_get($q, $field)) as $text) {
                if (($lang = self::ofField($text)) !== null) {
                    return $lang;
                }
            }
        }

        return null;
    }

    /** The language of a field's first code block that has one (named, or guessed as it is coloured). */
    public static function ofField(string $source): ?string
    {
        if (! str_contains($source, '```') && stripos($source, '<pre') === false) {
            return null;
        }
        if (array_key_exists($source, self::$cache)) {
            return self::$cache[$source];
        }

        $found = null;
        if (ExamMarkup::looksLikeHtml($source)) {
            // The editor's <pre><code class="language-python">…</code></pre>.
            preg_match_all('#<pre[^>]*>\s*(?:<code([^>]*)>)?(.*?)(?:</code>)?\s*</pre>#is', $source, $blocks, PREG_SET_ORDER);
            foreach ($blocks as $m) {
                preg_match('/language-([A-Za-z0-9_+#-]+)/', $m[1], $named);
                $found = isset($named[1])
                    ? CodeMarkup::language($named[1])
                    : CodeMarkup::guess(html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', "\n", $m[2]) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($found !== null) {
                    break;
                }
            }
        } else {
            CodeMarkup::extract(CodeMarkup::unwrap($source), $slots);
            foreach ($slots as $slot) {
                if (! $slot['block']) {
                    continue;
                }
                $found = $slot['lang'] !== null ? CodeMarkup::language($slot['lang']) : CodeMarkup::guess($slot['code']);
                if ($found !== null) {
                    break;
                }
            }
        }

        if (count(self::$cache) > 2000) {
            self::$cache = [];
        }

        return self::$cache[$source] = $found;
    }

    /** @return list<string> a field's texts: a string, a list of choices, or matching pairs */
    private static function texts(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $v) {
            if (is_string($v)) {
                $out[] = $v;
            } elseif (is_array($v)) {
                $out[] = (string) ($v['l'] ?? '');
                $out[] = (string) ($v['r'] ?? '');
            }
        }

        return $out;
    }
}
