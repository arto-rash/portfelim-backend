<?php

namespace Tests\Feature;

use App\Models\JobPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobPostTest extends TestCase
{
    use RefreshDatabase;

    private function makePost(User $hirer, array $attrs = []): JobPost
    {
        return $hirer->jobPosts()->create(array_merge([
            'title' => 'Math teacher wanted',
            'description' => 'Full-time math teacher for grades 5-9.',
        ], $attrs));
    }

    public function test_hirer_can_crud_own_posts(): void
    {
        $hirer = User::factory()->hirer()->create();

        $id = $this->actingAs($hirer, 'sanctum')
            ->postJson('/api/my-jobs', [
                'title' => 'Physics teacher',
                'description' => 'Part-time position.',
                'employment_type' => 'part_time',
                'salary' => '800-1200 AZN',
            ])
            ->assertCreated()
            ->json('id');

        $this->actingAs($hirer, 'sanctum')->getJson('/api/my-jobs')
            ->assertOk()
            ->assertJsonCount(1);

        $this->actingAs($hirer, 'sanctum')
            ->patchJson("/api/my-jobs/{$id}", [
                'title' => 'Physics teacher (updated)',
                'description' => 'Part-time position.',
                'status' => 'closed',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'closed');

        $this->actingAs($hirer, 'sanctum')->deleteJson("/api/my-jobs/{$id}")->assertOk();
        $this->assertSame(0, JobPost::count());
    }

    public function test_teachers_and_students_cannot_manage_jobs(): void
    {
        $teacher = User::factory()->create();
        $student = User::factory()->student()->create();

        $this->actingAs($teacher, 'sanctum')->getJson('/api/my-jobs')->assertForbidden();
        $this->actingAs($student, 'sanctum')->getJson('/api/my-jobs')->assertForbidden();
    }

    public function test_hirer_cannot_touch_another_hirers_post(): void
    {
        $a = User::factory()->hirer()->create();
        $b = User::factory()->hirer()->create();
        $post = $this->makePost($a);

        $this->actingAs($b, 'sanctum')
            ->patchJson("/api/my-jobs/{$post->id}", ['title' => 'x', 'description' => 'y'])
            ->assertNotFound();
        $this->actingAs($b, 'sanctum')->deleteJson("/api/my-jobs/{$post->id}")->assertNotFound();
    }

    public function test_public_board_hides_closed_and_expired_posts(): void
    {
        $hirer = User::factory()->hirer()->create();
        $this->makePost($hirer, ['title' => 'Open position']);
        $this->makePost($hirer, ['title' => 'Closed position', 'status' => 'closed']);
        $this->makePost($hirer, ['title' => 'Expired position', 'expires_at' => now()->subDay()]);

        $response = $this->getJson('/api/public/jobs')->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame('Open position', $response->json('data.0.title'));
        $this->assertSame($hirer->organization, $response->json('data.0.organization'));
    }

    public function test_closed_post_detail_still_renders_with_flag(): void
    {
        $hirer = User::factory()->hirer()->create();
        $post = $this->makePost($hirer, ['status' => 'closed']);

        $this->getJson("/api/public/jobs/{$post->id}")
            ->assertOk()
            ->assertJsonPath('is_open', false);
    }

    public function test_public_board_filters(): void
    {
        $hirer = User::factory()->hirer()->create();
        $this->makePost($hirer, ['title' => 'Math teacher', 'subject' => 'Math', 'location' => 'Baku', 'employment_type' => 'full_time', 'description' => 'Algebra and geometry.']);
        $this->makePost($hirer, ['title' => 'English tutor', 'subject' => 'English', 'location' => 'Ganja', 'employment_type' => 'tutoring', 'description' => 'Conversational lessons.']);

        $this->assertSame(1, $this->getJson('/api/public/jobs?q=math')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/jobs?subject=english')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/jobs?location=baku')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/jobs?type=tutoring')->json('total'));
        $this->assertSame(2, $this->getJson('/api/public/jobs')->json('total'));
    }
}
