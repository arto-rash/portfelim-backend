<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RosterTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_crud_roster_students(): void
    {
        $teacher = User::factory()->create();

        $id = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/roster', [
                'name' => 'Nigar',
                'email' => 'Nigar@Example.com',
                'phone' => '+994501234567',
            ])
            ->assertCreated()
            ->assertJsonPath('email', 'nigar@example.com') // lowercased
            ->json('id');

        $this->actingAs($teacher, 'sanctum')->getJson('/api/roster')
            ->assertOk()
            ->assertJsonCount(1);

        $this->actingAs($teacher, 'sanctum')
            ->patchJson("/api/roster/{$id}", ['name' => 'Nigar A.', 'email' => 'nigar@example.com'])
            ->assertOk()
            ->assertJsonPath('name', 'Nigar A.');

        $this->actingAs($teacher, 'sanctum')->deleteJson("/api/roster/{$id}")->assertOk();
        $this->actingAs($teacher, 'sanctum')->getJson('/api/roster')->assertJsonCount(0);
    }

    public function test_duplicate_email_rejected_per_teacher_but_allowed_across_teachers(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();

        $this->actingAs($a, 'sanctum')
            ->postJson('/api/roster', ['name' => 'X', 'email' => 'kid@example.com'])
            ->assertCreated();

        $this->actingAs($a, 'sanctum')
            ->postJson('/api/roster', ['name' => 'Y', 'email' => 'kid@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        // A different teacher can have the same student.
        $this->actingAs($b, 'sanctum')
            ->postJson('/api/roster', ['name' => 'Z', 'email' => 'kid@example.com'])
            ->assertCreated();

        // Two email-less entries don't collide.
        $this->actingAs($a, 'sanctum')->postJson('/api/roster', ['name' => 'P'])->assertCreated();
        $this->actingAs($a, 'sanctum')->postJson('/api/roster', ['name' => 'Q'])->assertCreated();
    }

    public function test_roster_is_owner_scoped(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();

        $id = $this->actingAs($a, 'sanctum')
            ->postJson('/api/roster', ['name' => 'Mine'])
            ->json('id');

        $this->actingAs($b, 'sanctum')->getJson('/api/roster')->assertJsonCount(0);
        $this->actingAs($b, 'sanctum')->patchJson("/api/roster/{$id}", ['name' => 'Stolen'])->assertNotFound();
        $this->actingAs($b, 'sanctum')->deleteJson("/api/roster/{$id}")->assertNotFound();
    }

    public function test_other_roles_cannot_access_roster(): void
    {
        $staff = User::factory()->staff()->create();
        $student = User::factory()->student()->create();

        $this->actingAs($staff, 'sanctum')->getJson('/api/roster')->assertForbidden();
        $this->actingAs($student, 'sanctum')->getJson('/api/roster')->assertForbidden();
    }
}
