<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private User $student;

    private Classroom $classroom;

    private string $groupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();
        $this->student = User::factory()->student()->create();

        $this->classroom = $this->teacher->classrooms()->create([
            'name' => '9A',
            'join_code' => Classroom::generateJoinCode(),
        ]);
        $entry = $this->teacher->rosterStudents()->create([
            'name' => $this->student->name,
            'email' => $this->student->email,
            'linked_user_id' => $this->student->id,
        ]);
        $this->classroom->students()->attach($entry->id);

        $this->groupId = (string) Str::uuid();
        $set = QuestionSet::create([
            'user_id' => $this->teacher->id,
            'group_id' => $this->groupId,
            'variant_number' => 1,
            'purpose' => 'homework',
            'title' => 'HW 1',
            'language' => 'English',
            'num_mcq' => 1,
            'num_open' => 1,
            'status' => 'completed',
            'credits_spent' => 0,
        ]);
        $set->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => '2+2?',
            'options' => ['3', '4'], 'answer' => '4', 'points' => 1,
        ]);
        $set->questions()->create([
            'type' => 'open', 'position' => 2, 'prompt' => 'Explain.',
            'options' => [], 'answer' => 'Model answer', 'points' => 2,
        ]);
    }

    private function shareToClass(array $payload = []): Quiz
    {
        $response = $this->actingAs($this->teacher, 'sanctum')
            ->postJson("/api/groups/{$this->groupId}/share", [
                'classroom_id' => $this->classroom->id,
                ...$payload,
            ])->assertOk();

        return Quiz::findOrFail($response->json('id'));
    }

    public function test_assignments_list_shows_statuses(): void
    {
        $quiz = $this->shareToClass();

        // Open (live, not started).
        $list = $this->actingAs($this->student, 'sanctum')->getJson('/api/student/assignments')->assertOk();
        $this->assertCount(1, $list->json());
        $this->assertSame('open', $list->json('0.status'));
        $this->assertSame('homework', $list->json('0.kind'));
        $this->assertSame('9A', $list->json('0.classroom'));

        // Upcoming (scheduled in the future).
        $quiz->update(['opens_at' => now()->addDay()]);
        $this->assertSame(
            'upcoming',
            $this->actingAs($this->student, 'sanctum')->getJson('/api/student/assignments')->json('0.status'),
        );

        // Closed.
        $quiz->update(['opens_at' => null, 'is_open' => false]);
        $this->assertSame(
            'closed',
            $this->actingAs($this->student, 'sanctum')->getJson('/api/student/assignments')->json('0.status'),
        );
    }

    public function test_submitted_and_graded_statuses_with_totals(): void
    {
        $quiz = $this->shareToClass();

        $start = $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->json();
        $mcqId = collect($start['questions'])->firstWhere('type', 'mcq')['id'];
        $openId = collect($start['questions'])->firstWhere('type', 'open')['id'];

        $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/submit", [
                'token' => $start['token'],
                'answers' => [$mcqId => 1, $openId => 'My essay'],
            ])->assertOk();

        // Submitted (open question ungraded).
        $list = $this->actingAs($this->student, 'sanctum')->getJson('/api/student/assignments')->assertOk();
        $this->assertSame('submitted', $list->json('0.status'));
        $this->assertEquals(1, $list->json('0.total'));
        $this->assertEquals(3, $list->json('0.total_max'));

        // Teacher grades the open question → graded.
        $submissionId = $list->json('0.submission_id');
        $this->actingAs($this->teacher, 'sanctum')
            ->patchJson("/api/quizzes/{$quiz->id}/submissions/{$submissionId}", [
                'grades' => [$openId => 1.5],
            ])->assertOk();

        $list = $this->actingAs($this->student, 'sanctum')->getJson('/api/student/assignments')->assertOk();
        $this->assertSame('graded', $list->json('0.status'));
        $this->assertEquals(2.5, $list->json('0.total'));
    }

    public function test_student_sees_own_submission_detail(): void
    {
        $quiz = $this->shareToClass();

        $start = $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])->json();
        $mcqId = collect($start['questions'])->firstWhere('type', 'mcq')['id'];

        $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/submit", [
                'token' => $start['token'],
                'answers' => [$mcqId => 1],
            ]);

        $submissionId = $this->actingAs($this->student, 'sanctum')
            ->getJson('/api/student/assignments')->json('0.submission_id');

        $detail = $this->actingAs($this->student, 'sanctum')
            ->getJson("/api/student/submissions/{$submissionId}")
            ->assertOk();

        $this->assertSame('HW 1', $detail->json('quiz_title'));
        $mcq = collect($detail->json('questions'))->firstWhere('type', 'mcq');
        $this->assertTrue($mcq['is_correct']);
        $this->assertSame(1, $mcq['correct_index']);
    }

    public function test_hidden_results_gate_detail_and_totals(): void
    {
        $quiz = $this->shareToClass(['show_results' => false]);

        $start = $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])->json();
        $mcqId = collect($start['questions'])->firstWhere('type', 'mcq')['id'];

        $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/submit", [
                'token' => $start['token'],
                'answers' => [$mcqId => 1],
            ]);

        $list = $this->actingAs($this->student, 'sanctum')->getJson('/api/student/assignments')->assertOk();
        $this->assertSame('submitted', $list->json('0.status'));
        $this->assertNull($list->json('0.total'));
        $this->assertNull($list->json('0.submission_id'));

        // Detail is forbidden too (find their submission row id directly).
        $submission = $quiz->submissions()->first();
        $this->actingAs($this->student, 'sanctum')
            ->getJson("/api/student/submissions/{$submission->id}")
            ->assertForbidden();
    }

    public function test_students_cannot_see_others_submissions_or_foreign_assignments(): void
    {
        $quiz = $this->shareToClass();

        $start = $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])->json();
        $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/submit", ['token' => $start['token'], 'answers' => []]);

        $submission = $quiz->submissions()->first();

        $other = User::factory()->student()->create();
        $this->actingAs($other, 'sanctum')
            ->getJson("/api/student/submissions/{$submission->id}")
            ->assertNotFound();
        $this->actingAs($other, 'sanctum')
            ->getJson('/api/student/assignments')
            ->assertOk()
            ->assertJsonCount(0);
    }
}
