<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminConsoleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_overview_reports_platform_metrics(): void
    {
        User::factory()->count(2)->create(); // teachers
        User::factory()->hirer()->create();
        User::factory()->student()->count(3)->create();

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/overview')
            ->assertOk();

        // 6 created above + the admin itself = 7.
        $this->assertSame(7, $response->json('users.total'));
        $this->assertSame(1, $response->json('users.hirers'));
        $this->assertSame(3, $response->json('users.students'));
        $this->assertSame(1, $response->json('users.admins'));
        $this->assertSame(0, $response->json('premium.active'));
        $this->assertSame(5, $response->json('premium.price_azn'));
    }

    public function test_users_list_filters_and_searches(): void
    {
        User::factory()->create(['name' => 'Findme Teacher', 'email' => 'find@example.com']);
        User::factory()->hirer()->create(['name' => 'Some Hirer']);
        $admin = $this->admin();

        $this->assertSame(1, $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?role=hirer')->json('total'));
        $this->assertSame(1, $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?q=findme')->json('total'));
    }

    public function test_admin_can_delete_a_regular_user_but_not_self_or_admins(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();
        $victim = User::factory()->create();

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$admin->id}")->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$otherAdmin->id}")->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$victim->id}")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $victim->id]);
    }

    public function test_admin_can_list_and_delete_jobs(): void
    {
        $hirer = User::factory()->hirer()->create();
        $post = $hirer->jobPosts()->create(['title' => 'Math teacher', 'description' => 'desc']);

        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/jobs')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Math teacher');

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/jobs/{$post->id}")->assertOk();
        $this->assertDatabaseMissing('job_posts', ['id' => $post->id]);
    }

    public function test_non_admins_are_forbidden(): void
    {
        foreach ([User::factory(), User::factory()->hirer(), User::factory()->student()] as $factory) {
            $user = $factory->create();
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/overview')->assertForbidden();
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/users')->assertForbidden();
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/jobs')->assertForbidden();
        }
    }
}
