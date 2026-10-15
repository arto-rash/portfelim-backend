<?php

namespace App\Support;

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
        return self::$all ??= json_decode((string) file_get_contents(resource_path('data/diagrams.json')), true) ?: [];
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
}
