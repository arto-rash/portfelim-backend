<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Jobs\GenerateMaterialJob;
use App\Models\CreditTransaction;
use App\Models\Material;
use App\Models\QuestionSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The free-usage period: generation is unmetered while the platform gets going.
 *
 * The rest of the suite runs metered (see phpunit.xml) so the pricing rules stay
 * covered for when this flag flips back. These tests own the other half — that a
 * teacher with nothing in their account can still generate, and that doing so
 * leaves the ledger untouched rather than filling it with zeroes.
 */
class FreeUsagePeriodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['credits.free' => true]);
    }

    public function test_a_teacher_with_no_credits_can_still_generate_an_exam(): void
    {
        Queue::fake([GenerateExamJob::class]);
        $teacher = User::factory()->create(['credits' => 0]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/question-sets', [
                'title' => 'Fractions',
                'language' => 'English',
                'counts' => ['mcq' => 10],
            ])
            ->assertCreated();

        Queue::assertPushed(GenerateExamJob::class, 1);
        $this->assertSame(0, $teacher->fresh()->credits);
        $this->assertSame(0, QuestionSet::first()->credits_spent);
    }

    public function test_a_teacher_with_no_credits_can_still_generate_a_material(): void
    {
        Queue::fake([GenerateMaterialJob::class]);
        $teacher = User::factory()->create(['credits' => 0]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/materials', [
                'title' => 'Fractions lesson',
                'kind' => 'lesson_plan',
                'language' => 'auto',
            ])
            ->assertCreated();

        Queue::assertPushed(GenerateMaterialJob::class, 1);
        $this->assertSame(0, $teacher->fresh()->credits);
        $this->assertSame(0, Material::first()->credits_spent);
    }

    public function test_a_free_generation_leaves_the_ledger_alone(): void
    {
        Queue::fake([GenerateExamJob::class]);
        $teacher = User::factory()->create(['credits' => 25]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/question-sets', [
                'title' => 'Fractions',
                'language' => 'English',
                'counts' => ['mcq' => 5],
            ])
            ->assertCreated();

        // A balance that did not move, and no "-0" row pretending it did.
        $this->assertSame(25, $teacher->fresh()->credits);
        $this->assertSame(0, CreditTransaction::count());
    }

    public function test_every_requested_variant_is_created_when_generation_is_free(): void
    {
        Queue::fake([GenerateExamJob::class]);
        // Metered, three variants at 10 credits each would stop after the first.
        $teacher = User::factory()->create(['credits' => 0]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/question-sets', [
                'title' => 'Fractions',
                'language' => 'English',
                'counts' => ['mcq' => 10],
                'num_variants' => 3,
            ])
            ->assertCreated();

        $this->assertSame(3, QuestionSet::count());
        Queue::assertPushed(GenerateExamJob::class, 3);
    }

    public function test_billing_still_works_when_the_free_period_ends(): void
    {
        // The flag is the only thing standing between here and charging again.
        config(['credits.free' => false, 'credits.cost_per_question' => 1]);
        Queue::fake([GenerateExamJob::class]);
        $teacher = User::factory()->create(['credits' => 4]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/question-sets', [
                'title' => 'Fractions',
                'language' => 'English',
                'counts' => ['mcq' => 10],
            ])
            ->assertStatus(402);

        $this->assertSame(4, $teacher->fresh()->credits);
    }
}
