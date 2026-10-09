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
 * Fair online quizzes: each student's own order of choices and questions,
 * graded in the question's own order; one attempt; resuming instead of
 * restarting the clock; what the page noticed, kept for the teacher.
 */
class FairQuizTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private QuestionSet $set;

    private string $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();
        $this->group = (string) Str::uuid();
        $this->set = QuestionSet::create([
            'user_id' => $this->teacher->id, 'group_id' => $this->group, 'variant_number' => 1,
            'title' => 'Fair', 'language' => 'English', 'num_mcq' => 4, 'num_open' => 0,
            'status' => 'completed', 'credits_spent' => 0,
        ]);
        $this->set->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => 'Capital of Azerbaijan?', 'options' => ['Gəncə', 'Bakı', 'Şəki', 'Quba'], 'answer' => 'Bakı', 'points' => 1]);
        $this->set->questions()->create(['type' => 'mcq', 'position' => 2, 'prompt' => 'Even numbers?', 'options' => ['2', '4', '6', 'Yuxarıdakıların hamısı'], 'answer' => 'Yuxarıdakıların hamısı', 'points' => 1]);
        $this->set->questions()->create(['type' => 'true_false', 'position' => 3, 'prompt' => 'The sky is blue.', 'options' => ['Doğru', 'Yanlış'], 'answer' => 'Doğru', 'points' => 1]);
        $this->set->questions()->create(['type' => 'mcq', 'position' => 4, 'prompt' => '3 × 3?', 'options' => ['6', '9', '12'], 'answer' => '9', 'points' => 1]);
    }

    private function share(array $options = []): Quiz
    {
        $quiz = $this->actingAs($this->teacher, 'sanctum')
            ->postJson("/api/groups/{$this->group}/share", ['password_required' => false, ...$options])
            ->assertOk()->json();
        $this->app['auth']->forgetGuards();

        return Quiz::findOrFail($quiz['id']);
    }

    /** The right answer for every question, as the student sees the choices. */
    private function rightAnswers(array $questions): array
    {
        $right = ['Capital of Azerbaijan?' => 'Bakı', 'Even numbers?' => 'Yuxarıdakıların hamısı', 'The sky is blue.' => 'Doğru', '3 × 3?' => '9'];
        $answers = [];
        foreach ($questions as $q) {
            $answers[$q['id']] = array_search($right[$q['prompt']], $q['options'], true);
        }

        return $answers;
    }

    public function test_new_shares_shuffle_choices_per_student_and_grade_them_right(): void
    {
        $quiz = $this->share();
        $this->assertTrue($quiz->shuffle_options);

        $seen = [];
        for ($i = 0; $i < 12; $i++) {
            $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => "Student $i"])->assertOk()->json();
            $byPrompt = collect($start['questions'])->keyBy('prompt');
            $seen[] = implode('|', $byPrompt['Capital of Azerbaijan?']['options']);
            // "All of the above" keeps its place; true/false is never turned round.
            $this->assertSame('Yuxarıdakıların hamısı', $byPrompt['Even numbers?']['options'][3]);
            $this->assertSame(['Doğru', 'Yanlış'], $byPrompt['The sky is blue.']['options']);

            $this->postJson("/api/public/quiz/{$quiz->id}/submit", ['token' => $start['token'], 'answers' => $this->rightAnswers($start['questions'])])
                ->assertOk();
            $this->assertEquals(4.0, QuizSubmission::where('token', $start['token'])->value('score'));
        }
        $this->assertGreaterThan(1, count(array_unique($seen)), 'students see different orders');

        // Answers are stored in the question's own order: the teacher's view needs no translating.
        $sub = QuizSubmission::whereNotNull('submitted_at')->first();
        $capital = $this->set->questions()->where('position', 1)->value('id');
        $this->assertSame(1, $sub->answers[$capital]);
    }

    public function test_questions_can_come_in_each_students_own_order(): void
    {
        $quiz = $this->share(['shuffle_questions' => true]);
        $orders = [];
        for ($i = 0; $i < 10; $i++) {
            $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => "S$i"])->json();
            $orders[] = implode(',', array_column($start['questions'], 'id'));
            $this->assertCount(4, $start['questions']);
        }
        $this->assertGreaterThan(1, count(array_unique($orders)));
    }

    public function test_old_quizzes_and_attempts_are_untouched(): void
    {
        $quiz = Quiz::create(['user_id' => $this->teacher->id, 'group_id' => $this->group, 'title' => 'Old', 'code' => 'OLD123', 'is_open' => true, 'password_required' => false]);
        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])->json();
        $this->assertSame(['Gəncə', 'Bakı', 'Şəki', 'Quba'], $start['questions'][0]['options']);
        $this->assertNull(QuizSubmission::where('token', $start['token'])->value('layout'));
    }

    public function test_reopening_the_page_resumes_the_attempt_and_its_clock(): void
    {
        $quiz = $this->share(['duration_minutes' => 20]);
        $first = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Leyla', 'device' => 'dev-1'])->json();
        $this->travel(5)->minutes();
        $again = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Leyla', 'device' => 'dev-1'])->assertOk()->json();

        $this->assertTrue($again['resumed']);
        $this->assertSame($first['token'], $again['token']);
        $this->assertSame($first['deadline_at'], $again['deadline_at']);
        $this->assertSame(array_column($first['questions'], 'options'), array_column($again['questions'], 'options'));
        $this->assertSame(1, QuizSubmission::count());
    }

    public function test_one_attempt_by_browser_and_by_name_until_the_teacher_allows_another(): void
    {
        $quiz = $this->share(['one_attempt' => true]);
        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Əli Məmmədov', 'device' => 'dev-A'])->json();
        $this->postJson("/api/public/quiz/{$quiz->id}/submit", ['token' => $start['token'], 'answers' => []])->assertOk();

        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Someone', 'device' => 'dev-A'])->assertStatus(409)->assertJsonPath('submitted', true);
        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => '  əli   məmmədov ', 'device' => 'dev-B'])->assertStatus(409);
        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Aysel', 'device' => 'dev-C'])->assertOk();

        $sub = QuizSubmission::whereNotNull('submitted_at')->firstOrFail();
        $this->actingAs($this->teacher, 'sanctum')->deleteJson("/api/quizzes/{$quiz->id}/submissions/{$sub->id}")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Əli Məmmədov', 'device' => 'dev-A'])->assertOk();
    }

    public function test_what_the_page_noticed_reaches_the_teacher_kept_to_size(): void
    {
        $quiz = $this->share();
        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Nigar'])->json();
        $events = array_fill(0, 500, ['t' => 12, 'type' => 'leave']);
        $events[] = ['t' => 30, 'type' => 'evil'];
        $this->postJson("/api/public/quiz/{$quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [],
            'integrity' => ['leaves' => 3, 'away_seconds' => 95, 'pastes' => 1, 'fullscreen_exits' => -4, 'events' => $events, 'extra' => 'x'],
        ])->assertOk();

        $results = $this->actingAs($this->teacher, 'sanctum')->getJson("/api/quizzes/{$quiz->id}")->assertOk()->json();
        $integrity = $results['submissions'][0]['integrity'];
        $this->assertSame(3, $integrity['leaves']);
        $this->assertSame(95, $integrity['away_seconds']);
        $this->assertSame(0, $integrity['fullscreen_exits']);
        $this->assertCount(100, $integrity['events']);
        $this->assertArrayNotHasKey('extra', $integrity);
        $this->assertArrayNotHasKey('layout', $results['submissions'][0]);
        $this->assertArrayNotHasKey('token', $results['submissions'][0]);
    }

    public function test_the_teacher_sees_who_is_still_writing(): void
    {
        $quiz = $this->share(['duration_minutes' => 30]);
        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Writing now'])->assertOk();
        $done = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Finished'])->json();
        $this->postJson("/api/public/quiz/{$quiz->id}/submit", ['token' => $done['token'], 'answers' => []])->assertOk();

        $results = $this->actingAs($this->teacher, 'sanctum')->getJson("/api/quizzes/{$quiz->id}")->json();
        $this->assertSame(['Writing now'], array_column($results['writing'], 'student_name'));

        $this->travel(31)->minutes();
        $this->assertSame([], $this->getJson("/api/quizzes/{$quiz->id}")->json('writing'));
    }
}
