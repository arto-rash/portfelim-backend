<?php

namespace App\Services\Textbooks;

/**
 * Reads a catalog title (e-derslik "Azərbaycan dili 6 (dövlət dili)", trims
 * '"Математика" - Riyaziyyat fənni üzrə 10-cu sinif üçün dərslik') into the
 * canonical subject key, grade, book language and the OCR languages.
 *
 * Subject names come from config('curriculum.subject_map') – the same map the
 * grounding side uses – then the sector picks the variant key:
 *   Azərbaycan dili:  "dövlət dili" / Cyrillic title     → azlang_state, else azlang
 *   Russian:          "xarici dil" / "иностранный"       → russian,
 *                     "tədris dili" / "язык обучения" /
 *                     Cyrillic "Русский язык" title      → russian_native
 *   Literature:       Cyrillic "Литература" title        → rulit (the Russian
 *                     sector's own course), else azlit
 */
class TextbookClassifier
{
    /**
     * Lowercase for matching. mb_strtolower("İ") is "i" + U+0307 (combining
     * dot above) – drop the dot, and fold the dotless ı to i so "İNFORMATİKA",
     * "Informatika" and "ınformatika" all agree.
     */
    public static function fold(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = strtr($s, ["\u{0307}" => '', 'ı' => 'i', 'ә' => 'ə', 'ё' => 'е']);

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * lang: az|ru|en|ka; skip: why the book is not for us (null = fine).
     *
     * @return array{subject_key: ?string, grade: ?int, lang: string, skip: ?string}
     */
    public static function classify(string $title): array
    {
        $t = self::fold(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        // The book's own name: trims puts it in quotes ("Математика" - Riyaziyyat…).
        $name = preg_match('/^[^"«“]*["«“]([^"»”]+)["»”]/u', $t, $m) ? $m[1] : $t;
        $lang = match (true) {
            (bool) preg_match('/\p{Georgian}/u', $name) => 'ka',
            (bool) preg_match('/\p{Cyrillic}/u', $name) => 'ru',
            default => 'az',
        };

        $key = self::subjectIn($t);
        $key = self::sectorKey($key, $t, $name, $lang);
        if ($key === 'english') {
            $lang = 'en';
        }

        $skip = match (true) {
            $key === null => 'unknown subject',
            $lang === 'ka' => 'Georgian-sector book',
            str_contains($t, 'intellekt məhdudiyyəti') => 'special-needs edition',
            default => null,
        };

        return ['subject_key' => $key, 'grade' => self::grade($t), 'lang' => $lang, 'skip' => $skip];
    }

    /** Longest subject name (whole words) found in the folded title. */
    private static function subjectIn(string $t): ?string
    {
        static $names = null;
        if ($names === null) {
            $names = [];
            foreach ((array) config('curriculum.subject_map') as $label => $key) {
                if (! str_starts_with((string) $label, 'subj_')) {
                    $names[self::fold((string) $label)] = $key;
                }
            }
            uksort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        }

        foreach ($names as $label => $key) {
            if (preg_match('/(?<!\p{L})'.preg_quote($label, '/').'(?!\p{L})/u', $t)) {
                return $key;
            }
        }

        return null;
    }

    private static function sectorKey(?string $key, string $t, string $name, string $lang): ?string
    {
        if ($key === 'azlang') {
            // "Азербайджанский язык" books are the Russian sector's state-language course.
            return str_contains($t, 'dövlət dili') || str_contains($t, 'государствен') || $lang === 'ru'
                ? 'azlang_state' : 'azlang';
        }
        if ($key === 'azlit' && $lang === 'ru') {
            return 'rulit';
        }
        if ($key === 'russian') {
            if (str_contains($t, 'xarici dil') || str_contains($t, 'иностран')) {
                return 'russian';
            }
            if (str_contains($t, 'tədris dili') || str_contains($t, 'язык обучения') || preg_match('/\p{Cyrillic}/u', $name)) {
                return 'russian_native';
            }
        }

        return $key;
    }

    private static function grade(string $t): ?int
    {
        if (preg_match('/(?<!\d)(1[01]|[1-9])\s*-\s*(?:ci|cu|cü)\s+sinif/u', $t, $m)) {
            return (int) $m[1];
        }
        // Drop part markers ("1-ci hissə", "часть 2", "II hissə") before taking the number.
        $t = (string) preg_replace('/\d+\s*-\s*(?:ci|cu|cü)\s+hissə|(?:часть|hissə)\s*\d+|\b[ivx]+\s+(?:hissə|часть)|\d+\.\d+/u', ' ', $t);

        return preg_match('/(?<!\d)(1[01]|[1-9])(?!\d)/u', $t, $m) ? (int) $m[1] : null;
    }

    /** Tesseract language pack(s) for the book. */
    public static function tesseractLang(?string $key, string $lang): string
    {
        return match (true) {
            $key === 'english' => 'eng+aze',
            $key === 'russian' => 'rus+aze',
            $lang === 'ru' => 'rus',
            $lang === 'en' => 'eng',
            default => 'aze',
        };
    }

    /** The language named to the AI OCR. */
    public static function aiLanguage(?string $key, string $lang): string
    {
        return match (true) {
            $key === 'english' => 'English (task instructions may be in Azerbaijani)',
            $key === 'russian' => 'Russian (task instructions may be in Azerbaijani)',
            $lang === 'ru' => 'Russian',
            $lang === 'en' => 'English',
            default => 'Azerbaijani',
        };
    }
}
