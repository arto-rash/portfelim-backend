<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminExamsTest extends TestCase
{
    use RefreshDatabase;

    private function set(User $u, string $title, array $extra = []): QuestionSet
    {
        $at = $extra['created_at'] ?? null;
        unset($extra['created_at']);
        $set = QuestionSet::create(array_merge([
            'user_id' => $u->id, 'title' => $title, 'language' => 'Azerbaijani',
            'status' => QuestionSet::STATUS_COMPLETED, 'purpose' => QuestionSet::PURPOSE_EXAM,
        ], $extra));
        if ($at) {
            $set->forceFill(['created_at' => $at])->save();
        }

        return $set;
    }

    public function test_admin_sees_the_newest_exams_with_their_authors_one_row_per_exam(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $sevinc = User::factory()->create(['name' => 'Sevinc Ehmedova']);
        $tural = User::factory()->create(['name' => 'Tural']);
        $old = $this->set($tural, 'Kəsrlər', ['instructions' => 'kəsrlər 6-cı sinif', 'created_at' => now()->subDay()]);
        $group = (string) Str::uuid();
        $a = $this->set($sevinc, 'Faizlər', ['group_id' => $group, 'variant_number' => 1]);
        $this->set($sevinc, 'Faizlər', ['group_id' => $group, 'variant_number' => 2]);
        $this->set($tural, 'Broken', ['status' => QuestionSet::STATUS_FAILED, 'error_message' => 'The model returned no usable questions.', 'created_at' => now()->subHours(2)]);

        $rows = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/exams')->assertOk()->json('data');

        $this->assertSame(['Faizlər', 'Broken', 'Kəsrlər'], array_column($rows, 'title'));
        $this->assertSame(2, $rows[0]['variants']);
        $this->assertSame('Sevinc Ehmedova', $rows[0]['user']['name']);
        $this->assertSame($a->id, $rows[0]['id']);
        $this->assertSame('kəsrlər 6-cı sinif', $rows[2]['instructions']);

        $failed = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/exams?status=failed')->json('data');
        $this->assertSame(['Broken'], array_column($failed, 'title'));
        $this->assertStringContainsString('no usable', $failed[0]['error_message']);

        $this->assertSame(['Faizlər'], array_column($this->actingAs($admin, 'sanctum')->getJson('/api/admin/exams?q=sevinc')->json('data'), 'title'));
        $this->assertSame([$old->id], array_column($this->actingAs($admin, 'sanctum')->getJson('/api/admin/exams?q=6-cı sinif')->json('data'), 'id'));
    }

    public function test_admin_opens_an_exam_with_every_variant_and_its_questions(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $teacher = User::factory()->create(['name' => 'Sevinc']);
        $group = (string) Str::uuid();
        $one = $this->set($teacher, 'Faizlər', ['group_id' => $group, 'variant_number' => 1]);
        $two = $this->set($teacher, 'Faizlər', ['group_id' => $group, 'variant_number' => 2]);
        $one->questions()->create(['type' => 'mcq', 'position' => 1, 'prompt' => '2 + 2 = ?', 'options' => ['3', '4'], 'answer' => '4', 'points' => 1, 'meta' => ['ambiguous' => ['A', 'B']]]);
        $two->questions()->create(['type' => 'open', 'position' => 1, 'prompt' => 'İzah edin', 'options' => [], 'answer' => 'Nümunə', 'points' => 2]);

        $exam = $this->actingAs($admin, 'sanctum')->getJson("/api/admin/exams/{$two->id}")->assertOk()->json();

        $this->assertSame('Sevinc', $exam['user']['name']);
        $this->assertSame([1, 2], array_column($exam['variants'], 'variant_number'));
        $this->assertSame('4', $exam['variants'][0]['questions'][0]['answer']);
        $this->assertSame(['A', 'B'], $exam['variants'][0]['questions'][0]['meta']['ambiguous']);
        $this->assertSame('İzah edin', $exam['variants'][1]['questions'][0]['prompt']);
    }

    public function test_teachers_cannot_see_it(): void
    {
        $teacher = User::factory()->create();
        $this->actingAs($teacher, 'sanctum')->getJson('/api/admin/exams')->assertForbidden();
        $set = $this->set($teacher, 'Mine');
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson("/api/admin/exams/{$set->id}")->assertForbidden();
    }
}
