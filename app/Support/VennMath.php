<?php

namespace App\Support;

use App\Services\ExamRequestInterpreter;

/**
 * Venn diagrams (frontend lib/figures/venn.ts): the parts of two or three
 * sets, their names in words, and an answer written into them — read for
 * the AI grader, the Excel export and the answer sheet.
 */
final class VennMath
{
    /** Two sets read left to right: only A, both, only B. */
    public const REGIONS2 = ['a', 'ab', 'b', 'none'];

    public const REGIONS3 = ['a', 'b', 'c', 'ab', 'ac', 'bc', 'abc', 'none'];

    private const WORDS = [
        'az' => ['only' => 'Yalnız {a}', 'both' => 'Həm {a}, həm {b}', 'all' => 'Hər üçü', 'none' => 'Heç biri'],
        'ru' => ['only' => 'Только {a}', 'both' => 'И {a}, и {b}', 'all' => 'Все три', 'none' => 'Ни одно'],
        'en' => ['only' => 'Only {a}', 'both' => 'Both {a} and {b}', 'all' => 'All three', 'none' => 'Neither'],
    ];

    /** @return list<string> the parts a figure has (outside them only when it draws a box) */
    public static function regions(array $figure, bool $withNone = true): array
    {
        $all = count($figure['sets'] ?? []) >= 3 ? self::REGIONS3 : self::REGIONS2;

        return array_values(array_filter($all, fn ($r) => $r !== 'none' || ($withNone && array_key_exists('universe', $figure))));
    }

    /** "Yalnız Qaraca qız", "Həm A, həm B", "Heç biri". */
    public static function regionName(array $figure, string $region, string $lang = 'az'): string
    {
        $w = self::WORDS[$lang] ?? self::WORDS['az'];
        if ($region === 'none') {
            return $w['none'];
        }
        $names = array_map(fn ($ch) => (string) (($figure['sets'] ?? [])[strpos('abc', $ch)] ?? strtoupper($ch)) ?: strtoupper($ch), str_split($region));

        return match (count($names)) {
            1 => str_replace('{a}', $names[0], $w['only']),
            3 => $w['all'],
            default => str_replace(['{a}', '{b}'], [$names[0], $names[1]], $w['both']),
        };
    }

    /**
     * An answer written into the parts ({"a": "…", "ab": "…"} as text, or as
     * an array), each part's points as a list.
     *
     * @return array<string, list<string>>
     */
    public static function parse(mixed $answer, array $figure): array
    {
        $value = is_string($answer) ? json_decode($answer, true) : $answer;
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach (self::regions($figure) as $r) {
            $text = $value[$r] ?? null;
            $lines = is_array($text) ? $text : (is_string($text) ? explode("\n", $text) : []);
            $lines = array_values(array_filter(array_map(fn ($l) => mb_substr(trim((string) $l), 0, 300), array_slice($lines, 0, 20)), fn ($l) => $l !== ''));
            if ($lines !== []) {
                $out[$r] = $lines;
            }
        }

        return $out;
    }

    /** The parts in words, one line each: "Yalnız A: x; y". Empty parts say so. */
    public static function text(array $figure, mixed $answer, string $lang = 'az', bool $skipEmpty = false): string
    {
        $parts = self::parse($answer, $figure);
        $lines = [];
        foreach (self::regions($figure) as $r) {
            if ($skipEmpty && ! isset($parts[$r])) {
                continue;
            }
            $lines[] = self::regionName($figure, $r, $lang).': '.(isset($parts[$r]) ? implode('; ', $parts[$r]) : '—');
        }

        return implode("\n", $lines);
    }

    /** The question's figure with an answer's points written in its parts (the answer sheet, the student's view). */
    public static function withAnswer(?array $figure, mixed $answer): ?array
    {
        if (($figure['kind'] ?? null) !== 'venn') {
            return null;
        }
        $regions = $figure['regions'] ?? [];
        foreach (self::parse($answer, $figure) as $r => $lines) {
            $regions[$r] = array_merge($regions[$r] ?? [], $lines);
        }

        return FigureSpec::clean(['regions' => $regions] + $figure);
    }

    /**
     * A count a question asks about a Venn figure with numbers in its parts,
     * worked out from those numbers: only one set, both (or all three), a
     * set in all, at least one, neither, everyone. Null when the question
     * asks none of these for sure, names no set it needs, or a part it needs
     * holds no number (the unknown the student must find).
     */
    public static function count(array $figure, string $prompt): ?float
    {
        if (($figure['kind'] ?? null) !== 'venn') {
            return null;
        }
        $f = ExamRequestInterpreter::fold(strip_tags($prompt));
        $sets = $figure['sets'] ?? [];
        // The sets the question names, as region letters ("a", "b", "c").
        $named = [];
        foreach ($sets as $k => $name) {
            $w = ExamRequestInterpreter::fold((string) $name);
            // A name by its first letters, so "futbol" finds "futbolu", "futbol oynayanlar".
            $stem = mb_substr($w, 0, max(3, mb_strlen($w) - 2));
            if ($w !== '' && mb_strlen($stem) >= 2 && preg_match('/(?<!\p{L})'.preg_quote($stem, '/').'/u', $f)) {
                $named[] = 'abc'[$k];
            }
        }
        $regions = self::regions($figure, false);
        $all = array_key_exists('universe', $figure) ? [...$regions, 'none'] : $regions;
        $value = fn (string $r) => ($v = $figure['regions'][$r] ?? []) !== [] && count($v) === 1 && is_numeric(str_replace(',', '.', trim((string) $v[0]))) ? (float) str_replace(',', '.', trim((string) $v[0])) : null;
        $sum = function (array $parts) use ($value): ?float {
            $t = 0.0;
            foreach ($parts as $r) {
                if (($v = $value($r)) === null) {
                    return null;
                }
                $t += $v;
            }

            return $t;
        };

        // The more specific reading first; one reading only, or nothing.
        if (preg_match('/(*UCP)\bhec bir(i|ine|ini)?\b|\bhec bir\w* (deyil|etmir|oynamir|bilmir)|\bни од(но|ин|на)|\bни в одн|\bneither\b|\bnone of\b/u', $f)) {
            return array_key_exists('universe', $figure) ? $sum(['none']) : null;
        }
        if (preg_match('/(*UCP)\b(en azi|hec olmasa) bir|\bхотя бы од|\bat least one\b/u', $f)) {
            return $sum($regions);
        }
        if (preg_match('/(*UCP)\bher (ikisi|iki|ucu)|\bikisi de\b|\bhem .{1,40} hem\b|\bоб[аеои]\b|\bи в .{1,30} и в\b|\bboth\b|\ball three\b/u', $f)) {
            return $sum([count($sets) >= 3 ? 'abc' : 'ab']);
        }
        if (preg_match('/(*UCP)\byalniz\b|\bancaq\b|\bтолько\b|\bonly\b/u', $f)) {
            return count($named) === 1 ? $sum([$named[0]]) : null;
        }
        if (preg_match('/(*UCP)\b(cemi|umumi|hamisi|butun)\b|\bвсего\b|\bв целом\b|\bin total\b|\baltogether\b|\btotal\b/u', $f)) {
            // A named set in all, or everyone in the box.
            if (count($named) === 1) {
                return $sum(array_values(array_filter($regions, fn ($r) => str_contains($r, $named[0]))));
            }

            return $named === [] ? $sum($all) : null;
        }

        return null;
    }
}
