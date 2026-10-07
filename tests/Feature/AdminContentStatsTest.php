<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin numbers count exams as people do: one exam in five variants is one
 * exam with five variants, not five exams.
 */
class AdminContentStatsTest extends TestCase
{
    use RefreshDatabase;

    private function set(User $user, ?string $group, int $variant, array $attrs = [], int $questions = 2): QuestionSet
    {
        $set = QuestionSet::create(array_merge([
            'user_id' => $user->id, 'group_id' => $group, 'variant_number' => $variant, 'title' => 'T',
            'language' => 'Azerbaijani', 'num_mcq' => $questions, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0,
        ], $attrs));
        for ($i = 1; $i <= $questions; $i++) {
            $set->questions()->create(['type' => 'mcq', 'position' => $i, 'prompt' => "Q{$i}", 'options' => ['a', 'b'], 'answer' => 'a', 'points' => 1]);
        }

        return $set;
    }

    /** Tural-like: a 5-variant exam (one refined, one failed), a single one, a legacy one, homework, a shared test with 2 answers. */
    private function teacher(): User
    {
        $teacher = User::factory()->create(['created_at' => '2020-01-01']);
        $group = (string) Str::uuid();
        $first = $this->set($teacher, $group, 1);
        $this->set($teacher, $group, 2, ['refine_instruction' => 'Cavabları qarışdır']);
        $this->set($teacher, $group, 3, ['status' => 'failed'], 0);
        $this->set($teacher, $group, 4);
        $this->set($teacher, $group, 5);
        $this->set($teacher, (string) Str::uuid(), 1, [], 3);
        $this->set($teacher, null, 1, [], 1); // from before variants existed
        $this->set($teacher, (string) Str::uuid(), 1, ['purpose' => 'homework']);

        $shared = Quiz::create(['user_id' => $teacher->id, 'group_id' => $group, 'title' => 'Paylaşılan', 'code' => 'ABC123', 'kind' => 'exam', 'is_open' => true]);
        Quiz::create(['user_id' => $teacher->id, 'group_id' => $group, 'title' => 'Ev', 'code' => 'DEF456', 'kind' => 'homework', 'is_open' => true]);
        foreach (['Aysel', 'Murad'] as $name) {
            QuizSubmission::create(['quiz_id' => $shared->id, 'question_set_id' => $first->id, 'token' => (string) Str::uuid(), 'student_name' => $name]);
        }
        Material::create(['user_id' => $teacher->id, 'title' => 'M', 'kind' => 'notes', 'language' => 'Azerbaijani', 'status' => 'completed', 'credits_spent' => 0, 'content' => 'x']);

        return $teacher;
    }

    public function test_a_users_numbers_count_exams_variants_and_the_rest_apart(): void
    {
        $teacher = $this->teacher();
        $this->set(User::factory()->create(), (string) Str::uuid(), 1); // someone else's
        $admin = User::factory()->create(['is_admin' => true]);

        $counts = $this->actingAs($admin, 'sanctum')->getJson("/api/admin/users/{$teacher->id}")->assertOk()->json('counts');

        $this->assertSame([
            'exams' => 3, 'exam_variants' => 7, 'questions' => 2 * 4 + 3 + 1, 'refined' => 1, 'failed' => 1,
            'homework_sets' => 1, 'shared_tests' => 1, 'homework' => 1, 'submissions' => 2, 'materials' => 1,
        ], array_intersect_key($counts, array_flip(['exams', 'exam_variants', 'questions', 'refined', 'failed', 'homework_sets', 'shared_tests', 'homework', 'submissions', 'materials'])));
    }

    public function test_the_user_list_shows_exams_and_variants(): void
    {
        $teacher = $this->teacher();
        $admin = User::factory()->create(['is_admin' => true]);

        $row = collect($this->actingAs($admin, 'sanctum')->getJson('/api/admin/users')->json('data'))->firstWhere('id', $teacher->id);

        $this->assertSame([3, 7], [$row['exams_count'], $row['variants_count']]);
    }

    public function test_the_overview_counts_the_platform_the_same_way(): void
    {
        $this->teacher();
        $other = User::factory()->create();
        $this->set($other, (string) Str::uuid(), 1);
        $old = $this->set($other, null, 1);
        $old->forceFill(['created_at' => now()->subDays(30)])->save();
        $admin = User::factory()->create(['is_admin' => true]);

        $content = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/overview')->assertOk()->json('content');

        $this->assertSame(5, $content['exams']);
        $this->assertSame(9, $content['exam_variants']);
        $this->assertSame(4, $content['exams_7d']);
        $this->assertSame([1, 1, 2, 2], [$content['shared_tests'], $content['homework'], $content['submissions'], $content['quizzes']]);
        $this->assertSame(1, $content['materials']);
    }
}
