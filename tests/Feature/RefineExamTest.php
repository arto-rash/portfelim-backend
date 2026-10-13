<?php

namespace Tests\Feature;

use App\Jobs\RefineExamJob;
use App\Models\QuestionSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RefineExamTest extends TestCase
{
    use RefreshDatabase;

    private function completedSet(User $teacher): QuestionSet
    {
        $set = QuestionSet::create([
            'user_id' => $teacher->id,
            'title' => 'Tənliklər',
            'language' => 'Azerbaijani',
            'subject' => 'Riyaziyyat',
            'grade' => '7',
            'num_mcq' => 1,
            'num_open' => 1,
            'status' => QuestionSet::STATUS_COMPLETED,
            'credits_spent' => 2,
        ]);

        $set->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => 'Original one',
            'options' => ['a', 'b'], 'answer' => 'a', 'explanation' => '', 'points' => 1,
            'meta' => ['bloom' => 'understand', 'difficulty' => 'easy'],
        ]);
        $set->questions()->create([
            'type' => 'open', 'position' => 2, 'prompt' => 'Original two',
            'options' => [], 'answer' => 'model answer', 'explanation' => '', 'points' => 2,
        ]);

        return $set->fresh();
    }

    /** Fake one refine response carrying the given questions. */
    private function fakeAi(array $questions): void
    {
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);

        $filled = array_map(fn ($q) => array_merge([
            'passage' => '', 'pairs' => [], 'accept' => [], 'explanation' => '',
            'bloom' => 'understand', 'difficulty' => 'easy', 'standard' => '',
            'skill' => '', 'minutes' => 1, 'points' => 1,
        ], $q), $questions);

        Http::fake(['*' => Http::response([
            'model' => 'test-model',
            'choices' => [['message' => ['content' => json_encode(
                ['language' => 'Azerbaijani', 'questions' => $filled],
                JSON_UNESCAPED_UNICODE,
            )]]],
        ])]);
    }

    public function test_refine_claims_the_set_snapshots_it_and_queues_the_job(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'Make question 1 harder'])
            ->assertOk()
            ->assertJsonPath('status', QuestionSet::STATUS_PROCESSING);

        $set->refresh();
        $this->assertSame('Make question 1 harder', $set->refine_instruction);
        // The old questions are kept for undo, and are still on the set itself.
        $this->assertCount(2, $set->previous_questions);
        $this->assertSame('Original one', $set->previous_questions[0]['prompt']);
        $this->assertCount(2, $set->questions);

        Queue::assertPushed(RefineExamJob::class, 1);
    }

    public function test_refine_rejects_a_set_that_never_generated(): void
    {
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);
        $set->update(['status' => QuestionSet::STATUS_FAILED]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'Anything'])
            ->assertStatus(422);
    }

    public function test_a_second_click_cannot_start_a_second_rewrite(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'Harder'])
            ->assertOk();

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'Harder'])
            ->assertStatus(409);

        Queue::assertPushed(RefineExamJob::class, 1);
    }

    public function test_the_job_replaces_the_questions_and_reaches_the_prompt(): void
    {
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);
        $set->update(['status' => QuestionSet::STATUS_PROCESSING]);

        $this->fakeAi([
            ['type' => 'mcq', 'prompt' => 'Rewritten one', 'options' => ['x', 'y'], 'answer' => 'x'],
            ['type' => 'open', 'prompt' => 'Rewritten two', 'options' => [], 'answer' => 'guidance'],
        ]);

        RefineExamJob::dispatchSync($set->id, 'Make them harder', 2);

        $set->refresh()->load('questions');
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertSame(['Rewritten one', 'Rewritten two'], $set->questions->pluck('prompt')->all());
        $this->assertSame([1, 2], $set->questions->pluck('position')->all());

        Http::assertSent(function ($request) {
            $sent = $request->data();
            // The answer-key check after the rewrite is a call of its own.
            if (($sent['response_format']['json_schema']['name'] ?? null) === 'key_check') {
                return false;
            }
            // The instruction and the exam as it stands both reach the model.
            $this->assertStringContainsString('Make them harder', $sent['messages'][1]['content']);
            $this->assertStringContainsString('Original one', $sent['messages'][1]['content']);

            return true;
        });
    }

    public function test_the_right_option_is_not_left_where_the_model_put_it(): void
    {
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);
        $set->update(['status' => QuestionSet::STATUS_PROCESSING]);

        // A model that always writes the answer first, as it tends to.
        $questions = [];
        for ($i = 1; $i <= 40; $i++) {
            $questions[] = ['type' => 'mcq', 'prompt' => "Q{$i}", 'options' => ["right {$i}", 'w1', 'w2', 'w3'], 'answer' => "right {$i}"];
        }
        $questions[] = ['type' => 'mcq', 'prompt' => 'Catch-all', 'options' => ['Hamısı', 'p', 'q', 'r'], 'answer' => 'Hamısı'];
        $this->fakeAi($questions);

        RefineExamJob::dispatchSync($set->id, '41 sual olsun', 2);

        $mcqs = $set->refresh()->questions()->orderBy('position')->get();
        $positions = $mcqs->take(40)->map(fn ($q) => array_search($q->answer, $q->options, true));
        // Still a valid key everywhere, and dealt evenly over A–D: 41 answers
        // (40 here + the catch-all's slot) make 10 or 11 of each letter.
        $this->assertNotContains(false, $positions->all());
        $counts = $positions->countBy();
        $this->assertCount(4, $counts);
        $this->assertGreaterThanOrEqual(9, $counts->min());
        $this->assertLessThanOrEqual(11, $counts->max());
        // "All of the above" stays last, where it reads.
        $this->assertSame('Hamısı', $mcqs->last()->options[3]);
        $this->assertSame('Hamısı', $mcqs->last()->answer);
    }

    public function test_options_written_as_bare_latex_are_marked_as_maths(): void
    {
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);
        $set->update(['status' => QuestionSet::STATUS_PROCESSING]);
        $this->fakeAi([
            ['type' => 'mcq', 'prompt' => 'Kökləri tapın', 'options' => ['x_{1}=2, x_{2}=5', '\\sqrt{9}', 'Kökü yoxdur', '$x=3$'], 'answer' => 'x_{1}=2, x_{2}=5'],
            ['type' => 'mcq', 'prompt' => 'Hansı doğrudur?', 'options' => ['a > 0 olduqda', 'x^2 həmişə müsbətdir', 'Heç biri'], 'answer' => 'Heç biri'],
        ]);

        RefineExamJob::dispatchSync($set->id, 'Hamısı qapalı sual olsun', 2);

        [$roots, $prose] = $set->refresh()->questions()->orderBy('position')->get();
        $this->assertEqualsCanonicalizing(['$x_{1}=2, x_{2}=5$', '$\\sqrt{9}$', 'Kökü yoxdur', '$x=3$'], $roots->options);
        $this->assertSame('$x_{1}=2, x_{2}=5$', $roots->answer);
        $this->assertEqualsCanonicalizing(['a > 0 olduqda', 'x^2 həmişə müsbətdir', 'Heç biri'], $prose->options);
    }

    public function test_asking_for_the_answers_apart_changes_nothing_and_says_so(): void
    {
        Queue::fake();
        config(['services.openrouter.key' => '']);
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);

        foreach (['Sualları ayrı yaz cavabları ayri altinda olmasin', 'Cavabları ayri duzelt', 'сделай без ответов', 'answer key separately'] as $words) {
            foreach ([true, false] as $onlyVariants) {
                $this->actingAs($teacher, 'sanctum')
                    ->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => $words] + ($onlyVariants ? ['only_variants' => true] : []))
                    ->assertOk()
                    ->assertExactJson(['kind' => 'answers_apart']);
            }
        }

        Queue::assertNothingPushed();
        $set->refresh();
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertNull($set->refine_instruction);
        $this->assertSame(50, $teacher->fresh()->credits);
    }

    public function test_changing_which_answer_is_right_is_still_an_edit(): void
    {
        Queue::fake();
        config(['services.openrouter.key' => '']);
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => '1-ci sualın düzgün cavabını dəyiş'])
            ->assertOk()
            ->assertJsonPath('status', QuestionSet::STATUS_PROCESSING);
    }

    public function test_a_rewrite_that_adds_questions_unasked_is_not_kept(): void
    {
        $teacher = User::factory()->create(['credits' => 10]);
        $set = $this->completedSet($teacher);
        $set->update(['status' => QuestionSet::STATUS_PROCESSING, 'previous_questions' => [['type' => 'mcq']]]);
        // Asked twice, it answers with three questions both times.
        $this->fakeAi([
            ['type' => 'mcq', 'prompt' => 'New one', 'options' => ['x', 'y'], 'answer' => 'x'],
            ['type' => 'mcq', 'prompt' => 'New two', 'options' => ['x', 'y'], 'answer' => 'x'],
            ['type' => 'open', 'prompt' => 'New three', 'options' => [], 'answer' => 'g'],
        ]);

        RefineExamJob::dispatchSync($set->id, 'Sualları daha aydın yaz', 2);

        $set->refresh()->load('questions');
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertSame(['Original one', 'Original two'], $set->questions->pluck('prompt')->all());
        $this->assertSame(RefineExamJob::COUNT_KEPT, $set->error_message);
        $this->assertSame(12, $teacher->fresh()->credits, 'refunded');
        // The second try was told to keep the questions as they are.
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'KEEP THE SAME QUESTIONS'));
    }

    public function test_asked_for_more_questions_the_rewrite_may_add_them(): void
    {
        $teacher = User::factory()->create(['credits' => 10]);
        $set = $this->completedSet($teacher);
        $set->update(['status' => QuestionSet::STATUS_PROCESSING]);
        $this->fakeAi([
            ['type' => 'mcq', 'prompt' => 'One', 'options' => ['x', 'y'], 'answer' => 'x'],
            ['type' => 'open', 'prompt' => 'Two', 'options' => [], 'answer' => 'g'],
            ['type' => 'mcq', 'prompt' => 'Three', 'options' => ['x', 'y'], 'answer' => 'x'],
        ]);

        RefineExamJob::dispatchSync($set->id, '1 sual əlavə et', 2);

        $this->assertSame(['One', 'Two', 'Three'], $set->refresh()->load('questions')->questions->pluck('prompt')->all());
    }

    public function test_what_counts_as_asking_for_other_questions(): void
    {
        foreach (['5 sual əlavə et', '3-cü sualı sil', 'hamısı açıq sual olsun', 'убери два вопроса', 'add two matching questions', '20 sual olsun', 'make 10 questions'] as $yes) {
            $this->assertTrue(RefineExamJob::asksForCountOrTypes($yes), $yes);
        }
        foreach (['Cavabları ayri duzelt', '3-cü sualı çətinləşdir', 'rus dilinə tərcümə et', 'make it more difficult', 'nəsil haqqında yaz', 'сделай сложнее'] as $no) {
            $this->assertFalse(RefineExamJob::asksForCountOrTypes($no), $no);
        }
    }

    public function test_a_failed_refine_keeps_the_exam_refunds_and_explains(): void
    {
        $teacher = User::factory()->create(['credits' => 10]);
        $set = $this->completedSet($teacher);
        $set->update(['status' => QuestionSet::STATUS_PROCESSING, 'previous_questions' => [['type' => 'mcq']]]);

        config(['services.openrouter.key' => 'test-key', 'services.openrouter.base_url' => 'https://openrouter.example/api']);
        Http::fake(['*' => Http::response(['error' => ['message' => 'model exploded']], 500)]);

        RefineExamJob::dispatchSync($set->id, 'Break it', 2);

        $set->refresh()->load('questions');
        // Back to a usable exam, not the "generation failed" screen.
        $this->assertSame(QuestionSet::STATUS_COMPLETED, $set->status);
        $this->assertSame(['Original one', 'Original two'], $set->questions->pluck('prompt')->all());
        $this->assertStringContainsString('model exploded', (string) $set->error_message);
        $this->assertNull($set->previous_questions);
        $this->assertSame(12, $teacher->fresh()->credits);
    }

    public function test_undo_puts_the_previous_questions_back_once(): void
    {
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);

        $this->fakeAi([['type' => 'mcq', 'prompt' => 'Rewritten', 'options' => ['x', 'y'], 'answer' => 'x']]);
        $set->update(['status' => QuestionSet::STATUS_PROCESSING, 'previous_questions' => $set->questions->map(fn ($q) => [
            'type' => $q->type, 'prompt' => $q->prompt, 'options' => $q->options,
            'answer' => $q->answer, 'explanation' => '', 'meta' => null, 'points' => $q->points,
        ])->all()]);

        RefineExamJob::dispatchSync($set->id, 'Bir sual saxla, qalanını sil', 0);
        $this->assertSame(['Rewritten'], $set->fresh()->questions->pluck('prompt')->all());

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/undo-refine")
            ->assertOk()
            ->assertJsonPath('can_undo_refine', false);

        $this->assertSame(['Original one', 'Original two'], $set->fresh()->questions->pluck('prompt')->all());

        // Spent: a second undo has nothing to restore.
        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/undo-refine")
            ->assertStatus(422);
    }

    public function test_refine_belongs_to_its_owner(): void
    {
        $teacher = User::factory()->create(['credits' => 50]);
        $set = $this->completedSet($teacher);

        $this->actingAs(User::factory()->create(['credits' => 50]), 'sanctum')
            ->postJson("/api/question-sets/{$set->id}/refine", ['instruction' => 'Mine now'])
            ->assertStatus(404);
    }
}
