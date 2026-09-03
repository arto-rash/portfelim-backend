<?php

namespace Tests\Feature;

use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Deactivation is the reversible half of moderation: the account stops
 * working and stops being listed, but nothing is destroyed.
 */
class AccountDeactivationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_a_deactivated_account_cannot_sign_in_and_keeps_its_data(): void
    {
        $admin = $this->admin();
        $teacher = User::factory()->create([
            'email' => 'teacher@example.com',
            'password' => 'password123',
        ]);
        TeacherProfile::create([
            'user_id' => $teacher->id,
            'slug' => 'suspended-teacher',
            'headline' => 'Riyaziyyat',
            'is_public' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/active", ['active' => false])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', [
            'email' => 'teacher@example.com',
            'password' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        // Suspended, not deleted.
        $this->assertDatabaseHas('users', ['id' => $teacher->id]);
        $this->assertDatabaseHas('teacher_profiles', ['slug' => 'suspended-teacher', 'is_public' => true]);
    }

    public function test_deactivating_revokes_sessions_already_open(): void
    {
        $admin = $this->admin();
        $teacher = User::factory()->create();
        $teacher->createToken('api');

        $this->assertSame(1, $teacher->tokens()->count());

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/active", ['active' => false])
            ->assertOk();

        $this->assertSame(0, $teacher->fresh()->tokens()->count());
    }

    public function test_a_suspended_teacher_leaves_the_public_directory(): void
    {
        $admin = $this->admin();
        $teacher = User::factory()->create();
        TeacherProfile::create([
            'user_id' => $teacher->id,
            'slug' => 'gone-teacher',
            'headline' => 'Fizika',
            'is_public' => true,
        ]);

        $this->getJson('/api/public/teachers')->assertOk()->assertJsonFragment(['slug' => 'gone-teacher']);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/active", ['active' => false])
            ->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/public/teachers')->assertOk()->assertJsonMissing(['slug' => 'gone-teacher']);
        $this->getJson('/api/public/teachers/gone-teacher')->assertNotFound();
        $this->getJson('/api/public/teachers/sitemap')->assertOk()->assertJsonMissing(['slug' => 'gone-teacher']);
    }

    public function test_reactivating_puts_everything_back(): void
    {
        $admin = $this->admin();
        $teacher = User::factory()->create([
            'email' => 'back@example.com',
            'password' => 'password123',
        ]);
        TeacherProfile::create([
            'user_id' => $teacher->id,
            'slug' => 'back-teacher',
            'headline' => 'Kimya',
            'is_public' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/active", ['active' => false])->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/active", ['active' => true])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/public/teachers')->assertOk()->assertJsonFragment(['slug' => 'back-teacher']);
        $this->postJson('/api/login', [
            'email' => 'back@example.com',
            'password' => 'password123',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_admins_cannot_deactivate_themselves_or_each_other(): void
    {
        $admin = $this->admin();
        $other = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$admin->id}/active", ['active' => false])
            ->assertStatus(422);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/users/{$other->id}/active", ['active' => false])
            ->assertStatus(422);
    }

    public function test_non_admins_cannot_deactivate_anyone(): void
    {
        $teacher = User::factory()->create();
        $victim = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson("/api/admin/users/{$victim->id}/active", ['active' => false])
            ->assertForbidden();

        $this->assertNull($victim->fresh()->deactivated_at);
    }
}
