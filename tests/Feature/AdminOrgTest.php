<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminOrgTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_admin_lists_orgs_with_plan_state(): void
    {
        Organization::factory()->create(['name' => 'Alpha School']);
        Organization::factory()->expired()->create(['name' => 'Beta School']);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/orgs')
            ->assertOk();

        $this->assertSame(2, $response->json('total'));

        $search = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/orgs?q=beta')
            ->assertOk();
        $this->assertSame(1, $search->json('total'));
        $this->assertFalse($search->json('data.0.plan_active'));
    }

    public function test_plan_activation_extends_from_current_expiry_and_logs_purchase(): void
    {
        config(['services.org_plan.price_azn' => 50]);

        $org = Organization::factory()->create(['plan_until' => now()->addDays(10)]);
        $expected = $org->plan_until->copy()->addMonthsNoOverflow(2);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/admin/orgs/{$org->id}/plan", ['months' => 2])
            ->assertOk()
            ->assertJsonPath('plan', 'active');

        $org->refresh();
        $this->assertTrue($org->plan_until->equalTo($expected));

        $purchase = Purchase::where('kind', Purchase::KIND_ORG_PLAN)->first();
        $this->assertNotNull($purchase);
        $this->assertEquals(100.0, (float) $purchase->amount_azn);
        $this->assertSame($org->owner_id, $purchase->user_id);
    }

    public function test_expired_plan_activation_extends_from_now(): void
    {
        $org = Organization::factory()->expired()->create();

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/admin/orgs/{$org->id}/plan", ['months' => 1])
            ->assertOk()
            ->assertJsonPath('plan_active', true);

        $this->assertTrue($org->fresh()->plan_until->isFuture());
    }

    public function test_non_admin_cannot_manage_orgs(): void
    {
        $org = Organization::factory()->create();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/admin/orgs')
            ->assertForbidden();

        $this->actingAs($org->owner, 'sanctum')
            ->postJson("/api/admin/orgs/{$org->id}/plan", ['months' => 1])
            ->assertForbidden();
    }

    public function test_admin_can_delete_org_keeping_users(): void
    {
        $org = Organization::factory()->create();
        $ownerId = $org->owner_id;

        $this->actingAs($this->admin(), 'sanctum')
            ->deleteJson("/api/admin/orgs/{$org->id}")
            ->assertOk();

        $this->assertDatabaseMissing('organizations', ['id' => $org->id]);
        $this->assertDatabaseHas('users', ['id' => $ownerId]);
    }
}
