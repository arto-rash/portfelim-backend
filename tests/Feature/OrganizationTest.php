<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Orgs are dormant — re-enable staff registration for these tests.
        config(['features.registration_roles' => ['teacher', 'staff', 'student']]);
    }

    public function test_staff_registration_creates_org_with_owner_membership(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Director',
            'email' => 'director@bdu.edu.az',
            'role' => 'staff',
            'organization' => 'Bakı Dövlət Universiteti',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated();

        $org = Organization::first();
        $this->assertSame('Bakı Dövlət Universiteti', $org->name);
        $this->assertSame('baki-dovlet-universiteti', $org->slug);
        $this->assertSame(Organization::PLAN_TRIAL, $org->plan);
        $this->assertTrue($org->isPlanActive());
        $this->assertNotEmpty($org->invite_code);
        $this->assertTrue($org->isAdmin(User::find($response->json('user.id'))));
    }

    public function test_invite_link_creates_a_pending_request_not_a_membership(): void
    {
        $org = Organization::factory()->create();
        $teacher = User::factory()->create();

        // Public preview works without auth.
        $this->getJson("/api/org-invites/{$org->invite_code}")
            ->assertOk()
            ->assertJsonPath('name', $org->name);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/org-invites/{$org->invite_code}/join")
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        // A pending request grants NOTHING.
        $this->assertFalse($org->isMember($teacher));
        $this->actingAs($teacher, 'sanctum')->getJson("/api/org/{$org->id}")->assertNotFound();
        $this->actingAs($teacher, 'sanctum')->getJson("/api/org/{$org->id}/library")->assertNotFound();

        // Re-requesting is idempotent (no duplicate rows), lowercase code accepted.
        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/org-invites/'.strtolower($org->invite_code).'/join')
            ->assertOk()
            ->assertJsonPath('status', 'pending');
        $this->assertSame(1, $org->members()->whereKey($teacher->id)->count());
    }

    public function test_admin_approves_or_rejects_join_requests(): void
    {
        $org = Organization::factory()->create();
        $teacher = User::factory()->create();
        $this->actingAs($teacher, 'sanctum')->postJson("/api/org-invites/{$org->invite_code}/join");

        // Approve -> full member with access; the promoted role survives.
        $this->actingAs($org->owner, 'sanctum')
            ->patchJson("/api/org/{$org->id}/members/{$teacher->id}", ['status' => 'active'])
            ->assertOk();
        $this->assertTrue($org->fresh()->isMember($teacher));
        $this->actingAs($teacher, 'sanctum')->getJson("/api/org/{$org->id}")->assertOk();

        // Re-clicking the invite link after approval never demotes/reverts.
        $org->members()->updateExistingPivot($teacher->id, ['org_role' => Organization::ROLE_ADMIN]);
        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/org-invites/{$org->invite_code}/join")
            ->assertOk()
            ->assertJsonPath('status', 'active');
        $this->assertTrue($org->fresh()->isAdmin($teacher));

        // Reject path: a second requester is simply removed.
        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')->postJson("/api/org-invites/{$org->invite_code}/join");
        $this->actingAs($org->owner, 'sanctum')
            ->deleteJson("/api/org/{$org->id}/members/{$other->id}")
            ->assertOk();
        $this->assertSame(0, $org->members()->whereKey($other->id)->count());
    }

    public function test_admin_can_suspend_and_reactivate_members(): void
    {
        $org = Organization::factory()->create();
        $member = User::factory()->create();
        $org->members()->attach($member->id, ['org_role' => Organization::ROLE_TEACHER]);

        $this->actingAs($member, 'sanctum')->getJson("/api/org/{$org->id}")->assertOk();

        // Suspend -> all org access gone, invite link can't restore it.
        $this->actingAs($org->owner, 'sanctum')
            ->patchJson("/api/org/{$org->id}/members/{$member->id}", ['status' => 'suspended'])
            ->assertOk();
        $this->assertFalse($org->fresh()->isMember($member));
        $this->actingAs($member, 'sanctum')->getJson("/api/org/{$org->id}")->assertNotFound();
        $this->actingAs($member, 'sanctum')
            ->postJson("/api/org-invites/{$org->invite_code}/join")
            ->assertForbidden();

        // Reactivate -> access restored.
        $this->actingAs($org->owner, 'sanctum')
            ->patchJson("/api/org/{$org->id}/members/{$member->id}", ['status' => 'active'])
            ->assertOk();
        $this->actingAs($member, 'sanctum')->getJson("/api/org/{$org->id}")->assertOk();

        // The owner can never be suspended.
        $this->actingAs($org->owner, 'sanctum')
            ->patchJson("/api/org/{$org->id}/members/{$org->owner_id}", ['status' => 'suspended'])
            ->assertStatus(422);
    }

    public function test_admin_adds_member_directly_by_email(): void
    {
        $org = Organization::factory()->create();
        $teacher = User::factory()->create(['email' => 'ana@example.com']);

        $this->actingAs($org->owner, 'sanctum')
            ->postJson("/api/org/{$org->id}/members", ['email' => 'ANA@example.com'])
            ->assertCreated()
            ->assertJsonPath('status', 'active');
        $this->assertTrue($org->fresh()->isMember($teacher));

        // Unknown email 404s; non-teacher accounts are refused.
        $this->actingAs($org->owner, 'sanctum')
            ->postJson("/api/org/{$org->id}/members", ['email' => 'ghost@example.com'])
            ->assertNotFound();
        $student = User::factory()->student()->create();
        $this->actingAs($org->owner, 'sanctum')
            ->postJson("/api/org/{$org->id}/members", ['email' => $student->email])
            ->assertStatus(422);

        // Adding someone with a pending request approves it.
        $requester = User::factory()->create();
        $this->actingAs($requester, 'sanctum')->postJson("/api/org-invites/{$org->invite_code}/join");
        $this->actingAs($org->owner, 'sanctum')
            ->postJson("/api/org/{$org->id}/members", ['email' => $requester->email])
            ->assertCreated();
        $this->assertTrue($org->fresh()->isMember($requester));

        // Plain members can't add anyone.
        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/org/{$org->id}/members", ['email' => $requester->email])
            ->assertNotFound();
    }

    public function test_teacher_can_belong_to_several_orgs(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $teacher = User::factory()->create();
        $orgA->members()->attach($teacher->id, ['org_role' => Organization::ROLE_TEACHER]);
        $orgB->members()->attach($teacher->id, ['org_role' => Organization::ROLE_ADMIN]);

        $me = $this->actingAs($teacher, 'sanctum')->getJson('/api/me')->assertOk();
        $memberships = collect($me->json('org_memberships'));
        $this->assertCount(2, $memberships);
        $this->assertSame('admin', $memberships->firstWhere('id', $orgB->id)['org_role']);

        // Both org spaces are reachable.
        $this->actingAs($teacher, 'sanctum')->getJson("/api/org/{$orgA->id}")->assertOk();
        $this->actingAs($teacher, 'sanctum')->getJson("/api/org/{$orgB->id}")->assertOk();
    }

    public function test_students_and_staff_cannot_join_via_invite(): void
    {
        $org = Organization::factory()->create();

        $this->actingAs(User::factory()->student()->create(), 'sanctum')
            ->postJson("/api/org-invites/{$org->invite_code}/join")
            ->assertForbidden();

        $this->actingAs(User::factory()->staff()->create(), 'sanctum')
            ->postJson("/api/org-invites/{$org->invite_code}/join")
            ->assertForbidden();
    }

    public function test_membership_gates_org_pages(): void
    {
        $org = Organization::factory()->create();
        $member = User::factory()->create();
        $org->members()->attach($member->id, ['org_role' => Organization::ROLE_TEACHER]);

        // Members see the org (but no invite code) and the member list.
        $show = $this->actingAs($member, 'sanctum')->getJson("/api/org/{$org->id}")->assertOk();
        $this->assertNull($show->json('invite_code'));
        $this->assertSame('teacher', $show->json('my_role'));

        $this->actingAs($member, 'sanctum')->getJson("/api/org/{$org->id}/members")
            ->assertOk()
            ->assertJsonCount(2);

        // Admin (owner) sees the invite code + overview; member does not.
        $ownerShow = $this->actingAs($org->owner, 'sanctum')->getJson("/api/org/{$org->id}")->assertOk();
        $this->assertSame($org->invite_code, $ownerShow->json('invite_code'));
        $this->actingAs($org->owner, 'sanctum')->getJson("/api/org/{$org->id}/overview")->assertOk();
        $this->actingAs($member, 'sanctum')->getJson("/api/org/{$org->id}/overview")->assertNotFound();

        // Non-members see nothing.
        $outsider = User::factory()->create();
        $this->actingAs($outsider, 'sanctum')->getJson("/api/org/{$org->id}")->assertNotFound();
        $this->actingAs($outsider, 'sanctum')->getJson("/api/org/{$org->id}/members")->assertNotFound();
    }

    public function test_admin_can_promote_demote_and_remove_members_except_owner(): void
    {
        $org = Organization::factory()->create();
        $member = User::factory()->create();
        $org->members()->attach($member->id, ['org_role' => Organization::ROLE_TEACHER]);

        $this->actingAs($org->owner, 'sanctum')
            ->patchJson("/api/org/{$org->id}/members/{$member->id}", ['org_role' => 'admin'])
            ->assertOk();
        $this->assertTrue($org->isAdmin($member));

        $this->actingAs($org->owner, 'sanctum')
            ->patchJson("/api/org/{$org->id}/members/{$member->id}", ['org_role' => 'teacher'])
            ->assertOk();
        $this->assertFalse($org->fresh()->isAdmin($member));

        // Owner is immutable.
        $this->actingAs($org->owner, 'sanctum')
            ->patchJson("/api/org/{$org->id}/members/{$org->owner_id}", ['org_role' => 'teacher'])
            ->assertStatus(422);
        $this->actingAs($org->owner, 'sanctum')
            ->deleteJson("/api/org/{$org->id}/members/{$org->owner_id}")
            ->assertStatus(422);

        // Plain member cannot manage members.
        $this->actingAs($member, 'sanctum')
            ->deleteJson("/api/org/{$org->id}/members/{$org->owner_id}")
            ->assertNotFound();

        $this->actingAs($org->owner, 'sanctum')
            ->deleteJson("/api/org/{$org->id}/members/{$member->id}")
            ->assertOk();
        $this->assertFalse($org->fresh()->isMember($member));
    }

    public function test_member_can_leave_but_owner_cannot(): void
    {
        $org = Organization::factory()->create();
        $member = User::factory()->create();
        $org->members()->attach($member->id, ['org_role' => Organization::ROLE_TEACHER]);

        $this->actingAs($member, 'sanctum')
            ->deleteJson("/api/org/{$org->id}/membership")
            ->assertOk();
        $this->assertFalse($org->fresh()->isMember($member));

        $this->actingAs($org->owner, 'sanctum')
            ->deleteJson("/api/org/{$org->id}/membership")
            ->assertStatus(422);
    }

    public function test_admin_can_update_org_and_regenerate_invite(): void
    {
        $org = Organization::factory()->create();
        $oldCode = $org->invite_code;

        $this->actingAs($org->owner, 'sanctum')
            ->patchJson("/api/org/{$org->id}", ['name' => 'New Name', 'about' => 'About us.'])
            ->assertOk()
            ->assertJsonPath('name', 'New Name');

        $new = $this->actingAs($org->owner, 'sanctum')
            ->postJson("/api/org/{$org->id}/invite/regenerate")
            ->assertOk()
            ->json('invite_code');
        $this->assertNotSame($oldCode, $new);

        // Old code is dead.
        $this->getJson("/api/org-invites/{$oldCode}")->assertNotFound();
    }

    public function test_me_includes_org_memberships_with_status(): void
    {
        $org = Organization::factory()->create();
        $teacher = User::factory()->create();
        $org->members()->attach($teacher->id, [
            'org_role' => Organization::ROLE_TEACHER,
            'status' => Organization::MEMBER_PENDING,
        ]);

        $this->actingAs($teacher, 'sanctum')->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('org_memberships.0.id', $org->id)
            ->assertJsonPath('org_memberships.0.status', 'pending');

        $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/me')
            ->assertOk()
            ->assertJsonCount(0, 'org_memberships');
    }
}
