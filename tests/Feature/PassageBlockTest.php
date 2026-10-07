<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The PISA-style reading block. The teacher may paste their own text and say how
 * many of the exam's questions hang off it; both travel blueprint → job → prompt,
 * and the block is a slice of the exam rather than an addition to it.
 */
class PassageBlockTest extends TestCase
{
    use RefreshDatabase;

    // ---- store(): what reaches the blueprint ----

    public function test_store_keeps_the_teachers_text_and_count(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Oxu bloku',
            'language' => 'Azerbaijani',
            'counts' => ['mcq' => 6, 'open' => 2],
            'use_passage' => true,
            'passage_text' => '  Xəzər dənizi dünyanın ən böyük qapalı su hövzəsidir.  ',
            'passage_count' => 3,
        ])->assertCreated();

        $set = QuestionSet::firstOrFail();
        $this->assertTrue($set->blueprint['use_passage']);
        $this->assertSame('Xəzər dənizi dünyanın ən böyük qapalı su hövzəsidir.', $set->blueprint['passage_text']);
        $this->assertSame(3, $set->blueprint['passage_count']);
    }

    public function test_store_defaults_the_count_and_treats_a_blank_text_as_none(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Oxu bloku',
            'language' => 'Azerbaijani',
            'counts' => ['mcq' => 8],
            'use_passage' => true,
            'passage_text' => "   \n  ",
        ])->assertCreated();

        $blueprint = QuestionSet::firstOrFail()->blueprint;
        $this->assertArrayNotHasKey('passage_text', $blueprint);
        $this->assertSame(4, $blueprint['passage_count']);
    }

    public function test_store_shrinks_the_default_count_to_a_tiny_exam(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'İki sual',
            'language' => 'Azerbaijani',
            'counts' => ['mcq' => 2],
            'use_passage' => true,
        ])->assertCreated();

        $this->assertSame(2, QuestionSet::firstOrFail()->blueprint['passage_count']);
    }

    public function test_store_rejects_a_block_bigger_than_the_exam(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Oxu bloku',
            'language' => 'Azerbaijani',
            'counts' => ['mcq' => 5],
            'use_passage' => true,
            'passage_count' => 6,
        ])->assertStatus(422)->assertJsonValidationErrors('passage_count');

        $this->assertSame(0, QuestionSet::count());
        // The rejected request must not have cost anything.
        $this->assertSame(50, $teacher->fresh()->credits);
    }

    public function test_store_drops_the_passage_fields_when_the_block_is_off(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Adi imtahan',
            'language' => 'Azerbaijani',
            'counts' => ['mcq' => 5],
            'use_passage' => false,
            'passage_text' => 'Bu mətn nəzərə alınmamalıdır.',
            'passage_count' => 3,
        ])->assertCreated();

        $blueprint = QuestionSet::firstOrFail()->blueprint;
        $this->assertFalse($blueprint['use_passage']);
        $this->assertArrayNotHasKey('passage_text', $blueprint);
        $this->assertArrayNotHasKey('passage_count', $blueprint);
    }

    // ---- the prompt the model actually receives ----

    public function test_prompt_attaches_the_teachers_text_and_names_the_block_size(): void
    {
        $payload = $this->capturePayload([
            'counts' => ['mcq' => 6, 'open' => 2],
            'use_passage' => true,
            'passage_text' => 'The Caspian Sea is the largest inland body of water on Earth.',
            'passage_count' => 3,
        ]);

        $system = $payload['messages'][0]['content'];
        $user = collect($payload['messages'][1]['content'])->pluck('text')->implode("\n");

        $this->assertStringContainsString('the teacher supplied the reading text', $system);
        $this->assertStringContainsString('VERBATIM', $system);
        $this->assertStringContainsString('the FIRST 3 questions', $system);
        $this->assertStringContainsString('READING TEXT', $user);
        $this->assertStringContainsString('The Caspian Sea is the largest inland body of water on Earth.', $user);
    }

    public function test_prompt_asks_the_model_to_write_the_text_when_none_was_pasted(): void
    {
        $payload = $this->capturePayload([
            'counts' => ['mcq' => 10],
            'use_passage' => true,
            'passage_count' => 5,
        ]);

        $system = $payload['messages'][0]['content'];
        $user = collect($payload['messages'][1]['content'])->pluck('text')->implode("\n");

        $this->assertStringContainsString('write ONE reading passage of 120-200 words', $system);
        $this->assertStringContainsString('the FIRST 5 questions', $system);
        $this->assertStringNotContainsString('READING TEXT', $user);
    }

    public function test_prompt_clears_every_passage_when_the_block_is_off(): void
    {
        $payload = $this->capturePayload(['counts' => ['mcq' => 4]]);

        $this->assertStringContainsString('Set "passage" to "" on every question.', $payload['messages'][0]['content']);
        $this->assertStringNotContainsString('PISA-style block', $payload['messages'][0]['content']);
    }

    public function test_prompt_never_asks_for_more_block_questions_than_exist(): void
    {
        // A blueprint written before the count was clamped, or one hand-edited in
        // the database: the prompt still has to describe a possible exam.
        $payload = $this->capturePayload([
            'counts' => ['mcq' => 2],
            'use_passage' => true,
            'passage_count' => 9,
        ]);

        $this->assertStringContainsString('the FIRST 2 questions', $payload['messages'][0]['content']);
    }

    public function test_output_budget_grows_with_the_echoed_text(): void
    {
        $spec = ['counts' => ['mcq' => 4]];
        $plain = $this->capturePayload($spec)['max_tokens'];

        $withText = $this->capturePayload($spec + [
            'use_passage' => true,
            'passage_text' => str_repeat('a', 3000),
            'passage_count' => 4,
        ])['max_tokens'];

        // 3000 chars echoed into 4 questions is worth roughly 4000 tokens; without
        // the extra room the JSON is cut off mid-answer and the exam is lost.
        $this->assertGreaterThan($plain + 3000, $withText);
    }

    // ---- the job hands both values to the service ----

    public function test_job_passes_the_passage_settings_to_the_service(): void
    {
        $teacher = User::factory()->create(['credits' => 50]);
        $set = QuestionSet::create([
            'user_id' => $teacher->id,
            'title' => 'Oxu bloku',
            'language' => 'Azerbaijani',
            'status' => QuestionSet::STATUS_PROCESSING,
            'num_mcq' => 4,
            'num_open' => 0,
            'blueprint' => [
                'counts' => ['mcq' => 4],
                'use_passage' => true,
                'passage_text' => 'Teacher text.',
                'passage_count' => 2,
            ],
        ]);

        $seen = null;
        $ai = $this->mock(OpenRouterService::class);
        // The empty answer triggers the shortfall top-up too; the first call is the one with the passage.
        $ai->shouldReceive('generateQuestions')
            ->atLeast()->once()
            ->andReturnUsing(function ($documents, $spec) use (&$seen) {
                $seen ??= $spec;

                return ['model' => 'test-model', 'language' => 'Azerbaijani', 'questions' => []];
            });

        (new GenerateExamJob($set->id, 'Azerbaijani'))->handle($ai);

        $this->assertTrue($seen['use_passage']);
        $this->assertSame('Teacher text.', $seen['passage_text']);
        $this->assertSame(2, $seen['passage_count']);
    }

    /**
     * Run one generation against a faked OpenRouter and return the request body
     * the service built, so the prompt itself can be asserted on.
     *
     * @return array<string, mixed>
     */
    private function capturePayload(array $spec): array
    {
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);

        Http::fake(['*' => Http::response([
            'model' => 'test-model',
            'choices' => [['message' => ['content' => json_encode([
                'language' => 'English',
                'questions' => [[
                    'type' => 'mcq', 'prompt' => '2+2?', 'passage' => '',
                    'options' => ['3', '4'], 'pairs' => [], 'answer' => '4', 'accept' => [],
                    'explanation' => '', 'bloom' => 'remember', 'difficulty' => 'easy',
                    'standard' => '', 'skill' => 'arithmetic', 'minutes' => 1, 'points' => 1,
                ]],
            ])]]],
        ], 200)]);

        app(OpenRouterService::class)->generateQuestions(collect(), $spec + ['language' => 'English']);

        $captured = null;
        Http::assertSent(function ($request) use (&$captured) {
            $captured = $request->data();

            return true;
        });

        return $captured;
    }
}
