<?php

namespace Tests\Feature;

use App\Models\QuestionSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class HomeworkPurposeTest extends TestCase
{
    use RefreshDatabase;

    private function makeSet(User $teacher, string $purpose): QuestionSet
    {
        return QuestionSet::create([
            'user_id' => $teacher->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'purpose' => $purpose,
            'title' => ucfirst($purpose).' set',
            'language' => 'English',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => 'completed',
            'credits_spent' => 0,
        ]);
    }

    public function test_purpose_filter_on_index(): void
    {
        $teacher = User::factory()->create();
        $this->makeSet($teacher, 'exam');
        $this->makeSet($teacher, 'homework');

        $this->actingAs($teacher, 'sanctum')->getJson('/api/question-sets')
            ->assertOk()->assertJsonCount(2);
        $this->actingAs($teacher, 'sanctum')->getJson('/api/question-sets?purpose=exam')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.purpose', 'exam');
        $this->actingAs($teacher, 'sanctum')->getJson('/api/question-sets?purpose=homework')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.purpose', 'homework');
    }

    public function test_share_derives_kind_from_set_purpose(): void
    {
        $teacher = User::factory()->create();
        $hw = $this->makeSet($teacher, 'homework');
        $hw->questions()->create([
            'type' => 'mcq', 'position' => 1, 'prompt' => '?',
            'options' => ['a', 'b'], 'answer' => 'a', 'points' => 1,
        ]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/groups/{$hw->group_id}/share")
            ->assertOk()
            ->assertJsonPath('kind', 'homework');
    }

    public function test_legacy_sets_default_to_exam_purpose(): void
    {
        $teacher = User::factory()->create();
        $set = QuestionSet::create([
            'user_id' => $teacher->id,
            'group_id' => (string) Str::uuid(),
            'variant_number' => 1,
            'title' => 'Old set',
            'language' => 'English',
            'num_mcq' => 1,
            'num_open' => 0,
            'status' => 'completed',
            'credits_spent' => 0,
        ]);

        $this->assertSame('exam', $set->fresh()->purpose);
    }
}
