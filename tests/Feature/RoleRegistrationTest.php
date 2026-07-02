<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test Person',
            'email' => 'person@example.com',
            'role' => 'teacher',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ], $overrides);
    }

    public function test_teacher_registration_gets_signup_bonus(): void
    {
        config(['credits.signup_bonus' => 20]);

        $response = $this->postJson('/api/register', $this->payload());

        $response->assertCreated();
        $this->assertSame('teacher', $response->json('user.role'));
        $this->assertSame(20, $response->json('user.credits'));
    }

    public function test_hirer_registration_requires_organization_and_gets_no_bonus(): void
    {
        config(['credits.signup_bonus' => 20]);

        $this->postJson('/api/register', $this->payload(['role' => 'hirer']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('organization');

        $response = $this->postJson('/api/register', $this->payload([
            'role' => 'hirer',
            'organization' => 'Test School LLC',
        ]));

        $response->assertCreated();
        $this->assertSame('hirer', $response->json('user.role'));
        $this->assertSame('Test School LLC', $response->json('user.organization'));
        $this->assertSame(0, $response->json('user.credits'));
    }

    public function test_student_registration_works_without_organization(): void
    {
        config(['credits.signup_bonus' => 20]);

        $response = $this->postJson('/api/register', $this->payload(['role' => 'student']));

        $response->assertCreated();
        $this->assertSame('student', $response->json('user.role'));
        $this->assertSame(0, $response->json('user.credits'));
    }

    public function test_role_is_required_and_validated(): void
    {
        $payload = $this->payload();
        unset($payload['role']);

        $this->postJson('/api/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->postJson('/api/register', $this->payload(['role' => 'superuser']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');
    }

    public function test_factory_users_default_to_teacher(): void
    {
        $this->assertSame('teacher', User::factory()->create()->role);
    }
}
