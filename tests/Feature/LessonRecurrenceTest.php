<?php

namespace Tests\Feature;

use App\Models\RosterStudent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LessonRecurrenceTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private RosterStudent $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = User::factory()->create();
        $this->student = $this->teacher->rosterStudents()->create(['name' => 'Nigar']);
    }

    private function createLesson(array $attrs = [])
    {
        return $this->actingAs($this->teacher, 'sanctum')->postJson('/api/lessons', array_merge([
            'roster_student_id' => $this->student->id,
            'title' => 'Math lesson',
            'starts_at' => '2026-07-06T15:00:00Z', // a Monday
            'ends_at' => '2026-07-06T16:00:00Z',
        ], $attrs));
    }

    private function occurrences(string $from, string $to): array
    {
        return $this->actingAs($this->teacher, 'sanctum')
            ->getJson('/api/lessons?from='.urlencode($from).'&to='.urlencode($to))
            ->assertOk()
            ->json();
    }

    public function test_single_lesson_appears_only_inside_window(): void
    {
        $this->createLesson()->assertCreated();

        $this->assertCount(1, $this->occurrences('2026-07-06T00:00:00Z', '2026-07-13T00:00:00Z'));
        $this->assertCount(0, $this->occurrences('2026-07-13T00:00:00Z', '2026-07-20T00:00:00Z'));
    }

    public function test_weekly_lesson_expands_within_window(): void
    {
        $this->createLesson(['recurs_weekly' => true])->assertCreated();

        // 4-week window starting on the first occurrence → 4 Mondays.
        $occurrences = $this->occurrences('2026-07-06T00:00:00Z', '2026-08-02T23:59:59Z');
        $this->assertCount(4, $occurrences);

        // Duration preserved on every occurrence.
        foreach ($occurrences as $occ) {
            $this->assertSame(
                3600,
                strtotime($occ['ends_at']) - strtotime($occ['starts_at']),
            );
        }

        // A later window still yields occurrences (open-ended series).
        $this->assertCount(2, $this->occurrences('2026-09-07T00:00:00Z', '2026-09-20T23:59:59Z'));
    }

    public function test_recurrence_until_clips_the_series(): void
    {
        $this->createLesson([
            'recurs_weekly' => true,
            'recurrence_until' => '2026-07-20', // covers Jul 6, 13, 20
        ])->assertCreated();

        $this->assertCount(3, $this->occurrences('2026-07-01T00:00:00Z', '2026-08-31T23:59:59Z'));
    }

    public function test_window_larger_than_62_days_is_rejected(): void
    {
        $this->actingAs($this->teacher, 'sanctum')
            ->getJson('/api/lessons?from=2026-07-01T00:00:00Z&to=2026-10-01T00:00:00Z')
            ->assertUnprocessable();
    }

    public function test_lessons_are_teacher_scoped(): void
    {
        $this->createLesson(['recurs_weekly' => true]);

        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')
            ->getJson('/api/lessons?from=2026-07-06T00:00:00Z&to=2026-07-13T00:00:00Z')
            ->assertOk()
            ->assertJsonCount(0);
    }

    public function test_cannot_schedule_for_another_teachers_student(): void
    {
        $other = User::factory()->create();
        $foreign = $other->rosterStudents()->create(['name' => 'Someone']);

        $this->createLesson(['roster_student_id' => $foreign->id])->assertNotFound();
    }

    public function test_ends_at_must_be_after_starts_at(): void
    {
        $this->createLesson(['ends_at' => '2026-07-06T14:00:00Z'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ends_at');
    }

    public function test_edit_and_delete_apply_to_whole_series(): void
    {
        $id = $this->createLesson(['recurs_weekly' => true])->json('id');

        $this->actingAs($this->teacher, 'sanctum')
            ->patchJson("/api/lessons/{$id}", [
                'roster_student_id' => $this->student->id,
                'title' => 'Moved lesson',
                'starts_at' => '2026-07-07T15:00:00Z', // Tuesday now
                'ends_at' => '2026-07-07T16:00:00Z',
                'recurs_weekly' => true,
            ])
            ->assertOk();

        $occurrences = $this->occurrences('2026-07-06T00:00:00Z', '2026-07-19T23:59:59Z');
        $this->assertCount(2, $occurrences);
        $this->assertSame('Moved lesson', $occurrences[0]['title']);

        $this->actingAs($this->teacher, 'sanctum')->deleteJson("/api/lessons/{$id}")->assertOk();
        $this->assertCount(0, $this->occurrences('2026-07-06T00:00:00Z', '2026-07-19T23:59:59Z'));
    }
}
