<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomSubject;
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
            'subjects' => $this->subjects(),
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
            // Short, not the hour this used to be. Teachers can now add a
            // subject, so the vocabulary changes between deploys — and a
            // long-cached copy makes a brand-new option simply not exist for
            // everyone still holding it: the control renders with nothing to
            // pick, which reads as a broken feature rather than a stale cache.
        ])->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
    }

    /**
     * The curated list first, then anything teachers added, alphabetically.
     *
     * Order is the point: the common subjects stay where people expect them
     * and the long tail collects underneath, rather than "Şahmat" landing
     * between Riyaziyyat and Fizika because it sorted there.
     */
    private function subjects(): array
    {
        $builtIn = $this->options('subjects', config('teaching.subjects', []));

        $custom = CustomSubject::orderBy('label')
            ->get(['slug', 'label'])
            ->map(fn (CustomSubject $s) => ['slug' => $s->slug, 'label' => $s->label])
            ->all();

        return [...$builtIn, ...$custom];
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
