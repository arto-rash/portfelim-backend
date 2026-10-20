<?php

namespace Tests\Unit;

use App\Services\OpenRouterService;
use ReflectionClass;
use Tests\TestCase;

/**
 * The model's provider refuses a schema with "too many states": every exam
 * carried every figure kind's fields (~14 KB) until it started refusing them
 * all. Each request now carries only the kinds its exam can use.
 */
class FigureSchemaSizeTest extends TestCase
{
    private function invoke(string $method, ...$args): mixed
    {
        $m = (new ReflectionClass(OpenRouterService::class))->getMethod($method);

        return $m->invoke($m->isStatic() ? null : app(OpenRouterService::class), ...$args);
    }

    public function test_a_geography_exam_gets_maps_and_no_music_or_statistics(): void
    {
        $kinds = $this->invoke('figureKinds', ['figure_intent' => ['kind' => 'map', 'share' => 0.3], 'write_items' => [['figure' => 'map'], ['figure' => 'picture']]]);
        $this->assertContains('map', $kinds);
        $this->assertContains('image', $kinds);
        $this->assertNotContains('music', $kinds);
        $this->assertNotContains('stats', $kinds);

        $schema = $this->invoke('figureSchema', $kinds);
        $this->assertArrayHasKey('map', $schema['properties']);
        $this->assertArrayNotHasKey('stats', $schema['properties']);
        $this->assertEqualsCanonicalizing(array_keys($schema['properties']), $schema['required']);
        $this->assertContains('map', $schema['properties']['kind']['enum']);
        $this->assertNotContains('music', $schema['properties']['kind']['enum']);
    }

    public function test_every_exam_schema_stays_under_the_providers_limit(): void
    {
        // Measured on 2026-10-20: ~10.6 KB of exam schema passes, ~11.7 KB is refused.
        $topics = ['geometry', 'solids', 'graphs', 'physics', 'map', 'statistics', 'fractions', 'music', 'venn', 'biology', 'chemistry', 'none'];
        foreach ($topics as $topic) {
            // The worst plan: one question of every topic.
            $spec = ['figure_intent' => ['kind' => $topic, 'share' => 0.5], 'write_items' => array_map(fn ($t) => ['figure' => $t], $topics)];
            $format = $this->invoke('responseFormat', $this->invoke('figureKinds', $spec));
            $this->assertLessThan(10000, strlen(json_encode($format)), "the {$topic} exam schema is too big");
            $kinds = $format['json_schema']['schema']['properties']['questions']['items']['properties']['figures']['items']['properties']['kind']['enum'];
            foreach (match ($topic) {
                'map' => ['map'], 'statistics' => ['stats'], 'music' => ['music'], 'geometry' => ['shape', 'construction'], default => []
            } as $k) {
                $this->assertContains($k, $kinds, "the {$topic} exam lost its own figure kind");
            }
        }
    }

    public function test_a_refine_keeps_the_kinds_its_questions_already_have(): void
    {
        $kinds = $this->invoke('figureKinds', [], [['figure' => ['kind' => 'music']], ['figures' => [['kind' => 'stats']]]]);
        $this->assertContains('music', $kinds);
        $this->assertContains('stats', $kinds);
    }
}
