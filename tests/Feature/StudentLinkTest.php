<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Student accounts are dormant — re-enable their registration here.
        config(['features.registration_roles' => ['teacher', 'staff', 'student']]);
    }

    public function test_roster_entry_links_to_existing_student_account(): void
    {
        $teacher = User::factory()->create();
        $student = User::factory()->student()->create(['email' => 'kid@example.com']);

        $response = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/roster', ['name' => 'Kid', 'email' => 'KID@example.com']);

        $response->assertCreated();
        $this->assertSame($student->id, $teacher->rosterStudents()->first()->linked_user_id);
    }

    public function test_registering_student_claims_waiting_roster_entries(): void
    {
        $teacherA = User::factory()->create();
        $teacherB = User::factory()->create();
        $teacherA->rosterStudents()->create(['name' => 'Kid', 'email' => 'kid@example.com']);
        $teacherB->rosterStudents()->create(['name' => 'Kid', 'email' => 'kid@example.com']);

        $this->postJson('/api/register', [
            'name' => 'Kid Person',
            'email' => 'Kid@Example.com',
            'role' => 'student',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated();

        $studentId = User::whereRaw("lower(email) = 'kid@example.com'")->first()->id;
        $this->assertSame($studentId, $teacherA->rosterStudents()->first()->linked_user_id);
        $this->assertSame($studentId, $teacherB->rosterStudents()->first()->linked_user_id);
    }

    public function test_teacher_account_email_does_not_link(): void
    {
        $teacher = User::factory()->create();
        User::factory()->create(['email' => 'colleague@example.com']); // teacher role

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/roster', ['name' => 'C', 'email' => 'colleague@example.com'])
            ->assertCreated();

        $this->assertNull($teacher->rosterStudents()->first()->linked_user_id);
    }

    public function test_registering_teacher_does_not_claim_roster_entries(): void
    {
        $teacher = User::factory()->create();
        $teacher->rosterStudents()->create(['name' => 'X', 'email' => 'x@example.com']);

        $this->postJson('/api/register', [
            'name' => 'X Person',
            'email' => 'x@example.com',
            'role' => 'teacher',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated();

        $this->assertNull($teacher->rosterStudents()->first()->linked_user_id);
    }

    public function test_changing_roster_email_relinks_or_unlinks(): void
    {
        $teacher = User::factory()->create();
        $student = User::factory()->student()->create(['email' => 'kid@example.com']);

        $id = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/roster', ['name' => 'Kid', 'email' => 'kid@example.com'])
            ->json('id');
        $this->assertSame($student->id, $teacher->rosterStudents()->first()->linked_user_id);

        // Change to an email with no account → unlink.
        $this->actingAs($teacher, 'sanctum')
            ->patchJson("/api/roster/{$id}", ['name' => 'Kid', 'email' => 'other@example.com'])
            ->assertOk();
        $this->assertNull($teacher->rosterStudents()->first()->fresh()->linked_user_id);
    }
}
