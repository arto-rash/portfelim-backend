<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Material;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentMaterialsTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private User $student;

    private Classroom $classroom;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();
        $this->student = User::factory()->student()->create();

        $this->classroom = $this->teacher->classrooms()->create([
            'name' => '9A',
            'join_code' => Classroom::generateJoinCode(),
        ]);
        $entry = $this->teacher->rosterStudents()->create([
            'name' => $this->student->name,
            'email' => $this->student->email,
            'linked_user_id' => $this->student->id,
        ]);
        $this->classroom->students()->attach($entry->id);
    }

    private function makeMaterial(array $attrs = []): Material
    {
        return $this->teacher->materials()->create(array_merge([
            'title' => 'Fractions notes',
            'kind' => 'notes',
            'language' => 'English',
            'status' => Material::STATUS_COMPLETED,
            'content' => "## Fractions\n\n- halves\n- quarters",
        ], $attrs));
    }

    public function test_teacher_shares_material_only_to_own_classes(): void
    {
        $material = $this->makeMaterial();
        $foreignClass = User::factory()->create()->classrooms()->create([
            'name' => 'X', 'join_code' => Classroom::generateJoinCode(),
        ]);

        $response = $this->actingAs($this->teacher, 'sanctum')
            ->patchJson("/api/materials/{$material->id}/classes", [
                'classroom_ids' => [$this->classroom->id, $foreignClass->id],
            ])
            ->assertOk();

        // The foreign class silently drops out of the intersection.
        $this->assertSame([$this->classroom->id], $response->json('classroom_ids'));
    }

    public function test_student_sees_and_reads_class_materials(): void
    {
        $material = $this->makeMaterial();
        $material->classrooms()->attach($this->classroom->id);

        // Unshared/processing materials stay invisible.
        $this->makeMaterial(['title' => 'Private draft']);
        $processing = $this->makeMaterial(['title' => 'Cooking', 'status' => Material::STATUS_PROCESSING]);
        $processing->classrooms()->attach($this->classroom->id);

        $list = $this->actingAs($this->student, 'sanctum')
            ->getJson('/api/student/materials')
            ->assertOk();

        $this->assertCount(1, $list->json());
        $this->assertSame('Fractions notes', $list->json('0.title'));
        $this->assertSame($this->teacher->name, $list->json('0.teacher'));
        $this->assertSame(['9A'], $list->json('0.classrooms'));

        $detail = $this->actingAs($this->student, 'sanctum')
            ->getJson("/api/student/materials/{$material->id}")
            ->assertOk();
        $this->assertStringContainsString('<h2>Fractions</h2>', $detail->json('content_html'));
    }

    public function test_outsiders_cannot_read_class_materials(): void
    {
        $material = $this->makeMaterial();
        $material->classrooms()->attach($this->classroom->id);

        // A student from another class sees nothing.
        $other = User::factory()->student()->create();
        $this->actingAs($other, 'sanctum')->getJson('/api/student/materials')
            ->assertOk()->assertJsonCount(0);
        $this->actingAs($other, 'sanctum')->getJson("/api/student/materials/{$material->id}")
            ->assertNotFound();

        // Unsharing revokes access.
        $material->classrooms()->detach();
        $this->actingAs($this->student, 'sanctum')->getJson("/api/student/materials/{$material->id}")
            ->assertNotFound();
    }
}
