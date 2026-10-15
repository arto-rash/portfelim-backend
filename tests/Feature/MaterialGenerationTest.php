<?php

namespace Tests\Feature;

use App\Jobs\GenerateMaterialJob;
use App\Models\Material;
use App\Models\User;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class MaterialGenerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['credits.material_cost' => 3]);
    }

    public function test_store_reserves_credits_and_dispatches_job(): void
    {
        Queue::fake([GenerateMaterialJob::class]);
        $teacher = User::factory()->create(['credits' => 10]);

        $id = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/materials', [
                'title' => 'Fractions lesson',
                'kind' => 'lesson_plan',
                'language' => 'auto',
            ])
            ->assertCreated()
            ->json('id');

        Queue::assertPushed(GenerateMaterialJob::class, 1);
        $this->assertSame(7, $teacher->fresh()->credits);
        $this->assertSame(Material::STATUS_PROCESSING, Material::find($id)->status);
    }

    public function test_insufficient_credits_returns_402(): void
    {
        $teacher = User::factory()->create(['credits' => 1]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/materials', [
                'title' => 'X',
                'kind' => 'notes',
                'language' => 'English',
            ])
            ->assertStatus(402);
    }

    public function test_job_completes_material_and_failure_refunds(): void
    {
        $teacher = User::factory()->create(['credits' => 10]);
        $material = $teacher->materials()->create([
            'title' => 'Notes',
            'kind' => 'notes',
            'language' => 'auto',
            'status' => Material::STATUS_PROCESSING,
            'credits_spent' => 3,
        ]);
        $teacher->spendCredits(3, 'Material: "Notes"');

        $this->mock(OpenRouterService::class, function (MockInterface $mock) {
            $mock->shouldReceive('generateMaterial')->once()->andReturn([
                'model' => 'test-model',
                'language' => 'Azerbaijani',
                'content' => "## Mövzu\n\n- bənd 1\n- bənd 2",
            ]);
        });
        (new GenerateMaterialJob($material->id, 'auto'))->handle(app(OpenRouterService::class));

        $material->refresh();
        $this->assertSame(Material::STATUS_COMPLETED, $material->status);
        $this->assertSame('Azerbaijani', $material->language);
        $this->assertStringContainsString('Mövzu', $material->content);
        $this->assertSame(7, $teacher->fresh()->credits); // no refund on success

        // Failure path refunds once.
        $failing = $teacher->materials()->create([
            'title' => 'Broken',
            'kind' => 'worksheet',
            'language' => 'English',
            'status' => Material::STATUS_PROCESSING,
            'credits_spent' => 3,
        ]);
        $teacher->fresh()->spendCredits(3, 'Material: "Broken"');

        $this->mock(OpenRouterService::class, function (MockInterface $mock) {
            $mock->shouldReceive('generateMaterial')->once()->andThrow(new \RuntimeException('boom'));
        });
        (new GenerateMaterialJob($failing->id, 'English'))->handle(app(OpenRouterService::class));

        $this->assertSame(Material::STATUS_FAILED, $failing->fresh()->status);
        $this->assertSame(7, $teacher->fresh()->credits); // 10 - 3 - 3 + 3 refund
    }

    public function test_the_title_reaches_the_ai_as_the_topic(): void
    {
        // Without files the title is often all the teacher said: it must be in the prompt.
        config(['services.openrouter.key' => 'test-key']);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([
            'model' => 'm', 'choices' => [['message' => ['content' => json_encode(['language' => 'Azerbaijani', 'content' => '## Plan'])]]],
        ])]);
        $teacher = User::factory()->create(['credits' => 10]);
        $material = $teacher->materials()->create([
            'title' => 'Kəsrlərin toplanması — 6-cı sinif',
            'kind' => 'lesson_plan',
            'language' => 'Azərbaycan',
            'status' => Material::STATUS_PROCESSING,
            'credits_spent' => 3,
        ]);

        (new GenerateMaterialJob($material->id, 'Azərbaycan'))->handle(app(OpenRouterService::class));

        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'Kəsrlərin toplanması — 6-cı sinif'));
        $this->assertSame(Material::STATUS_COMPLETED, $material->fresh()->status);
    }

    public function test_show_renders_markdown_html_and_update_edits(): void
    {
        $teacher = User::factory()->create();
        $material = $teacher->materials()->create([
            'title' => 'Notes',
            'kind' => 'notes',
            'language' => 'English',
            'status' => Material::STATUS_COMPLETED,
            'content' => "## Heading\n\nSome *emphasis* and math \$y_i\$.",
        ]);

        $show = $this->actingAs($teacher, 'sanctum')
            ->getJson("/api/materials/{$material->id}")
            ->assertOk();

        $this->assertStringContainsString('<h2>Heading</h2>', $show->json('content_html'));
        $this->assertStringContainsString('<em>emphasis</em>', $show->json('content_html'));
        // Math survives markdown (underscore did NOT become emphasis).
        $this->assertStringContainsString('data-latex="y_i"', $show->json('content_html'));

        $this->actingAs($teacher, 'sanctum')
            ->patchJson("/api/materials/{$material->id}", ['title' => 'Better notes'])
            ->assertOk()
            ->assertJsonPath('title', 'Better notes');
    }

    public function test_exports_require_completion_and_ownership(): void
    {
        $teacher = User::factory()->create();
        $material = $teacher->materials()->create([
            'title' => 'Notes',
            'kind' => 'notes',
            'language' => 'English',
            'status' => Material::STATUS_PROCESSING,
        ]);

        $this->actingAs($teacher, 'sanctum')->get("/api/materials/{$material->id}/pdf")->assertStatus(409);

        $material->update(['status' => Material::STATUS_COMPLETED, 'content' => '## Ready']);
        $this->actingAs($teacher, 'sanctum')->get("/api/materials/{$material->id}/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($teacher, 'sanctum')->get("/api/materials/{$material->id}/docx")->assertOk();

        // Foreign access 404s.
        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')->getJson("/api/materials/{$material->id}")->assertNotFound();
        $this->actingAs($other, 'sanctum')->deleteJson("/api/materials/{$material->id}")->assertNotFound();
    }
}
