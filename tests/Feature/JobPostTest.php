<?php

namespace Tests\Feature;

use App\Models\JobPost;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobPostTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrg(): Organization
    {
        return Organization::factory()->create();
    }

    private function makePost(Organization $org, array $attrs = []): JobPost
    {
        return $org->jobPosts()->create(array_merge([
            'user_id' => $org->owner_id,
            'title' => 'Math teacher wanted',
            'description' => 'Full-time math teacher for grades 5-9.',
        ], $attrs));
    }

    public function test_org_admin_can_crud_posts(): void
    {
        $org = $this->makeOrg();
        $staff = $org->owner;

        $id = $this->actingAs($staff, 'sanctum')
            ->postJson("/api/org/{$org->id}/jobs", [
                'title' => 'Physics teacher',
                'description' => 'Part-time position.',
                'employment_type' => 'part_time',
                'salary' => '800-1200 AZN',
            ])
            ->assertCreated()
            ->json('id');

        $this->assertSame($org->id, JobPost::find($id)->organization_id);

        $this->actingAs($staff, 'sanctum')->getJson("/api/org/{$org->id}/jobs")
            ->assertOk()
            ->assertJsonCount(1);

        $this->actingAs($staff, 'sanctum')
            ->patchJson("/api/org/{$org->id}/jobs/{$id}", [
                'title' => 'Physics teacher (updated)',
                'description' => 'Part-time position.',
                'status' => 'closed',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'closed');

        $this->actingAs($staff, 'sanctum')->deleteJson("/api/org/{$org->id}/jobs/{$id}")->assertOk();
        $this->assertSame(0, JobPost::count());
    }

    public function test_promoted_teacher_org_admin_can_manage_jobs(): void
    {
        $org = $this->makeOrg();
        $teacher = User::factory()->create();
        $org->members()->attach($teacher->id, ['org_role' => Organization::ROLE_ADMIN]);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/org/{$org->id}/jobs", [
                'title' => 'Chemistry teacher',
                'description' => 'Morning shifts.',
            ])
            ->assertCreated();
    }

    public function test_plain_members_and_non_members_cannot_manage_jobs(): void
    {
        $org = $this->makeOrg();

        // Plain teacher member (org_role=teacher) — can view the org, not manage jobs.
        $member = User::factory()->create();
        $org->members()->attach($member->id, ['org_role' => Organization::ROLE_TEACHER]);
        $this->actingAs($member, 'sanctum')->getJson("/api/org/{$org->id}/jobs")->assertNotFound();

        // Complete outsiders.
        $outsider = User::factory()->create();
        $student = User::factory()->student()->create();
        $this->actingAs($outsider, 'sanctum')->getJson("/api/org/{$org->id}/jobs")->assertNotFound();
        $this->actingAs($student, 'sanctum')->getJson("/api/org/{$org->id}/jobs")->assertNotFound();
    }

    public function test_org_admin_cannot_touch_another_orgs_post(): void
    {
        $orgA = $this->makeOrg();
        $orgB = $this->makeOrg();
        $post = $this->makePost($orgA);

        $this->actingAs($orgB->owner, 'sanctum')
            ->patchJson("/api/org/{$orgA->id}/jobs/{$post->id}", ['title' => 'x', 'description' => 'y'])
            ->assertNotFound();
        $this->actingAs($orgB->owner, 'sanctum')
            ->deleteJson("/api/org/{$orgB->id}/jobs/{$post->id}")
            ->assertNotFound();
    }

    public function test_public_board_hides_closed_and_expired_posts(): void
    {
        $org = $this->makeOrg();
        $this->makePost($org, ['title' => 'Open position']);
        $this->makePost($org, ['title' => 'Closed position', 'status' => 'closed']);
        $this->makePost($org, ['title' => 'Expired position', 'expires_at' => now()->subDay()]);

        $response = $this->getJson('/api/public/jobs')->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame('Open position', $response->json('data.0.title'));
        $this->assertSame($org->name, $response->json('data.0.organization'));
        $this->assertSame($org->slug, $response->json('data.0.organization_slug'));
    }

    public function test_legacy_post_without_org_falls_back_to_user_organization_string(): void
    {
        $staff = User::factory()->staff()->create();
        $staff->jobPosts()->create([
            'title' => 'Legacy position',
            'description' => 'Posted before qurum entities existed.',
        ]);

        $response = $this->getJson('/api/public/jobs')->assertOk();

        $this->assertSame($staff->organization, $response->json('data.0.organization'));
        $this->assertNull($response->json('data.0.organization_slug'));
    }

    public function test_closed_post_detail_still_renders_with_flag(): void
    {
        $org = $this->makeOrg();
        $post = $this->makePost($org, ['status' => 'closed']);

        $this->getJson("/api/public/jobs/{$post->id}")
            ->assertOk()
            ->assertJsonPath('is_open', false);
    }

    public function test_public_board_filters(): void
    {
        $org = $this->makeOrg();
        $this->makePost($org, ['title' => 'Math teacher', 'subject' => 'Math', 'location' => 'Baku', 'employment_type' => 'full_time', 'description' => 'Algebra and geometry.']);
        $this->makePost($org, ['title' => 'English tutor', 'subject' => 'English', 'location' => 'Ganja', 'employment_type' => 'tutoring', 'description' => 'Conversational lessons.']);

        $this->assertSame(1, $this->getJson('/api/public/jobs?q=math')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/jobs?subject=english')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/jobs?location=baku')->json('total'));
        $this->assertSame(1, $this->getJson('/api/public/jobs?type=tutoring')->json('total'));
        $this->assertSame(2, $this->getJson('/api/public/jobs')->json('total'));
    }
}
