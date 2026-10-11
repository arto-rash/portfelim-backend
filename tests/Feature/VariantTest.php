<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Jobs\RefineExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "+ Yeni variant" and a refine that asks for another variant: a new set in
 * the same group, generated against the variants already there, while the
 * test the teacher has stays exactly as it is.
 */
class VariantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'credits.free' => false,
            'credits.min_cost' => 1,
            'credits.cost_per_question' => 1,
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'big-model',
            'services.openrouter.interpret_model' => 'small-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);
        Queue::fake();
    }

    private function finished(User $teacher, array $attrs = []): QuestionSet
    {
        $set = QuestionSet::create($attrs + [
            'user_id' => $teacher->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'title' => 'Интегралы',
            'language' => 'Russian',
            'subject' => 'subj_math',
            'grade' => '11',
            'difficulty' => 'hard',
            'instructions' => 'с графиками',
            'blueprint' => ['counts' => ['mcq' => 5, 'open' => 5], 'counts_source' => 'instructions', 'use_curriculum' => false],
            'num_mcq' => 1,
            'num_open' => 2,
            'status' => QuestionSet::STATUS_COMPLETED,
            'credits_spent' => 3,
        ]);
        $set->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => '∫x dx = ?', 'options' => ['x²/2', 'x'], 'answer' => 'x²/2', 'points' => 1]);
        $set->questions()->create(['type' => 'open', 'position' => 2, 'prompt' => 'Найдите ∫2x dx', 'options' => [], 'answer' => 'x²', 'points' => 2]);
        $set->questions()->create(['type' => 'open', 'position' => 3, 'prompt' => 'Найдите ∫3x² dx', 'options' => [], 'answer' => 'x³', 'points' => 2]);

        return $set->fresh();
    }

    /** The small model's reading of a refine instruction. */
    private function fakeIntent(string $kind, int $count = 1, string $note = ''): void
    {
        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(compact('kind', 'count', 'note'))]]],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 20],
        ])]);
    }

    private function assertUntouched(QuestionSet $set): void
    {
        $fresh = $set->fresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $fresh->status);
        $this->assertNull($fresh->refine_instruction);
        $this->assertFalse($fresh->can_undo_refine);
        $this->assertSame(['∫x dx = ?', 'Найдите ∫2x dx', 'Найдите ∫3x² dx'], $fresh->questions()->orderBy('position')->pluck('prompt')->all());
    }

    public function test_a_new_variant_joins_the_group_and_is_generated_against_it(): void
    {
        $teacher = User::factory()->create(['credits' => 20]);
        $set = $this->finished($teacher);

        $response = $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$set->id}/variant")
            ->assertCreated()
            ->assertJsonPath('group_id', $set->group_id)
            ->assertJsonCount(1, 'variants')
            ->assertJsonPath('variants.0.variant_number', 2)
            ->assertJsonPath('variants.0.status', QuestionSet::STATUS_PROCESSING);

        $variant = QuestionSet::findOrFail($response->json('variants.0.id'));
        $this->assertSame($set->group_id, $variant->group_id);
        $this->assertSame('Интегралы', $variant->title);
        $this->assertSame('Russian', $variant->language);
        $this->assertSame('hard', $variant->difficulty);
        // The mix as the test is now (1 + 2), not the blueprint it was asked with.
        $this->assertSame(['mcq' => 1, 'open' => 2], $variant->blueprint['counts']);
        $this->assertArrayNotHasKey('counts_source', $variant->blueprint);
        $this->assertFalse($variant->blueprint['use_curriculum']);
        // The finished variants are the reference to differ from…
        $this->assertSame([$set->id], $variant->blueprint['reference_set_ids']);
        // …and the brief says how, after the teacher's own words.
        $this->assertStringStartsWith('с графиками', $variant->instructions);
        $this->assertStringContainsString('PARALLEL VARIANT:', $variant->instructions);
        $this->assertStringContainsString('different numbers, contexts', $variant->instructions);

        $this->assertSame(17, $teacher->fresh()->credits);
        Queue::assertPushed(GenerateExamJob::class, fn ($job) => $job->questionSetId === $variant->id);
        $this->assertUntouched($set);
    }

    public function test_a_variant_of_a_variant_references_all_and_keeps_one_brief(): void
    {
        $teacher = User::factory()->create(['credits' => 20]);
        $first = $this->finished($teacher);
        $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$first->id}/variant")->assertCreated();
        $second = QuestionSet::where('variant_number', 2)->firstOrFail();
        $second->update(['status' => QuestionSet::STATUS_COMPLETED]);
        $second->questions()->create(['type' => 'open', 'position' => 1, 'prompt' => 'Найдите ∫5 dx', 'options' => [], 'answer' => '5x', 'points' => 2]);

        $id = $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$second->id}/variant", ['count' => 2, 'note' => 'чуть сложнее'])
            ->assertCreated()
            ->assertJsonCount(2, 'variants')
            ->assertJsonPath('variants.0.variant_number', 3)
            ->assertJsonPath('variants.1.variant_number', 4)
            ->json('variants.0.id');

        $third = QuestionSet::findOrFail($id);
        $this->assertSame([$second->id, $first->id], $third->blueprint['reference_set_ids']);
        $this->assertSame(1, substr_count($third->instructions, 'PARALLEL VARIANT:'));
        $this->assertStringContainsString("Teacher's wish for this variant: чуть сложнее", $third->instructions);
    }

    public function test_a_set_without_a_group_becomes_variant_one(): void
    {
        $teacher = User::factory()->create(['credits' => 20]);
        $set = $this->finished($teacher, ['group_id' => null, 'variant_number' => 1]);

        $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$set->id}/variant")
            ->assertCreated()
            ->assertJsonPath('variants.0.variant_number', 2);

        $set->refresh();
        $this->assertNotNull($set->group_id);
        $this->assertSame(1, $set->variant_number);
        $this->assertSame($set->group_id, QuestionSet::where('variant_number', 2)->value('group_id'));
    }

    public function test_a_variant_needs_the_credits_and_a_finished_test(): void
    {
        $poor = User::factory()->create(['credits' => 2]);
        $this->actingAs($poor, 'sanctum')->postJson('/api/question-sets/'.$this->finished($poor)->id.'/variant')
            ->assertStatus(402);

        $teacher = User::factory()->create(['credits' => 20]);
        $failed = $this->finished($teacher, ['status' => QuestionSet::STATUS_FAILED]);
        $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$failed->id}/variant")->assertStatus(422);

        $other = User::factory()->create(['credits' => 20]);
        $this->actingAs($other, 'sanctum')->postJson("/api/question-sets/{$failed->id}/variant")->assertNotFound();

        $this->assertSame(2, QuestionSet::count());
        Queue::assertNotPushed(GenerateExamJob::class);
    }

    public static function variantRequests(): array
    {
        return [
            'ru' => ['создай второй вариант, похожий но другой', 1, ''],
            'az' => ['2-ci variantı da hazırla, bir az çətin olsun', 1, 'bir az çətin olsun'],
            'en' => ['make two more versions of this test', 2, ''],
        ];
    }

    #[DataProvider('variantRequests')]
    public function test_a_refine_asking_for_a_variant_makes_one_and_leaves_the_test(string $instruction, int $count, string $note): void
    {
        $this->fakeIntent('new_variants', $count, $note);
        $teacher = User::factory()->create(['credits' => 20]);
        $set = $this->finished($teacher);

        $response = $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => $instruction])
            ->assertCreated()
            ->assertJsonCount($count, 'variants')
            ->assertJsonPath('variants.0.variant_number', 2);

        if ($note !== '') {
            $this->assertStringContainsString($note, QuestionSet::findOrFail($response->json('variants.0.id'))->instructions);
        }
        Http::assertSent(fn (Request $r) => $r['model'] === 'small-model'
            && $r['response_format']['json_schema']['name'] === 'refine_intent'
            && str_contains($r['messages'][1]['content'], json_encode($instruction, JSON_UNESCAPED_UNICODE)));
        Queue::assertNotPushed(RefineExamJob::class);
        Queue::assertPushed(GenerateExamJob::class, $count);
        $this->assertUntouched($set);
    }

    public function test_a_refine_the_model_reads_as_an_edit_rewrites_the_test(): void
    {
        $this->fakeIntent('edit');
        $teacher = User::factory()->create(['credits' => 20]);
        $set = $this->finished($teacher);

        $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'сделай вопросы похожими на ЕГЭ'])
            ->assertOk()
            ->assertJsonPath('status', QuestionSet::STATUS_PROCESSING);

        Queue::assertPushed(RefineExamJob::class, 1);
        Queue::assertNotPushed(GenerateExamJob::class);
        $this->assertSame(1, QuestionSet::count());
    }

    public function test_asking_only_for_variants_leaves_an_edit_undone(): void
    {
        $this->fakeIntent('edit');
        $teacher = User::factory()->create(['credits' => 20]);
        $set = $this->finished($teacher);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'сделай вопросы похожими на ЕГЭ', 'only_variants' => true])
            ->assertOk()
            ->assertExactJson(['kind' => 'edit']);

        Queue::assertNothingPushed();
        $this->assertSame(20, $teacher->fresh()->credits);
        $this->assertUntouched($set);
    }

    public function test_a_plain_edit_does_not_ask_the_model(): void
    {
        Http::fake();
        $teacher = User::factory()->create(['credits' => 20]);
        $set = $this->finished($teacher);

        $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => '3-cü sualı çətinləşdir'])
            ->assertOk();

        Http::assertNothingSent();
        Queue::assertPushed(RefineExamJob::class, 1);
    }

    public function test_without_the_model_only_a_plain_variant_request_counts(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);
        $teacher = User::factory()->create(['credits' => 20]);
        $set = $this->finished($teacher);

        $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'ещё один вариант'])
            ->assertCreated()
            ->assertJsonCount(1, 'variants');
        $this->assertUntouched($set);

        // "Similar" alone, unread, is an edit…
        $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'сделай вопросы похожими'])
            ->assertOk();
        Queue::assertPushed(RefineExamJob::class, 1);

        // …and so are answer options, which are "variants" too in Azerbaijani and Russian.
        $set->refresh()->update(['status' => QuestionSet::STATUS_COMPLETED]);
        $this->actingAs($teacher, 'sanctum')->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'hər sualda 5 variant olsun'])
            ->assertOk()
            ->assertJsonPath('status', QuestionSet::STATUS_PROCESSING);
        Queue::assertPushed(RefineExamJob::class, 2);
    }
}
