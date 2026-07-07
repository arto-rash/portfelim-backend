<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentQuizHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Quiz $quiz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();

        $groupId = (string) Str::uuid();
        $set = QuestionSet::create([
            'user_id' => $this->teacher->id,
            'group_id' => $groupId,
            'variant_number' => 1,
            'title' => 'Test exam',
            'language' => 'English',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => 'completed',
            'credits_spent' => 0,
        ]);
        $set->questions()->create([
            'type' => 'mcq',
            'position' => 1,
            'prompt' => '2+2?',
            'options' => ['3', '4'],
            'answer' => '4',
            'points' => 1,
        ]);

        $this->quiz = Quiz::create([
            'user_id' => $this->teacher->id,
            'group_id' => $groupId,
            'title' => 'Test quiz',
            'code' => 'ABC123',
            'is_open' => true,
        ]);
    }

    private function startQuiz(): array
    {
        return $this->postJson("/api/public/quiz/{$this->quiz->id}/start", [
            'name' => 'Kid',
            'password' => 'ABC123',
        ])->assertOk()->json();
    }

    public function test_anonymous_flow_unchanged_and_user_id_null(): void
    {
        $start = $this->startQuiz();

        $this->postJson("/api/public/quiz/{$this->quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [$start['questions'][0]['id'] => 1],
        ])->assertOk()->assertJsonPath('score', 1);

        $this->assertNull(QuizSubmission::first()->user_id);
    }

    public function test_logged_in_student_submission_is_attributed(): void
    {
        $student = User::factory()->student()->create();

        $this->actingAs($student, 'sanctum');
        $start = $this->startQuiz();

        $this->assertSame($student->id, QuizSubmission::first()->user_id);

        $this->postJson("/api/public/quiz/{$this->quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [$start['questions'][0]['id'] => 1],
        ])->assertOk();

        $overview = $this->getJson('/api/student/overview')->assertOk();
        $this->assertCount(1, $overview->json('submissions'));
        $this->assertSame('Test quiz', $overview->json('submissions.0.quiz_title'));
        $this->assertSame(1, $overview->json('submissions.0.score'));
    }

    public function test_overview_shows_upcoming_linked_lessons_only(): void
    {
        $student = User::factory()->student()->create(['email' => 'kid@example.com']);

        // Linked roster entry with an upcoming weekly lesson.
        $this->actingAs($this->teacher, 'sanctum')
            ->postJson('/api/roster', ['name' => 'Kid', 'email' => 'kid@example.com'])
            ->assertCreated();
        $entry = $this->teacher->rosterStudents()->first();
        $this->teacher->lessons()->create([
            'roster_student_id' => $entry->id,
            'title' => 'Weekly math',
            'starts_at' => now()->addDay()->setTime(15, 0),
            'ends_at' => now()->addDay()->setTime(16, 0),
            'recurs_weekly' => true,
        ]);

        // Unlinked roster entry lesson must NOT appear.
        $other = $this->teacher->rosterStudents()->create(['name' => 'Other kid']);
        $this->teacher->lessons()->create([
            'roster_student_id' => $other->id,
            'title' => 'Other lesson',
            'starts_at' => now()->addDays(2)->setTime(15, 0),
            'ends_at' => now()->addDays(2)->setTime(16, 0),
        ]);

        $overview = $this->actingAs($student, 'sanctum')->getJson('/api/student/overview')->assertOk();

        $titles = array_column($overview->json('lessons'), 'title');
        $this->assertContains('Weekly math', $titles);
        $this->assertNotContains('Other lesson', $titles);
        // Weekly lesson appears at least twice inside the 14-day window.
        $this->assertGreaterThanOrEqual(2, count($titles));
    }

    public function test_overview_is_student_only(): void
    {
        $this->actingAs($this->teacher, 'sanctum')->getJson('/api/student/overview')->assertForbidden();

        $staff = User::factory()->staff()->create();
        $this->actingAs($staff, 'sanctum')->getJson('/api/student/overview')->assertForbidden();
    }
}
