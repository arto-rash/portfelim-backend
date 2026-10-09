<?php

namespace App\Support;

/**
 * Text reduced for searching: lower case, Azerbaijani and Turkish letters as
 * their Latin bases (ə→e, ı→i, ş→s, ç→c, ğ→g, ö→o, ü→u), Russian ё as е,
 * formula and markup signs gone, spaces collapsed — so "esas" finds "əsas"
 * and "x^2" finds "$x^2$".
 */
final class SearchText
{
    public static function fold(?string $text): string
    {
        $s = mb_strtolower((string) $text);
        $s = strtr($s, ['ə' => 'e', 'ı' => 'i', 'ş' => 's', 'ç' => 'c', 'ğ' => 'g', 'ö' => 'o', 'ü' => 'u', 'i̇' => 'i', 'ё' => 'е']);
        $s = str_replace(['$', '\\(', '\\)', '**', '`', '\\'], ' ', $s);

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** A question's searchable text: what it asks, its choices, its answer. */
    public static function forQuestion(?string $prompt, mixed $options, ?string $answer): string
    {
        $parts = [$prompt, $answer];
        foreach (is_array($options) ? $options : [] as $o) {
            $parts[] = is_array($o) ? implode(' ', array_filter($o, 'is_string')) : (is_string($o) ? $o : '');
        }

        return mb_substr(self::fold(implode(' ', array_filter($parts))), 0, 4000);
    }
}
