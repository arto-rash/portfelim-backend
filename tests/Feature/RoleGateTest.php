<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_access_teacher_endpoints(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/question-sets')
            ->assertOk();

        $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/credits')
            ->assertOk();
    }

    public function test_hirer_and_student_are_blocked_from_teacher_endpoints(): void
    {
        foreach ([User::factory()->hirer(), User::factory()->student()] as $factory) {
            $user = $factory->create();

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/question-sets')
                ->assertForbidden();

            $this->actingAs($user, 'sanctum')
                ->postJson('/api/credits/purchase', ['pack' => 'starter'])
                ->assertForbidden();

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/quizzes')
                ->assertForbidden();
        }
    }

    public function test_role_agnostic_endpoints_work_for_all_roles(): void
    {
        foreach ([User::factory(), User::factory()->hirer(), User::factory()->student()] as $factory) {
            $user = $factory->create();

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/me')
                ->assertOk()
                ->assertJsonPath('role', $user->role);
        }
    }

    public function test_guests_get_401_not_403(): void
    {
        $this->getJson('/api/question-sets')->assertUnauthorized();
    }
}
