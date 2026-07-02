<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminRevenueTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_revenue_summary_and_filters(): void
    {
        $teacher = User::factory()->create();

        Purchase::create(['user_id' => $teacher->id, 'kind' => 'credits', 'credits' => 110, 'amount_azn' => 10]);
        Purchase::create(['user_id' => $teacher->id, 'kind' => 'credits', 'credits' => 600, 'amount_azn' => 40]);
        Purchase::create(['user_id' => $teacher->id, 'kind' => 'premium', 'amount_azn' => 5]);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/revenue')
            ->assertOk();

        $this->assertEquals(55, $response->json('summary.total_azn'));
        $this->assertSame(3, $response->json('summary.count'));
        $this->assertNotEmpty($response->json('by_day'));
        $this->assertCount(3, $response->json('purchases.data'));

        // Filter by kind.
        $premium = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/revenue?kind=premium');
        $this->assertEquals(5, $premium->json('summary.total_azn'));
        $this->assertSame(1, $premium->json('summary.count'));
    }

    public function test_date_range_filter(): void
    {
        $teacher = User::factory()->create();

        $old = Purchase::create(['user_id' => $teacher->id, 'kind' => 'credits', 'credits' => 10, 'amount_azn' => 1]);
        $old->forceFill(['created_at' => now()->subMonths(2)])->save();
        Purchase::create(['user_id' => $teacher->id, 'kind' => 'credits', 'credits' => 100, 'amount_azn' => 10]);

        $from = now()->subDays(7)->toDateString();
        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson("/api/admin/revenue?from={$from}");

        $this->assertEquals(10, $response->json('summary.total_azn'));
        $this->assertSame(1, $response->json('summary.count'));
    }

    public function test_overview_includes_revenue(): void
    {
        $teacher = User::factory()->create();
        Purchase::create(['user_id' => $teacher->id, 'kind' => 'credits', 'credits' => 100, 'amount_azn' => 10]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/overview')
            ->assertJsonPath('revenue.total_azn', 10);
    }

    public function test_revenue_is_admin_only(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/admin/revenue')
            ->assertForbidden();
    }
}
