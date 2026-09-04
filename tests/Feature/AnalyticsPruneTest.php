<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\AnalyticsSalt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AnalyticsPruneTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $day): void
    {
        AnalyticsEvent::create([
            'site' => 'landing',
            'path' => '/',
            'visitor_hash' => 'v',
            'session_id' => 's',
            'day' => $day,
            'occurred_at' => Carbon::parse($day.' 10:00:00', 'UTC'),
        ]);
    }

    public function test_prunes_events_past_retention_and_salts_of_past_periods(): void
    {
        // 12:00 UTC on 20 September is the 20th in Baku; 30 days back is
        // 21 August, which is the first day that survives.
        Carbon::setTestNow('2026-09-20 12:00:00');
        config(['analytics.retention_days' => 30]);

        $this->event('2026-08-19');
        $this->event('2026-08-20');
        $this->event('2026-08-21');
        $this->event('2026-09-19');

        foreach (['2026-07', '2026-08', '2026-09'] as $period) {
            AnalyticsSalt::create(['period_key' => $period, 'salt' => str_repeat('a', 64), 'created_at' => now()]);
        }

        // Dry run reports without touching anything.
        $this->artisan('analytics:prune', ['--dry' => true])
            ->expectsOutputToContain('[dry-run] Pruned 2 event(s) before 2026-08-21 and 2 salt(s) outside period 2026-09.')
            ->assertExitCode(0);
        $this->assertSame(4, AnalyticsEvent::count());
        $this->assertSame(3, AnalyticsSalt::count());

        $this->artisan('analytics:prune')
            ->expectsOutputToContain('Pruned 2 event(s) before 2026-08-21 and 2 salt(s) outside period 2026-09.')
            ->assertExitCode(0);

        $this->assertSame(['2026-08-21', '2026-09-19'], AnalyticsEvent::orderBy('day')->pluck('day')->map->toDateString()->all());
        $this->assertSame(['2026-09'], AnalyticsSalt::pluck('period_key')->all());

        // Idempotent.
        $this->artisan('analytics:prune')->assertExitCode(0);
        $this->assertSame(2, AnalyticsEvent::count());
    }

    public function test_daily_rotation_keeps_only_todays_salt(): void
    {
        Carbon::setTestNow('2026-09-20 12:00:00');
        config(['analytics.salt_rotation' => 'daily']);

        AnalyticsSalt::create(['period_key' => '2026-09-19', 'salt' => str_repeat('a', 64), 'created_at' => now()]);
        AnalyticsSalt::create(['period_key' => '2026-09-20', 'salt' => str_repeat('b', 64), 'created_at' => now()]);

        $this->artisan('analytics:prune')->assertExitCode(0);

        $this->assertSame(['2026-09-20'], AnalyticsSalt::pluck('period_key')->all());
    }
}
