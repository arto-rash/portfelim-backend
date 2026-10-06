<?php

namespace Tests\Feature;

use App\Jobs\GenerateExamJob;
use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssessmentEngineTest extends TestCase
{
    use RefreshDatabase;

    // ---- store(): blueprint flow ----

    public function test_store_accepts_counts_map_and_persists_blueprint(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Tənliklər',
            'language' => 'Azerbaijani',
            'subject' => 'Riyaziyyat',
            'grade' => '6',
            'curriculum' => 'Azerbaijani national curriculum',
            'assessment_type' => 'formative',
            'difficulty' => 'medium',
            'counts' => ['mcq' => 3, 'true_false' => 2, 'fill_blank' => 1, 'matching' => 1, 'ordering' => 1, 'open' => 2],
            'bloom' => ['remember' => 20, 'understand' => 30, 'apply' => 30, 'analyze' => 20],
            'use_passage' => true,
        ])->assertCreated();

        Queue::assertPushed(GenerateExamJob::class, 1);

        $set = QuestionSet::firstOrFail();
        $this->assertSame('formative', $set->assessment_type);
        $this->assertSame('medium', $set->difficulty);
        $this->assertSame(['mcq' => 3, 'true_false' => 2, 'fill_blank' => 1, 'matching' => 1, 'ordering' => 1, 'open' => 2], $set->blueprint['counts']);
        $this->assertTrue($set->blueprint['use_passage']);
        $this->assertSame(3, $set->num_mcq);
        $this->assertSame(2, $set->num_open);
        // 10 questions × 1 credit reserved.
        $this->assertSame(40, $teacher->fresh()->credits);
    }

    public function test_store_legacy_num_pair_still_works(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 50]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Legacy',
            'language' => 'English',
            'num_mcq' => 4,
            'num_open' => 2,
        ])->assertCreated();

        $set = QuestionSet::firstOrFail();
        $this->assertSame(['mcq' => 4, 'open' => 2], $set->blueprint['counts']);
        $this->assertSame(44, $teacher->fresh()->credits);
    }

    public function test_store_rejects_zero_and_oversized_totals(): void
    {
        Queue::fake();
        $teacher = User::factory()->create(['credits' => 500]);

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Empty', 'language' => 'English', 'counts' => ['mcq' => 0],
        ])->assertUnprocessable();

        $this->actingAs($teacher, 'sanctum')->postJson('/api/question-sets', [
            'title' => 'Huge', 'language' => 'English', 'counts' => ['mcq' => 30, 'open' => 30],
        ])->assertUnprocessable();

        Queue::assertNothingPushed();
    }

    // ---- quiz flow with the new types ----

    /** @return array{quiz: Quiz, set: QuestionSet, q: array<string, Question>} */
    private function makeMixedQuiz(): array
    {
        $teacher = User::factory()->create(['credits' => 10]);
        $groupId = (string) Str::uuid();

        $set = QuestionSet::create([
            'user_id' => $teacher->id,
            'group_id' => $groupId,
            'variant_number' => 1,
            'title' => 'Mixed exam',
            'language' => 'English',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => 'completed',
            'credits_spent' => 0,
        ]);

        $q = [];
        $q['tf'] = $set->questions()->create([
            'type' => 'true_false', 'position' => 1, 'prompt' => 'The sky is blue.',
            'options' => ['True', 'False'], 'answer' => 'True', 'points' => 2,
        ]);
        $q['fill'] = $set->questions()->create([
            'type' => 'fill_blank', 'position' => 2, 'prompt' => 'Water boils at ____ °C.',
            'options' => [], 'answer' => '100', 'points' => 2,
            'meta' => ['accept' => ['one hundred']],
        ]);
        $q['match'] = $set->questions()->create([
            'type' => 'matching', 'position' => 3, 'prompt' => 'Match the capitals.',
            'options' => [
                ['l' => 'Azerbaijan', 'r' => 'Baku'],
                ['l' => 'France', 'r' => 'Paris'],
                ['l' => 'Japan', 'r' => 'Tokyo'],
                ['l' => 'Egypt', 'r' => 'Cairo'],
            ],
            'answer' => '', 'points' => 4,
        ]);
        $q['order'] = $set->questions()->create([
            'type' => 'ordering', 'position' => 4, 'prompt' => 'Order the numbers ascending.',
            'options' => ['one', 'two', 'three'], 'answer' => '', 'points' => 3,
        ]);

        $quiz = Quiz::create([
            'user_id' => $teacher->id,
            'group_id' => $groupId,
            'title' => 'Mixed quiz',
            'code' => 'MIX123',
            'is_open' => true,
            'password_required' => false,
            'show_results' => true,
        ]);

        return ['quiz' => $quiz, 'set' => $set, 'q' => $q];
    }

    public function test_start_payload_shuffles_and_never_leaks_answers(): void
    {
        ['quiz' => $quiz, 'q' => $q] = $this->makeMixedQuiz();

        $payload = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])
            ->assertOk()
            ->json();

        $byId = collect($payload['questions'])->keyBy('id');

        // Matching: left column canonical, right column shuffled r-texts.
        $match = $byId[$q['match']->id];
        $this->assertSame(['Azerbaijan', 'France', 'Japan', 'Egypt'], $match['left']);
        $this->assertEqualsCanonicalizing(['Baku', 'Paris', 'Tokyo', 'Cairo'], $match['options']);
        $shuffle = $q['match']->shuffledIndexes(4);
        $expected = array_map(fn ($i) => ['Baku', 'Paris', 'Tokyo', 'Cairo'][$i], $shuffle);
        $this->assertSame($expected, $match['options']);

        // Ordering: shuffled items, never the canonical order key.
        $order = $byId[$q['order']->id];
        $this->assertEqualsCanonicalizing(['one', 'two', 'three'], $order['options']);

        // No correct answers anywhere in the payload.
        foreach ($payload['questions'] as $question) {
            $this->assertArrayNotHasKey('answer', $question);
            $this->assertArrayNotHasKey('meta', $question);
        }
    }

    public function test_submit_grades_every_auto_type_with_partial_credit(): void
    {
        ['quiz' => $quiz, 'q' => $q] = $this->makeMixedQuiz();

        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])->json();

        $matchShuffle = $q['match']->shuffledIndexes(4);
        $displayOf = array_flip($matchShuffle); // canonical -> display position
        $orderShuffle = $q['order']->shuffledIndexes(3);
        $orderDisplayOf = array_flip($orderShuffle);

        // tf correct (index of 'True'), fill correct via accept-list + casing,
        // matching 3 of 4 correct (swap the last two), ordering fully correct.
        $matchAnswer = [$displayOf[0], $displayOf[1], $displayOf[3], $displayOf[2]];
        $orderAnswer = [$orderDisplayOf[0], $orderDisplayOf[1], $orderDisplayOf[2]];

        $result = $this->postJson("/api/public/quiz/{$quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [
                $q['tf']->id => 0,
                $q['fill']->id => '  One   Hundred ',
                $q['match']->id => $matchAnswer,
                $q['order']->id => $orderAnswer,
            ],
        ])->assertOk()->json();

        // 2 (tf) + 2 (fill) + 2 of 4 (matching: 2 pairs right after the swap) + 3 (ordering)
        $this->assertSame(9.0, (float) $result['score']);
        $this->assertSame(11, $result['max_score']);
    }

    public function test_fill_blank_rejects_wrong_text(): void
    {
        ['quiz' => $quiz, 'q' => $q] = $this->makeMixedQuiz();
        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])->json();

        $result = $this->postJson("/api/public/quiz/{$quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [$q['fill']->id => 'ninety'],
        ])->assertOk()->json();

        $this->assertSame(0.0, (float) $result['score']);
    }

    public function test_teacher_submission_detail_reports_new_types(): void
    {
        ['quiz' => $quiz, 'q' => $q] = $this->makeMixedQuiz();
        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])->json();

        $displayOf = array_flip($q['match']->shuffledIndexes(4));
        $this->postJson("/api/public/quiz/{$quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [
                $q['tf']->id => 0,
                $q['match']->id => [$displayOf[0], $displayOf[1], $displayOf[2], $displayOf[3]],
            ],
        ])->assertOk();

        $submission = QuizSubmission::firstOrFail();
        $detail = $this->actingAs($quiz->user, 'sanctum')
            ->getJson("/api/quizzes/{$quiz->id}/submissions/{$submission->id}")
            ->assertOk()
            ->json();

        $byId = collect($detail['questions'])->keyBy('id');

        $this->assertTrue($byId[$q['tf']->id]['is_correct']);
        $this->assertSame(2.0, (float) $byId[$q['tf']->id]['earned']);

        $match = $byId[$q['match']->id];
        $this->assertSame(['Baku', 'Paris', 'Tokyo', 'Cairo'], $match['correct_list']);
        $this->assertSame(['Baku', 'Paris', 'Tokyo', 'Cairo'], $match['student_list']);
        $this->assertTrue($match['is_correct']);

        // Unanswered questions report null correctness, zero earned.
        $this->assertNull($byId[$q['fill']->id]['is_correct']);
        $this->assertSame(0.0, (float) $byId[$q['fill']->id]['earned']);
    }

    // ---- editor round-trip ----

    public function test_update_round_trips_new_types_meta_and_passage(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create([
            'user_id' => $teacher->id,
            'title' => 'Editable',
            'language' => 'English',
            'num_mcq' => 0,
            'num_open' => 0,
            'status' => 'completed',
            'credits_spent' => 0,
        ]);

        $this->actingAs($teacher, 'sanctum')->putJson("/api/question-sets/{$set->id}", [
            'questions' => [
                [
                    'type' => 'matching',
                    'prompt' => 'Match!',
                    'options' => [['l' => 'A', 'r' => '1'], ['l' => 'B', 'r' => '2']],
                    'answer' => '',
                    'meta' => ['bloom' => 'understand', 'difficulty' => 'easy', 'standard' => '6.1.2.', 'minutes' => 3],
                    'points' => 2,
                ],
                [
                    'type' => 'fill_blank',
                    'prompt' => 'H2O is ____.',
                    'passage' => 'A short science passage.',
                    'options' => [],
                    'answer' => 'water',
                    'meta' => ['accept' => ['H2O']],
                    'points' => 1,
                ],
            ],
        ])->assertOk();

        $questions = $set->fresh()->questions;
        $this->assertSame('matching', $questions[0]->type);
        $this->assertSame([['l' => 'A', 'r' => '1'], ['l' => 'B', 'r' => '2']], $questions[0]->options);
        // "standard" and "minutes" are retired: an old client sending them is ignored.
        $this->assertSame(['bloom' => 'understand', 'difficulty' => 'easy'], $questions[0]->meta);
        $this->assertSame('fill_blank', $questions[1]->type);
        $this->assertSame('A short science passage.', $questions[1]->passage);
        $this->assertSame(['H2O'], $questions[1]->meta['accept']);
    }

    public function test_retire_migration_clears_stored_standard_and_minutes(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create([
            'user_id' => $teacher->id, 'title' => 'Old', 'language' => 'English',
            'num_mcq' => 1, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0,
            'previous_questions' => [['type' => 'mcq', 'prompt' => 'Was?', 'meta' => ['bloom' => 'apply', 'minutes' => 4]]],
        ]);
        $q = $set->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => '2+2?', 'options' => ['3', '4'], 'answer' => '4', 'points' => 1,
            'meta' => ['bloom' => 'remember', 'standard' => '6.1.2.', 'minutes' => 2],
        ]);
        $bare = $set->questions()->create([
            'type' => 'mcq', 'position' => 2, 'prompt' => '3+3?', 'options' => ['6', '7'], 'answer' => '6', 'points' => 1,
            'meta' => ['standard' => '6.1.3.'],
        ]);

        (require database_path('migrations/2026_10_06_120000_retire_question_standard_and_minutes.php'))->up();

        $this->assertSame(['bloom' => 'remember'], $q->fresh()->meta);
        $this->assertNull($bare->fresh()->meta);
        $this->assertSame(['bloom' => 'apply'], $set->fresh()->previous_questions[0]['meta']);
    }

    public function test_update_rejects_unknown_type(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create([
            'user_id' => $teacher->id, 'title' => 'X', 'language' => 'English',
            'num_mcq' => 0, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0,
        ]);

        $this->actingAs($teacher, 'sanctum')->putJson("/api/question-sets/{$set->id}", [
            'questions' => [[
                'type' => 'drag_drop', 'prompt' => 'Nope', 'options' => [], 'answer' => '',
            ]],
        ])->assertUnprocessable();
    }

    // ---- share settings: ai_grading must survive a re-share on modal open ----

    public function test_reshare_preserves_ai_grading_unless_explicitly_changed(): void
    {
        $teacher = User::factory()->create();
        $groupId = (string) Str::uuid();
        QuestionSet::create([
            'user_id' => $teacher->id, 'group_id' => $groupId, 'variant_number' => 1,
            'title' => 'X', 'language' => 'English', 'num_mcq' => 0, 'num_open' => 1,
            'status' => 'completed', 'credits_spent' => 0,
        ]);

        $share = fn (array $body) => $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/groups/{$groupId}/share", $body);

        $share(['ai_grading' => true])->assertOk()->assertJsonPath('ai_grading', true);
        // Re-opening the share dialog re-shares WITHOUT ai_grading (the frontend
        // now sends null) — the saved value must be preserved, not reset.
        $share(['show_results' => true])->assertOk()->assertJsonPath('ai_grading', true);
        $share(['ai_grading' => null])->assertOk()->assertJsonPath('ai_grading', true);
        // Only an explicit false turns it off.
        $share(['ai_grading' => false])->assertOk()->assertJsonPath('ai_grading', false);
    }

    // ---- LaTeX escape repair (the "red raw LaTeX" bug) ----

    public function test_generation_repairs_under_escaped_latex(): void
    {
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);

        // Inner structured-output JSON exactly as an under-escaping model emits
        // it: single-backslash LaTeX. PHP single quotes keep \f \t etc. literal,
        // so this string reaches decodeJson byte-for-byte like the real wire.
        $inner = '{"language":"English","questions":[{"type":"mcq",'
            .'"prompt":"$KE = \frac{mv^2}{2}$?",'
            .'"passage":"",'
            .'"options":["$\sqrt{4}=2$","$5 \times 3$","$\alpha$","$\beta$"],'
            .'"pairs":[],'
            .'"answer":"$\sqrt{4}=2$",'
            .'"accept":[],'
            .'"explanation":"$\neq$ and $\rho$",'
            .'"bloom":"understand","difficulty":"medium","standard":"6.1.2.",'
            .'"skill":"algebra","minutes":2,"points":1}]}';

        Http::fake([
            '*' => Http::response([
                'model' => 'test-model',
                'choices' => [['message' => ['content' => $inner]]],
            ], 200),
        ]);

        $result = app(OpenRouterService::class)->generateQuestions(collect(), [
            'language' => 'English',
            'counts' => ['mcq' => 1],
        ]);

        $q = $result['questions'][0];
        $this->assertSame('$KE = \frac{mv^2}{2}$?', $q['prompt']);
        $this->assertSame('$\sqrt{4}=2$', $q['answer']);
        $this->assertContains('$5 \times 3$', $q['options']);
        $this->assertContains('$\alpha$', $q['options']);
        $this->assertStringContainsString('\neq', $q['explanation']);
        $this->assertStringContainsString('\rho', $q['explanation']);

        // No control character survives anywhere in the normalized question.
        $this->assertDoesNotMatchRegularExpression('/[\x08\x09\x0A\x0C\x0D]/', json_encode($q));
    }

    /**
     * Question 291 in production, verbatim: the model split "She is never late
     * for work." into the wrong order and shipped a key that graded the correct
     * sentence 2/5. Nothing structural could catch it, because a wrong ordering
     * is still a well-formed ordering — so the model is now asked for the
     * assembled sentence as well, and the two are read against each other.
     */
    public function test_generation_drops_an_ordering_key_that_contradicts_its_own_sentence(): void
    {
        $result = $this->generateOne([
            'type' => 'ordering',
            'prompt' => 'Aşağıdakı sözlərdən Present Simple zamanında düzgün cümlə qurun.',
            'options' => ['She', 'never', 'late', 'is', 'for work.'],
            'answer' => 'She is never late for work.',
        ]);

        $this->assertSame([], $result['questions']);
    }

    public function test_generation_keeps_an_ordering_key_that_matches_its_sentence(): void
    {
        $result = $this->generateOne([
            'type' => 'ordering',
            'prompt' => 'Aşağıdakı sözlərdən Present Simple zamanında düzgün cümlə qurun.',
            'options' => ['She', 'is', 'never', 'late', 'for work.'],
            'answer' => 'She is never late for work.',
        ]);

        $this->assertCount(1, $result['questions']);
        $this->assertSame(['She', 'is', 'never', 'late', 'for work.'], $result['questions'][0]['options']);
        // The assembled sentence is scaffolding for the check, not data: ordering
        // questions are graded on option order and store no answer.
        $this->assertSame('', $result['questions'][0]['answer']);
    }

    public function test_ordering_check_tolerates_numbering_and_punctuation_around_the_steps(): void
    {
        $result = $this->generateOne([
            'type' => 'ordering',
            'prompt' => 'Put the steps in order.',
            'options' => ['Boil the water', 'Add the pasta', 'Drain it'],
            'answer' => '1. Boil the water, then 2. add the pasta, and finally 3. drain it.',
        ]);

        $this->assertCount(1, $result['questions']);
    }

    public function test_ordering_survives_a_model_that_omits_the_assembled_sentence(): void
    {
        // Fail open: a model ignoring the new field leaves us where we were,
        // whereas dropping every ordering question would be the worse bug.
        $result = $this->generateOne([
            'type' => 'ordering',
            'prompt' => 'Put the steps in order.',
            'options' => ['First', 'Second', 'Third'],
            'answer' => '',
        ]);

        $this->assertCount(1, $result['questions']);
    }

    /** One faked generation call returning a single question. */
    private function generateOne(array $question): array
    {
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);

        $payload = json_encode(['language' => 'English', 'questions' => [array_merge([
            'passage' => '',
            'pairs' => [],
            'accept' => [],
            'explanation' => '',
            'bloom' => 'understand',
            'difficulty' => 'easy',
            'standard' => '',
            'skill' => 'grammar',
            'minutes' => 1,
            'points' => 1,
        ], $question)]], JSON_UNESCAPED_UNICODE);

        Http::fake(['*' => Http::response([
            'model' => 'test-model',
            'choices' => [['message' => ['content' => $payload]]],
        ], 200)]);

        return app(OpenRouterService::class)->generateQuestions(collect(), [
            'language' => 'English',
            'counts' => ['ordering' => 1],
        ]);
    }

    public function test_theory_practice_balance_persists_and_reaches_the_prompt(): void
    {
        Queue::fake([GenerateExamJob::class]);
        $teacher = User::factory()->create(['credits' => 20]);

        // 0 is a real choice — "fully theoretical" — and must survive the
        // blueprint's array_filter.
        $id = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/question-sets', [
                'title' => 'Nəzəri imtahan',
                'language' => 'Azerbaijani',
                'counts' => ['mcq' => 5],
                'practice_pct' => 0,
            ])
            ->assertCreated()
            ->json('variants.0.id');

        $this->assertSame(0, QuestionSet::find($id)->blueprint['practice_pct']);

        // Out of range: refused, not clamped silently.
        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/question-sets', [
                'title' => 'x', 'language' => 'Azerbaijani',
                'counts' => ['mcq' => 5], 'practice_pct' => 150,
            ])->assertStatus(422);

        // Absent: the blueprint simply has no key — the model decides.
        $id2 = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/question-sets', [
                'title' => 'y', 'language' => 'Azerbaijani', 'counts' => ['mcq' => 5],
            ])->assertCreated()->json('variants.0.id');
        $this->assertArrayNotHasKey('practice_pct', QuestionSet::find($id2)->blueprint);
    }

    public function test_the_balance_rule_lands_in_the_system_prompt(): void
    {
        config([
            'services.openrouter.key' => 'test-key',
            'services.openrouter.model' => 'test-model',
            'services.openrouter.base_url' => 'https://openrouter.example/api',
        ]);
        Http::fake(['*' => Http::response([
            'model' => 'test-model',
            'choices' => [['message' => ['content' => '{"language":"Azerbaijani","questions":[]}']]],
        ], 200)]);

        try {
            app(OpenRouterService::class)->generateQuestions(collect(), [
                'language' => 'Azerbaijani',
                'counts' => ['mcq' => 5],
                'practice_pct' => 70,
            ]);
        } catch (\RuntimeException) {
            // Empty question list throws after the request — the request is
            // what this test is about.
        }

        Http::assertSent(function ($request) {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, '~30% theoretical') && str_contains($system, '~70% practical');
        });
    }

    // ---- exports smoke ----

    public function test_pdf_and_docx_export_render_mixed_sets(): void
    {
        ['set' => $set, 'quiz' => $quiz] = $this->makeMixedQuiz();

        $this->actingAs($quiz->user, 'sanctum')
            ->get("/api/question-sets/{$set->id}/pdf/test")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($quiz->user, 'sanctum')
            ->get("/api/question-sets/{$set->id}/pdf/answers")
            ->assertOk();

        $this->actingAs($quiz->user, 'sanctum')
            ->get("/api/question-sets/{$set->id}/docx/test")
            ->assertOk();
    }
}
