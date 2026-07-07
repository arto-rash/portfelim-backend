<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SharePermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private string $groupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();

        $this->groupId = (string) Str::uuid();
        $set = QuestionSet::create([
            'user_id' => $this->teacher->id,
            'group_id' => $this->groupId,
            'variant_number' => 1,
            'title' => 'Algebra exam',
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
    }

    private function makeClassWithStudent(): array
    {
        $classroom = $this->teacher->classrooms()->create([
            'name' => '9A',
            'join_code' => Classroom::generateJoinCode(),
        ]);
        $student = User::factory()->student()->create();
        $entry = $this->teacher->rosterStudents()->create([
            'name' => $student->name,
            'email' => $student->email,
            'linked_user_id' => $student->id,
        ]);
        $classroom->students()->attach($entry->id);

        return [$classroom, $student];
    }

    private function share(array $payload = []): Quiz
    {
        $response = $this->actingAs($this->teacher, 'sanctum')
            ->postJson("/api/groups/{$this->groupId}/share", $payload)
            ->assertOk();

        return Quiz::findOrFail($response->json('id'));
    }

    // ---- Share creation semantics ----

    public function test_link_share_defaults_password_required_and_stays_idempotent(): void
    {
        $quiz = $this->share();
        $this->assertTrue($quiz->password_required);
        $this->assertNull($quiz->classroom_id);
        $this->assertSame('exam', $quiz->kind);

        // Re-sharing the same audience returns the same quiz.
        $again = $this->share();
        $this->assertSame($quiz->id, $again->id);
        $this->assertSame(1, Quiz::count());
    }

    public function test_class_share_defaults_no_password_and_is_separate_from_link_share(): void
    {
        [$classroom] = $this->makeClassWithStudent();

        $link = $this->share();
        $class = $this->share(['classroom_id' => $classroom->id]);

        $this->assertNotSame($link->id, $class->id);
        $this->assertFalse($class->password_required);
        $this->assertSame($classroom->id, $class->classroom_id);

        // Idempotent per audience.
        $again = $this->share(['classroom_id' => $classroom->id]);
        $this->assertSame($class->id, $again->id);
        $this->assertSame(2, Quiz::count());
    }

    public function test_cannot_share_to_foreign_classroom(): void
    {
        $other = User::factory()->create();
        $foreign = $other->classrooms()->create(['name' => 'X', 'join_code' => Classroom::generateJoinCode()]);

        $this->actingAs($this->teacher, 'sanctum')
            ->postJson("/api/groups/{$this->groupId}/share", ['classroom_id' => $foreign->id])
            ->assertNotFound();
    }

    // ---- Legacy link flow (regression) ----

    public function test_legacy_quiz_row_still_works_end_to_end(): void
    {
        // A row shaped exactly like pre-migration data (only old columns set).
        $quiz = Quiz::create([
            'user_id' => $this->teacher->id,
            'group_id' => $this->groupId,
            'title' => 'Legacy quiz',
            'code' => 'LEGACY',
            'is_open' => true,
        ]);

        $info = $this->getJson("/api/public/quiz/{$quiz->id}")->assertOk();
        $this->assertTrue($info->json('password_required'));
        $this->assertFalse($info->json('requires_login'));
        $this->assertTrue($info->json('show_results'));

        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", [
            'name' => 'Kid',
            'password' => 'legacy', // case-insensitive as before
        ])->assertOk()->json();

        $this->postJson("/api/public/quiz/{$quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [$start['questions'][0]['id'] => 1],
        ])->assertOk()->assertJsonPath('score', 1);
    }

    public function test_link_share_without_password_needs_name_only(): void
    {
        $quiz = $this->share(['password_required' => false]);

        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Anon Kid'])
            ->assertOk()
            ->assertJsonStructure(['token', 'questions']);
    }

    public function test_wrong_password_still_rejected(): void
    {
        $quiz = $this->share();

        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid', 'password' => 'WRONG'])
            ->assertForbidden();
    }

    // ---- Scheduling ----

    public function test_scheduled_quiz_blocks_start_until_opens_at(): void
    {
        $quiz = $this->share(['opens_at' => now()->addHour()->toIso8601String(), 'password_required' => false]);

        $info = $this->getJson("/api/public/quiz/{$quiz->id}")->assertOk();
        $this->assertTrue($info->json('not_yet_open'));
        $this->assertFalse($info->json('open'));

        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])
            ->assertForbidden();

        $this->travel(2)->hours();

        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])
            ->assertOk();
    }

    public function test_expired_quiz_blocks_start(): void
    {
        $quiz = $this->share(['expires_in_minutes' => 30, 'password_required' => false]);

        $this->travel(31)->minutes();

        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])
            ->assertForbidden();
    }

    // ---- Class audience gate ----

    public function test_class_share_requires_login(): void
    {
        // Build the quiz directly — the share endpoint would actingAs() the
        // teacher, which sticks for the rest of the test and breaks anonymity.
        [$classroom] = $this->makeClassWithStudent();
        $quiz = Quiz::create([
            'user_id' => $this->teacher->id,
            'group_id' => $this->groupId,
            'classroom_id' => $classroom->id,
            'title' => 'Class share',
            'code' => 'CLASS1',
            'is_open' => true,
            'password_required' => false,
        ]);

        $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Anon'])
            ->assertUnauthorized();
    }

    public function test_class_share_rejects_non_students_and_non_members(): void
    {
        [$classroom] = $this->makeClassWithStudent();
        $quiz = $this->share(['classroom_id' => $classroom->id]);

        // A teacher account (even the owner) can't take it.
        $this->actingAs($this->teacher, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->assertForbidden();

        // A student who is NOT in the class can't take it.
        $outsider = User::factory()->student()->create();
        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->assertForbidden();
    }

    public function test_class_member_starts_without_password_and_name_defaults(): void
    {
        [$classroom, $student] = $this->makeClassWithStudent();
        $quiz = $this->share(['classroom_id' => $classroom->id]);

        $start = $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->assertOk()
            ->json();

        $submission = QuizSubmission::where('token', $start['token'])->first();
        $this->assertSame($student->id, $submission->user_id);
        $this->assertSame($student->name, $submission->student_name);
    }

    public function test_class_share_with_password_opt_in_still_asks_it(): void
    {
        [$classroom, $student] = $this->makeClassWithStudent();
        $quiz = $this->share(['classroom_id' => $classroom->id, 'password_required' => true]);

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->assertUnprocessable(); // password missing

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", ['password' => $quiz->code])
            ->assertOk();
    }

    // ---- One attempt + resume ----

    public function test_class_member_resumes_started_attempt_same_variant_and_token(): void
    {
        [$classroom, $student] = $this->makeClassWithStudent();
        $quiz = $this->share(['classroom_id' => $classroom->id]);

        $first = $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->json();

        $second = $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->assertOk()
            ->json();

        $this->assertSame($first['token'], $second['token']);
        $this->assertTrue($second['resumed']);
        $this->assertSame(1, QuizSubmission::count());
    }

    public function test_class_member_gets_409_with_result_after_submitting(): void
    {
        [$classroom, $student] = $this->makeClassWithStudent();
        $quiz = $this->share(['classroom_id' => $classroom->id]);

        $start = $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->json();

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/submit", [
                'token' => $start['token'],
                'answers' => [$start['questions'][0]['id'] => 1],
            ])->assertOk();

        $again = $this->actingAs($student, 'sanctum')
            ->postJson("/api/public/quiz/{$quiz->id}/start", [])
            ->assertStatus(409);

        $this->assertTrue($again->json('submitted'));
        $this->assertEquals(1, $again->json('total'));
        $this->assertSame(1, QuizSubmission::count());
    }

    // ---- Hidden results ----

    public function test_show_results_false_hides_score_on_submit(): void
    {
        $quiz = $this->share(['password_required' => false, 'show_results' => false]);

        $start = $this->postJson("/api/public/quiz/{$quiz->id}/start", ['name' => 'Kid'])->json();

        $response = $this->postJson("/api/public/quiz/{$quiz->id}/submit", [
            'token' => $start['token'],
            'answers' => [$start['questions'][0]['id'] => 1],
        ])->assertOk();

        $this->assertTrue($response->json('submitted'));
        $this->assertNull($response->json('score'));
    }

    // ---- Classroom deletion safety ----

    public function test_deleting_classroom_closes_its_shares(): void
    {
        [$classroom] = $this->makeClassWithStudent();
        $quiz = $this->share(['classroom_id' => $classroom->id]);

        $this->actingAs($this->teacher, 'sanctum')
            ->deleteJson("/api/classrooms/{$classroom->id}")
            ->assertOk();

        $quiz->refresh();
        $this->assertNull($quiz->classroom_id);
        $this->assertFalse($quiz->is_open);
    }
}
