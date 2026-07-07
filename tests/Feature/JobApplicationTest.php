<?php

namespace Tests\Feature;

use App\Models\JobPost;
use App\Models\Organization;
use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobApplicationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $staff;

    private JobPost $post;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        $this->staff = $this->org->owner;
        $this->post = $this->org->jobPosts()->create([
            'user_id' => $this->staff->id,
            'title' => 'Math teacher wanted',
            'description' => 'Grades 5-9.',
        ]);
    }

    public function test_teacher_can_apply_once(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/jobs/{$this->post->id}/apply", ['cover_message' => 'I would love to join.'])
            ->assertCreated();

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/jobs/{$this->post->id}/apply")
            ->assertStatus(409);
    }

    public function test_cannot_apply_to_closed_or_expired_post(): void
    {
        $teacher = User::factory()->create();

        $this->post->update(['status' => 'closed']);
        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/jobs/{$this->post->id}/apply")
            ->assertForbidden();

        $this->post->update(['status' => 'open', 'expires_at' => now()->subHour()]);
        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/jobs/{$this->post->id}/apply")
            ->assertForbidden();
    }

    public function test_staff_and_student_cannot_apply(): void
    {
        $this->actingAs($this->staff, 'sanctum')
            ->postJson("/api/jobs/{$this->post->id}/apply")
            ->assertForbidden();

        $student = User::factory()->student()->create();
        $this->actingAs($student, 'sanctum')
            ->postJson("/api/jobs/{$this->post->id}/apply")
            ->assertForbidden();
    }

    public function test_org_admin_sees_applicants_with_profile_slug_only_when_public(): void
    {
        $teacher = User::factory()->create();
        TeacherProfile::create([
            'user_id' => $teacher->id,
            'slug' => 'test-teacher',
            'headline' => 'Math teacher',
            'is_public' => false,
        ]);

        $this->actingAs($teacher, 'sanctum')->postJson("/api/jobs/{$this->post->id}/apply")->assertCreated();

        $response = $this->actingAs($this->staff, 'sanctum')
            ->getJson("/api/org/{$this->org->id}/jobs/{$this->post->id}/applications")
            ->assertOk();

        $this->assertCount(1, $response->json('applications'));
        $this->assertNull($response->json('applications.0.profile_slug'));

        $teacher->teacherProfile->update(['is_public' => true]);
        $response = $this->actingAs($this->staff, 'sanctum')
            ->getJson("/api/org/{$this->org->id}/jobs/{$this->post->id}/applications");
        $this->assertSame('test-teacher', $response->json('applications.0.profile_slug'));
    }

    public function test_org_admin_updates_application_status_and_teacher_sees_it(): void
    {
        $teacher = User::factory()->create();
        $appId = $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/jobs/{$this->post->id}/apply")
            ->json('id');

        $this->actingAs($this->staff, 'sanctum')
            ->patchJson("/api/org/{$this->org->id}/jobs/{$this->post->id}/applications/{$appId}", ['status' => 'accepted'])
            ->assertOk()
            ->assertJsonPath('status', 'accepted');

        $this->actingAs($this->staff, 'sanctum')
            ->patchJson("/api/org/{$this->org->id}/jobs/{$this->post->id}/applications/{$appId}", ['status' => 'bogus'])
            ->assertUnprocessable();

        $mine = $this->actingAs($teacher, 'sanctum')->getJson('/api/my-applications')->assertOk();
        $this->assertSame('accepted', $mine->json('0.status'));
        $this->assertSame('Math teacher wanted', $mine->json('0.job.title'));
        $this->assertSame($this->org->name, $mine->json('0.job.organization'));
    }

    public function test_teacher_can_withdraw_only_pending_applications(): void
    {
        $teacher = User::factory()->create();
        $appId = $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/jobs/{$this->post->id}/apply")
            ->json('id');

        $this->actingAs($this->staff, 'sanctum')
            ->patchJson("/api/org/{$this->org->id}/jobs/{$this->post->id}/applications/{$appId}", ['status' => 'reviewed']);

        $this->actingAs($teacher, 'sanctum')
            ->deleteJson("/api/my-applications/{$appId}")
            ->assertForbidden();

        $this->actingAs($this->staff, 'sanctum')
            ->patchJson("/api/org/{$this->org->id}/jobs/{$this->post->id}/applications/{$appId}", ['status' => 'pending']);

        $this->actingAs($teacher, 'sanctum')
            ->deleteJson("/api/my-applications/{$appId}")
            ->assertOk();
    }

    public function test_applicant_list_scoped_to_owning_org(): void
    {
        $otherOrg = Organization::factory()->create();

        $this->actingAs($otherOrg->owner, 'sanctum')
            ->getJson("/api/org/{$this->org->id}/jobs/{$this->post->id}/applications")
            ->assertNotFound();

        // Not even via their own org id with a foreign post id.
        $this->actingAs($otherOrg->owner, 'sanctum')
            ->getJson("/api/org/{$otherOrg->id}/jobs/{$this->post->id}/applications")
            ->assertNotFound();
    }

    public function test_public_show_is_anonymous_without_token(): void
    {
        // Separate test from the authed one: actingAs sticks to the guard for
        // the rest of a test case, so anonymity can't be checked after it.
        $this->getJson("/api/public/jobs/{$this->post->id}")
            ->assertOk()
            ->assertJsonPath('has_applied', false);
    }

    public function test_public_show_includes_application_state_for_viewer(): void
    {
        $teacher = User::factory()->create();
        $this->actingAs($teacher, 'sanctum')->postJson("/api/jobs/{$this->post->id}/apply");

        $this->actingAs($teacher, 'sanctum')
            ->getJson("/api/public/jobs/{$this->post->id}")
            ->assertJsonPath('has_applied', true)
            ->assertJsonPath('application_status', 'pending');
    }
}
