<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.premium' => true]);
    }

    public function test_overview_returns_counts_and_today_lessons(): void
    {
        // "Today" is the Baku day; pin the clock so 15:00 UTC (19:00 Baku)
        // is today whatever time the suite runs.
        $this->travelTo('2026-10-12 08:00:00');
        $teacher = User::factory()->create(['credits' => 17]);

        // Today's lesson + one next week (only today's shows in today_lessons).
        $student = $teacher->rosterStudents()->create(['name' => 'Nigar']);
        $teacher->lessons()->create([
            'roster_student_id' => $student->id,
            'title' => 'Algebra',
            'starts_at' => now()->setTime(15, 0),
            'ends_at' => now()->setTime(16, 0),
        ]);
        $teacher->lessons()->create([
            'roster_student_id' => $student->id,
            'title' => 'Geometry',
            'starts_at' => now()->addDays(3)->setTime(15, 0),
            'ends_at' => now()->addDays(3)->setTime(16, 0),
        ]);

        // One exam set (single, completed).
        $teacher->questionSets()->create([
            'variant_number' => 1,
            'title' => 'Test exam',
            'language' => 'English',
            'num_mcq' => 2,
            'num_open' => 0,
            'status' => 'completed',
            'credits_spent' => 2,
        ]);

        // One application to a qurum job.
        $staff = User::factory()->staff()->create();
        $post = $staff->jobPosts()->create(['title' => 'Math teacher', 'description' => 'desc']);
        $post->applications()->create(['user_id' => $teacher->id]);

        $response = $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/teacher/overview')
            ->assertOk();

        $this->assertSame(17, $response->json('credits'));
        $this->assertFalse($response->json('premium.active'));
        $this->assertCount(1, $response->json('today_lessons'));
        $this->assertSame('Algebra', $response->json('today_lessons.0.title'));
        $this->assertSame(2, $response->json('week_lessons_count'));
        $this->assertSame(1, $response->json('exams.total'));
        $this->assertSame(0, $response->json('exams.processing'));
        $this->assertSame('Test exam', $response->json('exams.recent.0.title'));
        $this->assertSame(1, $response->json('applications.total'));
        $this->assertSame(1, $response->json('applications.pending'));
        $this->assertSame('Math teacher', $response->json('applications.recent.0.job.title'));
        $this->assertFalse($response->json('profile.exists'));
    }

    public function test_overview_reports_premium_and_profile_state(): void
    {
        $teacher = User::factory()->create();
        $this->actingAs($teacher, 'sanctum')->postJson('/api/premium/activate');
        $this->actingAs($teacher, 'sanctum')->patchJson('/api/teacher-profile', [
            'headline' => 'Math teacher',
            'phone' => '+994 50 111 22 33',
            'subjects' => ['riyaziyyat'],
            'grades' => ['9'],
            'rates' => [['mode' => 'online', 'price_azn' => 20]],
            'is_public' => true,
        ])->assertOk();

        $response = $this->actingAs($teacher, 'sanctum')->getJson('/api/teacher/overview');

        $this->assertTrue($response->json('premium.active'));
        $this->assertTrue($response->json('profile.exists'));
        $this->assertTrue($response->json('profile.is_public'));
    }

    public function test_overview_is_teacher_only(): void
    {
        $this->actingAs(User::factory()->staff()->create(), 'sanctum')
            ->getJson('/api/teacher/overview')
            ->assertForbidden();

        $this->actingAs(User::factory()->student()->create(), 'sanctum')
            ->getJson('/api/teacher/overview')
            ->assertForbidden();
    }
}
