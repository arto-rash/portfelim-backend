<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\User;
use App\Support\LocalTime;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Stored and served in UTC, but a day is a Baku day (UTC+4): 21:30 UTC on
 * the 11th is 01:30 on the 12th for everyone using the product.
 */
class BakuTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.premium' => true]);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function purchase(User $user, string $utc, float $amount): void
    {
        $p = Purchase::create(['user_id' => $user->id, 'kind' => 'premium', 'amount_azn' => $amount]);
        $p->forceFill(['created_at' => $utc, 'updated_at' => $utc])->save();
    }

    public function test_local_time_helpers(): void
    {
        $this->assertSame('Asia/Baku', LocalTime::zone());
        $this->assertSame('2026-10-11 20:00:00', LocalTime::startOfDay('2026-10-12')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-12 19:59:59', LocalTime::endOfDay('2026-10-12')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-12', LocalTime::day(LocalTime::parse('2026-10-11T21:30:00Z')));
        // An offset is honoured; a bare wall-clock time is Baku time.
        $this->assertSame('2026-10-12 06:00:00', LocalTime::parse('2026-10-12T10:00:00+04:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-12 06:00:00', LocalTime::parse('2026-10-12T10:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-12 06:00:00', LocalTime::parse('2026-10-12T06:00:00.000Z')->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', LocalTime::parse('2026-10-12T10:00:00+04:00')->tzName);
        $this->assertNull(LocalTime::parse(''));
        $this->assertSame('2026-12-31 19:59:59', LocalTime::until('2026-12-31')->format('Y-m-d H:i:s'));

        $this->travelTo('2026-10-11 21:30:00');
        $this->assertSame('2026-10-12', LocalTime::today());
        $this->travelTo('2026-10-31 21:00:00');
        $this->assertSame('2026-11-01 00:00:00', LocalTime::startOfMonth()->setTimezone('Asia/Baku')->format('Y-m-d H:i:s'));
    }

    public function test_revenue_days_are_baku_days(): void
    {
        $teacher = User::factory()->create();
        $this->purchase($teacher, '2026-10-11 21:30:00', 5);  // 12 Oct 01:30 Baku
        $this->purchase($teacher, '2026-10-12 08:00:00', 7);  // 12 Oct 12:00 Baku
        $this->purchase($teacher, '2026-10-12 20:30:00', 11); // 13 Oct 00:30 Baku
        $this->purchase($teacher, '2026-10-11 19:00:00', 3);  // 11 Oct 23:00 Baku

        $res = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/revenue?from=2026-10-12&to=2026-10-12')
            ->assertOk();
        $this->assertEquals(12, $res->json('summary.total_azn'));
        $this->assertSame([['day' => '2026-10-12', 'total_azn' => 12, 'count' => 2]], $res->json('by_day'));

        $all = $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/revenue')->assertOk();
        $this->assertSame(
            [['2026-10-13', 11], ['2026-10-12', 12], ['2026-10-11', 3]],
            array_map(fn ($d) => [$d['day'], $d['total_azn']], $all->json('by_day')),
        );
    }

    public function test_this_month_revenue_starts_at_baku_midnight(): void
    {
        $this->travelTo('2026-11-05 10:00:00');
        $teacher = User::factory()->create();
        $this->purchase($teacher, '2026-10-31 21:00:00', 5); // 1 Nov 01:00 Baku
        $this->purchase($teacher, '2026-10-31 19:00:00', 9); // 31 Oct 23:00 Baku

        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/overview')
            ->assertOk()
            ->assertJsonPath('revenue.this_month_azn', 5);
    }

    public function test_admin_premium_date_runs_through_that_baku_day(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/admin/users/{$teacher->id}/teacher-profile", ['premium_until' => '2026-12-31', 'listing_until' => null])
            ->assertOk()
            ->assertJsonPath('teacher_profile.premium_until', '2026-12-31T19:59:59+00:00');

        $profile = $teacher->teacherProfile()->first();
        $this->travelTo('2026-12-31 19:00:00'); // 23:00 Baku on the 31st
        $this->assertTrue($profile->fresh()->isPremium());
        $this->travelTo('2026-12-31 20:00:01'); // 1 Jan in Baku
        $this->assertFalse($profile->fresh()->isPremium());
    }

    public function test_teacher_today_is_the_baku_day(): void
    {
        $this->travelTo('2026-10-12 06:00:00'); // 10:00 Baku
        $teacher = User::factory()->create();
        $student = $teacher->rosterStudents()->create(['name' => 'Nigar']);
        foreach (['Today early' => '2026-10-11 21:30:00', 'Tomorrow early' => '2026-10-12 21:30:00'] as $title => $at) {
            $teacher->lessons()->create([
                'roster_student_id' => $student->id,
                'title' => $title,
                'starts_at' => $at,
                'ends_at' => now()->parse($at)->addHour(),
            ]);
        }

        $res = $this->actingAs($teacher, 'sanctum')->getJson('/api/teacher/overview')->assertOk();
        $this->assertSame(['Today early'], array_column($res->json('today_lessons'), 'title'));
        $this->assertSame(2, $res->json('week_lessons_count'));
    }

    public function test_weekly_lessons_run_through_the_baku_until_day(): void
    {
        $teacher = User::factory()->create();
        $student = $teacher->rosterStudents()->create(['name' => 'Nigar']);

        // Mondays 01:30 Baku (Sunday 21:30 UTC), until Monday 19 Oct.
        $this->actingAs($teacher, 'sanctum')->postJson('/api/lessons', [
            'roster_student_id' => $student->id,
            'title' => 'Late',
            'starts_at' => '2026-10-11T21:30:00Z',
            'ends_at' => '2026-10-11T22:30:00Z',
            'recurs_weekly' => true,
            'recurrence_until' => '2026-10-19',
        ])->assertCreated();

        $starts = array_column($this->actingAs($teacher, 'sanctum')
            ->getJson('/api/lessons?from='.urlencode('2026-10-05T00:00:00Z').'&to='.urlencode('2026-11-05T00:00:00Z'))
            ->assertOk()
            ->json(), 'starts_at');

        // 12 Oct and 19 Oct in Baku; the 19th's lesson is 18 Oct in UTC.
        $this->assertSame(['2026-10-11T21:30:00+00:00', '2026-10-18T21:30:00+00:00'], $starts);
    }

    public function test_quiz_times_are_stored_as_utc_instants(): void
    {
        $teacher = User::factory()->create();
        $group = (string) Str::uuid();
        QuestionSet::create([
            'user_id' => $teacher->id, 'group_id' => $group, 'variant_number' => 1, 'title' => 'Exam',
            'language' => 'English', 'num_mcq' => 1, 'num_open' => 0, 'status' => 'completed', 'credits_spent' => 0,
        ]);

        // The app sends toISOString() (Z); an offset or a bare Baku time mean the same instant.
        $id = $this->actingAs($teacher, 'sanctum')->postJson("/api/groups/{$group}/share", [
            'opens_at' => '2026-10-12T10:00:00+04:00',
            'expires_at' => '2026-10-12T12:00',
        ])->assertOk()->json('id');

        $quiz = Quiz::findOrFail($id);
        $this->assertSame('2026-10-12 06:00:00', $quiz->opens_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-12 08:00:00', $quiz->expires_at->format('Y-m-d H:i:s'));

        $this->actingAs($teacher, 'sanctum')
            ->patchJson("/api/quizzes/{$id}", ['expires_at' => '2026-10-13T09:00:00+04:00'])
            ->assertOk()
            ->assertJsonPath('expires_at', '2026-10-13T05:00:00.000000Z');

        $this->travelTo('2026-10-13 04:59:00');
        $this->assertFalse($quiz->fresh()->isExpired());
        $this->travelTo('2026-10-13 05:00:01');
        $this->assertTrue($quiz->fresh()->isExpired());
    }

    public function test_nightly_jobs_run_on_baku_time(): void
    {
        $this->artisan('schedule:list')->assertSuccessful(); // registers the schedule
        $events = collect(app(Schedule::class)->events());

        foreach (['accounts:purge' => '0 0', 'photo:prune' => '15 0', 'analytics:prune' => '30 23'] as $command => $utc) {
            $event = $events->first(fn ($e) => str_ends_with((string) $e->command, $command));
            $this->assertNotNull($event, $command);
            $this->assertSame('Asia/Baku', (string) $event->timezone, $command);
            // 04:00 / 04:15 / 03:30 Baku, i.e. these UTC minutes and hours.
            $next = $event->nextRunDate()->utc();
            $this->assertSame($utc, ((int) $next->format('i')).' '.$next->format('G'), $command);
        }
    }
}
