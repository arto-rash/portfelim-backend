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
}
