<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests cover the dormant staff/student flows — re-enable all
        // roles for them (production config is teacher-only).
        config(['features.registration_roles' => ['teacher', 'staff', 'student']]);
    }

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

    public function test_registration_rejects_an_email_without_a_domain_suffix(): void
    {
        // "name@gmail" passes a plain RFC check (dotless domains are legal
        // there) and the browser's type="email", so a real typo got through.
        $this->postJson('/api/register', $this->payload(['email' => 'person@gmail']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'person@gmail']);
    }

    public function test_staff_registration_requires_organization_and_gets_no_bonus(): void
    {
        config(['credits.signup_bonus' => 20]);

        $this->postJson('/api/register', $this->payload(['role' => 'staff']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('organization');

        $response = $this->postJson('/api/register', $this->payload([
            'role' => 'staff',
            'organization' => 'Test School LLC',
        ]));

        $response->assertCreated();
        $this->assertSame('staff', $response->json('user.role'));
        $this->assertSame('Test School LLC', $response->json('user.organization'));
        $this->assertSame(0, $response->json('user.credits'));

        // A staff registration creates the qurum entity + owner membership.
        $this->assertSame('Test School LLC', $response->json('user.org_memberships.0.name'));
        $this->assertSame('admin', $response->json('user.org_memberships.0.org_role'));
        $this->assertSame('active', $response->json('user.org_memberships.0.status'));
        $this->assertDatabaseHas('organizations', ['name' => 'Test School LLC']);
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
