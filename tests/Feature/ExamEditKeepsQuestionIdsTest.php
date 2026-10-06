<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Saving the exam editor must not change the ids of questions it kept: quiz
 * answers are stored by question id, so a student who opened the quiz before
 * the teacher saved used to score 0 on answers that were right.
 */
class ExamEditKeepsQuestionIdsTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private QuestionSet $set;

    private Quiz $quiz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $groupId = (string) Str::uuid();
        $this->set = QuestionSet::create([
            'user_id' => $this->teacher->id, 'group_id' => $groupId, 'variant_number' => 1,
            'title' => 'Algorithms', 'language' => 'Azerbaijani', 'num_mcq' => 2, 'num_open' => 0,
            'status' => 'completed', 'credits_spent' => 0,
        ]);
        foreach ([['2+2?', ['3', '4'], '4'], ['3+3?', ['6', '7'], '6'], ['5+5?', ['10', '11'], '10']] as $i => [$prompt, $options, $answer]) {
            $this->set->questions()->create([
                'type' => 'mcq', 'position' => $i + 1, 'prompt' => $prompt,
                'options' => $options, 'answer' => $answer, 'points' => 1,
            ]);
        }
        $this->quiz = Quiz::create([
            'user_id' => $this->teacher->id, 'group_id' => $groupId, 'title' => 'Algorithms quiz',
            'code' => 'KEEPID', 'is_open' => true, 'password_required' => false,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function editorPayload(): array
    {
        return $this->set->questions()->orderBy('position')->get()
            ->map(fn ($q) => [
                'id' => $q->id, 'type' => $q->type, 'prompt' => $q->prompt,
                'options' => $q->options, 'answer' => $q->answer, 'points' => $q->points,
            ])->all();
    }

    public function test_a_student_who_loaded_the_quiz_before_the_save_is_still_graded_correctly(): void
    {
        [$first, $second, $third] = $this->set->questions()->orderBy('position')->pluck('id')->all();
        $start = $this->postJson("/api/public/quiz/{$this->quiz->id}/start", ['name' => 'Kid'])->json();

        // The teacher saves the editor (a typo fix) while the student is answering.
        $payload = $this->editorPayload();
        $payload[0]['prompt'] = '2 + 2 = ?';
        $this->actingAs($this->teacher, 'sanctum')
            ->putJson("/api/question-sets/{$this->set->id}", ['questions' => $payload])
            ->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson("/api/public/quiz/{$this->quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [$first => 1, $second => 0, $third => 0],
        ])->assertOk();

        $this->assertEquals(3, QuizSubmission::where('token', $start['token'])->value('score'));
        $this->assertSame([$first, $second, $third], $this->set->questions()->orderBy('position')->pluck('id')->all());
    }

    public function test_edits_update_in_place_duplicates_and_new_cards_are_created_and_removed_ones_deleted(): void
    {
        [$first, $second, $third] = $this->set->questions()->orderBy('position')->pluck('id')->all();
        [$q1, , $q3] = $this->editorPayload();

        $duplicate = $q1; // a duplicated card arrives with its original's id
        $new = ['type' => 'mcq', 'prompt' => '9+1?', 'options' => ['10', '19'], 'answer' => '10', 'points' => 1];

        $this->actingAs($this->teacher, 'sanctum')
            ->putJson("/api/question-sets/{$this->set->id}", ['questions' => [$q3, $q1, $duplicate, $new]])
            ->assertOk();

        $rows = $this->set->questions()->orderBy('position')->get();
        $this->assertCount(4, $rows);
        $this->assertSame([$third, $first], $rows->take(2)->pluck('id')->all());
        $this->assertSame([1, 2, 3, 4], $rows->pluck('position')->all());
        $this->assertNotContains($rows[2]->id, [$first, $second, $third]);
        $this->assertSame('2+2?', $rows[2]->prompt);
        $this->assertDatabaseMissing('questions', ['id' => $second]);
    }

    public function test_an_id_from_another_exam_is_treated_as_a_new_question(): void
    {
        $other = QuestionSet::create([
            'user_id' => User::factory()->create()->id, 'group_id' => (string) Str::uuid(), 'variant_number' => 1,
            'title' => 'Not yours', 'language' => 'English', 'num_mcq' => 1, 'num_open' => 0,
            'status' => 'completed', 'credits_spent' => 0,
        ]);
        $foreign = $other->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => 'Theirs', 'options' => ['a', 'b'], 'answer' => 'a', 'points' => 1,
        ]);

        $this->actingAs($this->teacher, 'sanctum')
            ->putJson("/api/question-sets/{$this->set->id}", ['questions' => [
                ['id' => $foreign->id, 'type' => 'mcq', 'prompt' => 'Mine', 'options' => ['x', 'y'], 'answer' => 'x', 'points' => 1],
            ]])
            ->assertOk();

        $this->assertSame('Theirs', $foreign->fresh()->prompt);
        $this->assertSame(['Mine'], $this->set->questions()->pluck('prompt')->all());
    }
}
