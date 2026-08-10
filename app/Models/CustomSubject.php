<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A subject a teacher added because the curated list did not have it.
 *
 * Normalisation lives here rather than in the controller so that the label a
 * visitor sees and the slug in the URL are produced one way, from one place.
 */
#[Fillable(['slug', 'label', 'created_by'])]
class CustomSubject extends Model
{
    /**
     * Azerbaijani letters have no ASCII equivalent that Str::slug knows about —
     * it drops ə and ı entirely, turning "Ədəbiyyat" into "dbiyyat". Folding
     * them explicitly first is what keeps the slug readable and stable.
     */
    private const FOLD = [
        'ə' => 'e', 'Ə' => 'e',
        'ı' => 'i', 'I' => 'i', 'İ' => 'i', 'i' => 'i',
        'ç' => 'c', 'Ç' => 'c',
        'ş' => 's', 'Ş' => 's',
        'ğ' => 'g', 'Ğ' => 'g',
        'ö' => 'o', 'Ö' => 'o',
        'ü' => 'u', 'Ü' => 'u',
    ];

    /**
     * Find or create by label, returning the slug to store on the pivot.
     *
     * If the label folds onto a slug the curated list already owns — a teacher
     * typing "Riyaziyyat" by hand — that built-in slug is returned and nothing
     * is created, so the two vocabularies cannot drift into duplicates.
     */
    public static function slugFor(string $label, ?int $userId = null): ?string
    {
        $label = self::capitalise($label);
        if ($label === '') {
            return null;
        }

        $slug = self::slugify($label);
        if ($slug === '') {
            return null;
        }

        if (in_array($slug, config('teaching.subjects', []), true)) {
            return $slug;
        }

        return static::firstOrCreate(
            ['slug' => $slug],
            ['label' => $label, 'created_by' => $userId],
        )->slug;
    }

    /**
     * Trim, collapse inner whitespace and upper-case the first letter.
     *
     * The rest of the string is left as typed: "İbtidai siniflər" must not
     * become "İbtidai Siniflər", and a teacher writing "IT" must keep it.
     *
     * Azerbaijani case is not the Latin default — dotted i upper-cases to İ and
     * dotless ı to I. mb_strtoupper gets both wrong, so they are handled here.
     */
    public static function capitalise(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($value === '') {
            return '';
        }

        $first = mb_substr($value, 0, 1, 'UTF-8');
        $rest = mb_substr($value, 1, null, 'UTF-8');

        $upper = match ($first) {
            'i' => 'İ',
            'ı' => 'I',
            default => mb_strtoupper($first, 'UTF-8'),
        };

        return $upper.$rest;
    }

    /** Label -> URL-safe slug, via the Azerbaijani fold above. */
    public static function slugify(string $label): string
    {
        return Str::slug(strtr($label, self::FOLD));
    }
}
