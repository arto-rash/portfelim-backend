<?php

namespace Tests\Feature;

use App\Jobs\GradeOpenAnswersJob;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class AiGradingTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Quiz $quiz;

    private int $openId;

    private int $mcqId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['credits.grading_cost_per_submission' => 1]);

        $this->teacher = User::factory()->create(['credits' => 10]);

        $groupId = (string) Str::uuid();
        $set = QuestionSet::create([
            'user_id' => $this->teacher->id,
            'group_id' => $groupId,
            'variant_number' => 1,
            'title' => 'Essay exam',
            'language' => 'English',
            'num_mcq' => 1,
            'num_open' => 1,
            'status' => 'completed',
            'credits_spent' => 0,
        ]);
        $this->mcqId = $set->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => '2+2?',
            'options' => ['3', '4'], 'answer' => '4', 'points' => 1,
        ])->id;
        $this->openId = $set->questions()->create([
            'type' => 'open', 'position' => 2, 'prompt' => 'Explain photosynthesis.',
            'options' => [], 'answer' => 'Plants convert light to energy.', 'points' => 4,
        ])->id;

        $this->quiz = Quiz::create([
            'user_id' => $this->teacher->id,
            'group_id' => $groupId,
            'title' => 'Essay quiz',
            'code' => 'AIQUIZ',
            'is_open' => true,
            'password_required' => false,
            'ai_grading' => true,
        ]);
    }

    private function submitAttempt(string $openAnswer = 'Light becomes sugar.'): QuizSubmission
    {
        $start = $this->postJson("/api/public/quiz/{$this->quiz->id}/start", ['name' => 'Kid'])->json();
        $this->postJson("/api/public/quiz/{$this->quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [$this->mcqId => 1, $this->openId => $openAnswer],
        ])->assertOk();

        return QuizSubmission::where('token', $start['token'])->firstOrFail();
    }

    public function test_submission_queues_ai_grading_and_job_stores_clamped_grades_and_charges_once(): void
    {
        Queue::fake([GradeOpenAnswersJob::class]);
        $submission = $this->submitAttempt();

        Queue::assertPushed(GradeOpenAnswersJob::class, 1);
        $this->assertSame(QuizSubmission::AI_QUEUED, $submission->ai_grade_status);

        // Model tries to over-award (9 > 4 max) — server clamps.
        $this->mock(OpenRouterService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gradeOpenAnswers')->once()->andReturn([
                'model' => 'test-model',
                'grades' => [$this->openId => 9.0],
                'feedback' => [$this->openId => 'Good understanding of the light reaction.'],
            ]);
        });

        (new GradeOpenAnswersJob($submission->id))->handle(app(OpenRouterService::class));

        $submission->refresh();
        $this->assertSame(QuizSubmission::AI_DONE, $submission->ai_grade_status);
        $this->assertEquals(4.0, $submission->ai_grades[$this->openId]);
        $this->assertSame(9, $this->teacher->fresh()->credits); // charged exactly 1

        // Running the job again is a no-op (status guard) — no double charge.
        (new GradeOpenAnswersJob($submission->id))->handle(app(OpenRouterService::class));
        $this->assertSame(9, $this->teacher->fresh()->credits);

        // Totals use the AI grade; fully graded on pure AI grades.
        $totals = $submission->fresh()->load('questionSet.questions')->totals();
        $this->assertEquals(5.0, $totals['total']); // 1 MCQ + 4 AI
        $this->assertTrue($totals['fully_graded']);
    }

    public function test_teacher_override_wins_over_ai_grade(): void
    {
        Queue::fake([GradeOpenAnswersJob::class]);
        $submission = $this->submitAttempt();
        $submission->update([
            'ai_grades' => [$this->openId => 4.0],
            'ai_feedback' => [$this->openId => 'Great.'],
            'ai_grade_status' => QuizSubmission::AI_DONE,
        ]);

        $this->actingAs($this->teacher, 'sanctum')
            ->patchJson("/api/quizzes/{$this->quiz->id}/submissions/{$submission->id}", [
                'grades' => [$this->openId => 2],
            ])
            ->assertOk()
            ->assertJsonPath('total', 3); // 1 MCQ + 2 teacher (overrides 4 AI)

        $detail = $this->actingAs($this->teacher, 'sanctum')
            ->getJson("/api/quizzes/{$this->quiz->id}/submissions/{$submission->id}")
            ->assertOk();

        $open = collect($detail->json('questions'))->firstWhere('type', 'open');
        $this->assertEquals(2, $open['awarded']);
        $this->assertEquals(4, $open['ai_score']);
        $this->assertEquals(2, $open['effective']);
        $this->assertSame('Great.', $open['ai_feedback']);
    }

    public function test_insufficient_credits_skips_dispatch_silently(): void
    {
        Queue::fake([GradeOpenAnswersJob::class]);
        $this->teacher->update(['credits' => 0]);

        $submission = $this->submitAttempt();

        Queue::assertNothingPushed();
        $this->assertNull($submission->ai_grade_status);
    }

    public function test_ai_grading_off_or_no_open_answer_skips_dispatch(): void
    {
        Queue::fake([GradeOpenAnswersJob::class]);

        // Toggle off.
        $this->quiz->update(['ai_grading' => false]);
        $this->submitAttempt();
        Queue::assertNothingPushed();

        // On, but the student left the open question empty.
        $this->quiz->update(['ai_grading' => true]);
        $start = $this->postJson("/api/public/quiz/{$this->quiz->id}/start", ['name' => 'Kid 2'])->json();
        $this->postJson("/api/public/quiz/{$this->quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [$this->mcqId => 1, $this->openId => '   '],
        ])->assertOk();
        Queue::assertNothingPushed();
    }

    public function test_failure_marks_failed_without_charging_and_can_retry(): void
    {
        Queue::fake([GradeOpenAnswersJob::class]);
        $submission = $this->submitAttempt();

        $this->mock(OpenRouterService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gradeOpenAnswers')->once()->andThrow(new \RuntimeException('AI down'));
        });

        (new GradeOpenAnswersJob($submission->id))->handle(app(OpenRouterService::class));

        $submission->refresh();
        $this->assertSame(QuizSubmission::AI_FAILED, $submission->ai_grade_status);
        $this->assertSame(10, $this->teacher->fresh()->credits); // no charge

        // Teacher can re-queue.
        $this->actingAs($this->teacher, 'sanctum')
            ->postJson("/api/quizzes/{$this->quiz->id}/submissions/{$submission->id}/ai-grade")
            ->assertOk()
            ->assertJsonPath('ai_grade_status', 'queued');
    }

    public function test_student_sees_feedback_only_when_results_visible(): void
    {
        Queue::fake([GradeOpenAnswersJob::class]);

        // Make it a class share so the student is linked + one attempt.
        $student = User::factory()->student()->create();
        $classroom = $this->teacher->classrooms()->create([
            'name' => '9A',
            'join_code' => \App\Models\Classroom::generateJoinCode(),
        ]);
        $entry = $this->teacher->rosterStudents()->create([
            'name' => $student->name, 'email' => $student->email, 'linked_user_id' => $student->id,
        ]);
        $classroom->students()->attach($entry->id);
        $this->quiz->update(['classroom_id' => $classroom->id]);

        $start = $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$this->quiz->id}/start", [])->json();
        $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$this->quiz->id}/submit", [
                'token' => $start['token'],
                'answers' => [$this->mcqId => 1, $this->openId => 'Sun makes food.'],
            ]);

        $submission = QuizSubmission::where('token', $start['token'])->firstOrFail();
        $submission->update([
            'ai_grades' => [$this->openId => 3.0],
            'ai_feedback' => [$this->openId => 'Nice intuition, mention chlorophyll.'],
            'ai_grade_status' => QuizSubmission::AI_DONE,
        ]);

        $detail = $this->actingAs($student, 'sanctum')
            ->getJson("/api/student/submissions/{$submission->id}")
            ->assertOk();

        $open = collect($detail->json('questions'))->firstWhere('type', 'open');
        $this->assertEquals(3, $open['awarded']);
        $this->assertSame('Nice intuition, mention chlorophyll.', $open['feedback']);

        // Hide results → detail is gated.
        $this->quiz->update(['show_results' => false]);
        $this->actingAs($student, 'sanctum')
            ->getJson("/api/student/submissions/{$submission->id}")
            ->assertForbidden();
    }
}
