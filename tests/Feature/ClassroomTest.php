<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassroomTest extends TestCase
{
    use RefreshDatabase;

    private function makeClass(User $teacher, array $attrs = []): Classroom
    {
        return $teacher->classrooms()->create(array_merge([
            'name' => '9A',
            'join_code' => Classroom::generateJoinCode(),
        ], $attrs));
    }

    public function test_teacher_can_crud_classes(): void
    {
        $teacher = User::factory()->create();

        $id = $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/classrooms', ['name' => '9A', 'subject' => 'Maths'])
            ->assertCreated()
            ->json('id');

        $this->actingAs($teacher, 'sanctum')->getJson('/api/classrooms')
            ->assertOk()
            ->assertJsonCount(1);

        $this->actingAs($teacher, 'sanctum')
            ->patchJson("/api/classrooms/{$id}", ['name' => '9B'])
            ->assertOk()
            ->assertJsonPath('name', '9B');

        $this->actingAs($teacher, 'sanctum')->deleteJson("/api/classrooms/{$id}")->assertOk();
        $this->assertSame(0, Classroom::count());
    }

    public function test_classes_are_scoped_to_their_teacher(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $class = $this->makeClass($a);

        $this->actingAs($b, 'sanctum')->getJson("/api/classrooms/{$class->id}")->assertNotFound();
        $this->actingAs($b, 'sanctum')->deleteJson("/api/classrooms/{$class->id}")->assertNotFound();
    }

    public function test_add_student_creates_and_links_roster_entry(): void
    {
        $teacher = User::factory()->create();
        $class = $this->makeClass($teacher);
        $student = User::factory()->student()->create(['email' => 'ali@example.com']);

        // New member by name+email → roster entry created AND linked by email.
        $response = $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/classrooms/{$class->id}/students", ['name' => 'Ali', 'email' => 'ali@example.com'])
            ->assertCreated();

        $this->assertTrue($response->json('linked'));
        $this->assertSame(1, $class->students()->count());
        $this->assertSame(1, $teacher->rosterStudents()->count());

        // Adding the same email again dedupes (same roster entry, no new row).
        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/classrooms/{$class->id}/students", ['name' => 'Ali Again', 'email' => 'ali@example.com'])
            ->assertCreated();
        $this->assertSame(1, $class->students()->count());
        $this->assertSame(1, $teacher->rosterStudents()->count());

        $this->assertTrue($class->hasStudentUser($student));
    }

    public function test_add_existing_roster_student(): void
    {
        $teacher = User::factory()->create();
        $class = $this->makeClass($teacher);
        $entry = $teacher->rosterStudents()->create(['name' => 'Leyla']);

        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/classrooms/{$class->id}/students", ['roster_student_id' => $entry->id])
            ->assertCreated();

        $this->assertSame(1, $class->students()->count());

        // Another teacher's roster entry can't be attached.
        $foreign = User::factory()->create()->rosterStudents()->create(['name' => 'X']);
        $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/classrooms/{$class->id}/students", ['roster_student_id' => $foreign->id])
            ->assertNotFound();
    }

    public function test_student_joins_by_code_creating_linked_roster_entry(): void
    {
        $teacher = User::factory()->create();
        $class = $this->makeClass($teacher);
        $student = User::factory()->student()->create();

        // Public preview.
        $this->getJson("/api/class-invites/{$class->join_code}")
            ->assertOk()
            ->assertJsonPath('teacher', $teacher->name);

        $this->actingAs($student, 'sanctum')
            ->postJson('/api/class-invites/'.strtolower($class->join_code).'/join')
            ->assertOk();

        $entry = $teacher->rosterStudents()->first();
        $this->assertNotNull($entry);
        $this->assertSame($student->id, $entry->linked_user_id);
        $this->assertTrue($class->hasStudentUser($student));

        // Joining twice is idempotent.
        $this->actingAs($student, 'sanctum')
            ->postJson("/api/class-invites/{$class->join_code}/join")
            ->assertOk();
        $this->assertSame(1, $class->students()->count());
        $this->assertSame(1, $teacher->rosterStudents()->count());
    }

    public function test_student_join_links_preexisting_unlinked_roster_email_row(): void
    {
        $teacher = User::factory()->create();
        $class = $this->makeClass($teacher);
        $entry = $teacher->rosterStudents()->create(['name' => 'Nigar', 'email' => 'NIGAR@example.com']);

        $student = User::factory()->student()->create(['email' => 'nigar@example.com']);

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/class-invites/{$class->join_code}/join")
            ->assertOk();

        // The existing entry was linked and reused — no duplicate row.
        $this->assertSame(1, $teacher->rosterStudents()->count());
        $this->assertSame($student->id, $entry->fresh()->linked_user_id);
        $this->assertTrue($class->hasStudentUser($student));
    }

    public function test_only_students_can_join_and_teachers_cannot_join(): void
    {
        $teacher = User::factory()->create();
        $class = $this->makeClass($teacher);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/class-invites/{$class->join_code}/join")
            ->assertForbidden();

        $this->actingAs(User::factory()->staff()->create(), 'sanctum')
            ->postJson("/api/class-invites/{$class->join_code}/join")
            ->assertForbidden();
    }

    public function test_student_sees_their_classes(): void
    {
        $teacher = User::factory()->create();
        $class = $this->makeClass($teacher, ['name' => '11C']);
        $student = User::factory()->student()->create();

        $this->actingAs($student, 'sanctum')->getJson('/api/student/classes')
            ->assertOk()
            ->assertJsonCount(0);

        $this->actingAs($student, 'sanctum')->postJson("/api/class-invites/{$class->join_code}/join");

        $response = $this->actingAs($student, 'sanctum')->getJson('/api/student/classes')->assertOk();
        $this->assertSame('11C', $response->json('0.name'));
        $this->assertSame($teacher->name, $response->json('0.teacher'));
    }

    public function test_remove_student_and_code_regeneration(): void
    {
        $teacher = User::factory()->create();
        $class = $this->makeClass($teacher);
        $entry = $teacher->rosterStudents()->create(['name' => 'Ali']);
        $class->students()->attach($entry->id);

        $this->actingAs($teacher, 'sanctum')
            ->deleteJson("/api/classrooms/{$class->id}/students/{$entry->id}")
            ->assertOk();
        $this->assertSame(0, $class->students()->count());
        // The roster entry itself survives (it's the teacher's contact list).
        $this->assertSame(1, $teacher->rosterStudents()->count());

        $old = $class->join_code;
        $new = $this->actingAs($teacher, 'sanctum')
            ->postJson("/api/classrooms/{$class->id}/code/regenerate")
            ->assertOk()
            ->json('join_code');
        $this->assertNotSame($old, $new);
        $this->getJson("/api/class-invites/{$old}")->assertNotFound();
    }
}
