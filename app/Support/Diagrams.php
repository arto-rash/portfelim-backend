<?php

namespace App\Support;

use App\Services\ExamRequestInterpreter;

/**
 * The diagram library's catalogue (exported from the frontend's
 * lib/figures/diagrams.ts to resources/data/diagrams.json): the drawings,
 * their parts and what each part is called in az/ru/en.
 */
final class Diagrams
{
    /** @var array<string, array{subject: string, title: array<string, string>, parts: array<string, array{names: array<string, string>, also: list<string>}>}>|null */
    private static ?array $all = null;

    /** @return array<string, array{subject: string, title: array<string, string>, parts: array<string, array{names: array<string, string>, also: list<string>}>}> */
    public static function all(): array
    {
        return self::$all ??= json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/data/diagrams.json'), true) ?: [];
    }

    /** @return array{subject: string, title: array<string, string>, parts: array<string, array{names: array<string, string>, also: list<string>}>}|null */
    public static function get(mixed $id): ?array
    {
        return is_string($id) ? (self::all()[$id] ?? null) : null;
    }

    /** A part's name in a language (az when it has none). */
    public static function partName(string $id, string $part, string $lang = 'az'): ?string
    {
        $names = self::get($id)['parts'][$part]['names'] ?? null;

        return $names === null ? null : ($names[$lang] ?? $names['az']);
    }

    /**
     * The pairs of a matching question on a diagram: each number on the
     * figure with its part's name ("1" → "Aorta"), in number order; empty when
     * the figure is no diagram or numbers fewer than two parts.
     *
     * @param  array<string, mixed>|null  $figure
     * @return list<array{l: string, r: string}>
     */
    public static function pairs(?array $figure, string $lang = 'az'): array
    {
        if (($figure['kind'] ?? null) !== 'diagram' || self::get($figure['id'] ?? null) === null) {
            return [];
        }
        $lang = in_array($figure['lang'] ?? null, ['ru', 'en'], true) ? $figure['lang'] : $lang;
        $numbered = $figure['numbered'] ?? [];
        usort($numbered, fn ($a, $b) => ($a['n'] ?? 0) <=> ($b['n'] ?? 0));
        $pairs = [];
        foreach ($numbered as $x) {
            $name = self::partName($figure['id'], (string) ($x['part'] ?? ''), $lang);
            if ($name !== null) {
                $pairs[] = ['l' => (string) $x['n'], 'r' => $name];
            }
        }

        return count($pairs) >= 2 ? $pairs : [];
    }

    /** @var list<string>|null */
    private static ?array $words = null;

    /** Words that name no structure on their own (folded az, ru, en). */
    private const GENERIC = '/^(esas|kicik|boyuk|birinci|ikinci|xarici|daxili|yuxari|asagi|hisse|hissesi|sistem|quruluş|qurulus|sahesi|maddesi|toxuma|toxumasi|главн|малая|малый|больш|наруж|внутрен|верхн|нижн|перв|втор|част|систем|строен|ткань|main|small|large|outer|inner|upper|lower|first|second|system|structure|tissue|layer)/u';

    /**
     * Whether a (folded) text names a structure some library diagram shows: a
     * diagram's title or a part's name, in any of its languages ("ürəyin
     * sağ mədəciyi", "хлоропласт", "the ovary"). Names are matched from their
     * first letters, so case endings still count.
     */
    public static function mentionedIn(string $folded, bool $lab = false): bool
    {
        if (self::$words === null) {
            $words = [];
            foreach (self::all() as $d) {
                if (($d['subject'] === 'lab') !== $lab) {
                    continue;
                }
                $names = array_merge(array_values($d['title']), ...array_map(fn ($p) => array_values($p['names']), array_values($d['parts'])));
                foreach ($names as $name) {
                    // A name's most telling word, cut to its stem (at least 4 letters): "Sol mədəcik" → "medec";
                    // words like "main", "left", "outer" name nothing on their own.
                    $ws = array_filter(preg_split('/[\s(),\-–]+/u', ExamRequestInterpreter::fold($name)), fn ($w) => mb_strlen($w) >= 5 && ! preg_match(self::GENERIC, $w));
                    usort($ws, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
                    if ($ws !== []) {
                        $w = $ws[0];
                        $words[] = mb_substr($w, 0, max(5, mb_strlen($w) - 2));
                    }
                }
            }
            self::$words = array_values(array_unique($words));
        }
        foreach (self::$words as $w) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($w, '/').'/u', $folded)) {
                return true;
            }
        }

        return false;
    }
}
