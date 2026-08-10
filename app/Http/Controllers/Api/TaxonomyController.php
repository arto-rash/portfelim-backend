<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The teacher directory's vocabulary, already localised.
 *
 * Public and cacheable. Both frontends read this instead of keeping their own
 * copies of ~150 subject/city/grade labels in three languages each — the
 * SetLocale middleware picks the language off Accept-Language.
 */
class TaxonomyController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'subjects' => $this->options('subjects', config('teaching.subjects', [])),
            'grades' => $this->options('grades', config('teaching.grades', [])),
            'languages' => $this->options('languages', config('teaching.languages', [])),
            'dayparts' => $this->options('dayparts', config('teaching.dayparts', [])),
            'modes' => $this->options('modes', config('teaching.modes', [])),
            'cities' => $this->options('cities', config('teaching.cities', [])),
            // Keyed by city slug: only Baku has districts, and the filter UI
            // only shows the district select once that city is chosen.
            'districts' => collect(config('teaching.districts', []))
                ->map(fn (array $slugs) => $this->options('districts', $slugs))
                ->all(),
            'in_person_modes' => config('teaching.in_person_modes', []),
        ])->header('Cache-Control', 'public, max-age=3600');
    }

    /** Slug list -> [{slug, label}], preserving config order for display. */
    private function options(string $group, array $slugs): array
    {
        return array_map(fn ($slug) => [
            'slug' => (string) $slug,
            'label' => trans("teaching.{$group}.{$slug}"),
        ], $slugs);
    }
}
