<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The admin report over a hand-built events table. Rows are inserted
 * directly (ingest has its own tests) with the same Baku-day bucketing.
 */
class AnalyticsReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-20 12:00:00');
    }

    /**
     * Accounts count as sign-ups, so every helper user is backdated out of
     * the ranges the tests query.
     */
    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['created_at' => '2020-01-01 00:00:00'], $attrs));
    }

    private function admin(): User
    {
        return $this->user(['is_admin' => true]);
    }

    /** An event at a UTC instant, bucketed into its Baku day like ingest does. */
    private function event(string $at, array $attrs = []): AnalyticsEvent
    {
        $occurred = Carbon::parse($at, 'UTC');

        return AnalyticsEvent::create(array_merge([
            'site' => 'landing',
            'event' => 'pageview',
            'path' => '/',
            'visitor_hash' => 'v1',
            'session_id' => 's1',
            'device' => 'desktop',
            'browser' => 'Chrome',
            'os' => 'Windows',
            'day' => $occurred->copy()->setTimezone('Asia/Baku')->toDateString(),
            'occurred_at' => $occurred,
        ], $attrs));
    }

    private function report(string $query = ''): TestResponse
    {
        return $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/analytics'.($query !== '' ? "?{$query}" : ''))
            ->assertOk();
    }

    public function test_report_requires_an_admin(): void
    {
        $this->getJson('/api/admin/analytics')->assertUnauthorized();

        $teacher = User::factory()->create();
        $this->actingAs($teacher, 'sanctum')->getJson('/api/admin/analytics')->assertForbidden();
        $this->actingAs($teacher, 'sanctum')->getJson('/api/admin/analytics/breakdown?dimension=pages')->assertForbidden();
    }

    public function test_summary_counts_views_visits_visitors_and_engagement(): void
    {
        $member = $this->user();

        // Session 1: two pages five minutes apart. Session 2: one page.
        $this->event('2026-09-10 10:00:00', ['path' => '/']);
        $this->event('2026-09-10 10:05:00', ['path' => '/teachers']);
        $this->event('2026-09-10 10:30:00', ['visitor_hash' => 'v2', 'session_id' => 's2', 'user_id' => $member->id]);

        $summary = $this->report('from=2026-09-10&to=2026-09-10')->json('summary');

        $this->assertSame(3, $summary['pageviews']);
        $this->assertSame(2, $summary['visits']);
        $this->assertSame(2, $summary['visitors']);
        $this->assertSame(1, $summary['users']);
        $this->assertSame(0, $summary['signups']);
        $this->assertEquals(1.5, $summary['views_per_visit']);
        $this->assertEquals(50, $summary['bounce_rate']);
        $this->assertSame(150, $summary['avg_visit_seconds']);
        $this->assertSame(0, $summary['live_visitors']);
    }

    public function test_range_and_site_filters_apply(): void
    {
        $this->event('2026-09-01 10:00:00');
        $this->event('2026-09-05 10:00:00', ['site' => 'app', 'visitor_hash' => 'v2', 'session_id' => 's2']);
        $this->event('2026-09-10 10:00:00', ['visitor_hash' => 'v3', 'session_id' => 's3']);

        $this->assertSame(2, $this->report('from=2026-09-01&to=2026-09-05')->json('summary.pageviews'));
        $this->assertSame(1, $this->report('from=2026-09-01&to=2026-09-05&site=app')->json('summary.pageviews'));
        $this->assertSame(1, $this->report('from=2026-09-01&to=2026-09-05&site=landing')->json('summary.pageviews'));
        $this->assertSame(1, $this->report('from=2026-09-10&to=2026-09-10')->json('summary.pageviews'));
        $this->assertSame(0, $this->report('from=2026-09-11&to=2026-09-12')->json('summary.pageviews'));
    }

    public function test_series_is_zero_filled_in_baku_days(): void
    {
        $this->event('2026-09-01 08:00:00');
        // 21:30 UTC on the 2nd is the 3rd in Baku.
        $this->event('2026-09-02 21:30:00', ['visitor_hash' => 'v2', 'session_id' => 's2']);

        $series = $this->report('from=2026-09-01&to=2026-09-04')->json('series');

        $this->assertSame(['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04'], array_column($series, 'day'));
        $this->assertSame([1, 0, 1, 0], array_column($series, 'pageviews'));
        $this->assertSame([1, 0, 1, 0], array_column($series, 'visitors'));
        $this->assertSame([0, 0, 0, 0], array_column($series, 'signups'));
    }

    public function test_previous_window_immediately_precedes_the_range(): void
    {
        $this->event('2026-08-31 10:00:00');
        $this->event('2026-09-03 10:00:00');
        $this->event('2026-09-03 11:00:00');
        $this->event('2026-09-10 10:00:00');

        // 8–14 September is seven days; the previous window is 1–7.
        $response = $this->report('from=2026-09-08&to=2026-09-14');

        $this->assertSame(7, $response->json('range.days'));
        $this->assertSame(1, $response->json('summary.pageviews'));
        $this->assertSame(2, $response->json('previous.pageviews'));
        $this->assertArrayNotHasKey('live_visitors', $response->json('previous'));
    }

    public function test_top_pages_and_entry_pages(): void
    {
        $this->event('2026-09-10 10:00:00', ['path' => '/']);
        $this->event('2026-09-10 10:01:00', ['path' => '/teachers']);
        $this->event('2026-09-10 10:02:00', ['path' => '/teachers']);
        $this->event('2026-09-10 10:00:00', ['path' => '/teachers', 'visitor_hash' => 'v2', 'session_id' => 's2']);
        $this->event('2026-09-10 10:00:00', ['path' => '/about', 'visitor_hash' => 'v3', 'session_id' => 's3']);

        $breakdowns = $this->report('from=2026-09-10&to=2026-09-10')->json('breakdowns');

        $this->assertSame(
            [['key' => '/teachers', 'pageviews' => 3, 'visitors' => 2], ['key' => '/', 'pageviews' => 1, 'visitors' => 1], ['key' => '/about', 'pageviews' => 1, 'visitors' => 1]],
            $breakdowns['pages'],
        );
        $this->assertSame(['/', '/about', '/teachers'], array_column($breakdowns['entry_pages'], 'key'));
        $this->assertSame([1, 1, 1], array_column($breakdowns['entry_pages'], 'pageviews'));
        $this->assertSame([['key' => 'desktop', 'pageviews' => 5, 'visitors' => 3]], $breakdowns['devices']);
        $this->assertSame([], $breakdowns['referrers']);
    }

    public function test_teachers_breakdown_names_profiles_and_counts_contact_reveals(): void
    {
        $aysel = $this->user(['name' => 'Aysel Məmmədova']);
        TeacherProfile::create(['user_id' => $aysel->id, 'slug' => 'aysel-m', 'headline' => 'Riyaziyyat', 'is_public' => true]);
        $rashid = $this->user(['name' => 'Rashid Aliyev']);
        TeacherProfile::create(['user_id' => $rashid->id, 'slug' => 'rashid-a', 'headline' => 'Fizika', 'is_public' => true]);

        $this->event('2026-09-10 10:00:00', ['path' => '/teacher/aysel-m']);
        $this->event('2026-09-10 10:01:00', ['path' => '/teacher/aysel-m', 'event' => 'contact_reveal', 'props' => ['slug' => 'aysel-m']]);
        $this->event('2026-09-10 10:05:00', ['path' => '/teacher/aysel-m', 'visitor_hash' => 'v2', 'session_id' => 's2']);
        $this->event('2026-09-10 10:06:00', ['path' => '/teacher/rashid-a']);
        $this->event('2026-09-10 10:07:00', ['path' => '/teacher/gone', 'visitor_hash' => 'v3', 'session_id' => 's3']);
        // Not a profile page.
        $this->event('2026-09-10 10:08:00', ['path' => '/teacher/aysel-m/certificates']);

        $response = $this->report('from=2026-09-10&to=2026-09-10');

        // Ties break on the path, so /teacher/gone sorts before /teacher/rashid-a.
        // A slug with no profile left keeps its views and reports a null name.
        $this->assertSame([
            ['key' => 'aysel-m', 'label' => 'Aysel Məmmədova', 'pageviews' => 2, 'visitors' => 2, 'contact_reveals' => 1],
            ['key' => 'gone', 'label' => null, 'pageviews' => 1, 'visitors' => 1, 'contact_reveals' => 0],
            ['key' => 'rashid-a', 'label' => 'Rashid Aliyev', 'pageviews' => 1, 'visitors' => 1, 'contact_reveals' => 0],
        ], $response->json('breakdowns.teachers'));
        $this->assertSame(1, $response->json('events.contact_reveal'));
        // The reveal is not a page view.
        $this->assertSame(5, $response->json('summary.pageviews'));
    }

    public function test_signups_are_bucketed_into_baku_days(): void
    {
        $this->user(['created_at' => '2026-09-05 10:00:00']);
        // 21:00 UTC is 01:00 the next day in Baku.
        $this->user(['created_at' => '2026-09-05 21:00:00']);
        $this->user(['created_at' => '2026-09-01 10:00:00']);

        $response = $this->report('from=2026-09-05&to=2026-09-06');

        $this->assertSame(2, $response->json('summary.signups'));
        $this->assertSame([1, 1], array_column($response->json('series'), 'signups'));
        $this->assertSame(1, $this->report('from=2026-09-05&to=2026-09-05')->json('summary.signups'));
        $this->assertSame(1, $this->report('from=2026-09-06&to=2026-09-06')->json('summary.signups'));
    }

    public function test_live_visitors_counts_the_last_five_minutes(): void
    {
        $this->event('2026-09-20 11:57:00');
        $this->event('2026-09-20 11:58:00');
        $this->event('2026-09-20 11:59:00', ['site' => 'app', 'visitor_hash' => 'v2', 'session_id' => 's2']);
        $this->event('2026-09-20 11:50:00', ['visitor_hash' => 'v3', 'session_id' => 's3']);

        $this->assertSame(2, $this->report()->json('summary.live_visitors'));
        $this->assertSame(1, $this->report('site=landing')->json('summary.live_visitors'));
    }

    public function test_breakdown_paginates_and_validates_the_dimension(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $n = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $this->event('2026-09-10 10:00:00', ['path' => "/p{$n}", 'visitor_hash' => "v{$n}", 'session_id' => "s{$n}"]);
        }
        $admin = $this->admin();

        $first = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/analytics/breakdown?dimension=pages&from=2026-09-10&to=2026-09-10')
            ->assertOk();
        $this->assertSame(30, $first->json('total'));
        $this->assertSame(2, $first->json('last_page'));
        $this->assertCount(25, $first->json('data'));
        $this->assertSame(['key' => '/p01', 'pageviews' => 1, 'visitors' => 1], $first->json('data.0'));

        $second = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/analytics/breakdown?dimension=pages&from=2026-09-10&to=2026-09-10&page=2')
            ->assertOk();
        $this->assertCount(5, $second->json('data'));
        $this->assertSame('/p26', $second->json('data.0.key'));

        $entries = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/analytics/breakdown?dimension=entry_pages&from=2026-09-10&to=2026-09-10')
            ->assertOk();
        $this->assertSame(30, $entries->json('total'));

        // Ten visible dimensions in the report, all reachable here too.
        $this->assertCount(12, $this->report('from=2026-09-10&to=2026-09-10')->json('breakdowns'));

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/analytics/breakdown?dimension=bogus')
            ->assertStatus(422);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/analytics/breakdown')
            ->assertStatus(422);
    }

    public function test_utm_visits_list_each_tagged_visit_with_when_and_how_far_it_went(): void
    {
        $member = $this->user();
        // An Instagram visit that read two pages and signed in.
        $this->event('2026-09-10 16:05:00', ['session_id' => 'ig1', 'path' => '/', 'utm_source' => 'ig', 'utm_medium' => 'social', 'city' => 'Baku', 'country' => 'AZ', 'device' => 'mobile']);
        $this->event('2026-09-10 16:06:00', ['session_id' => 'ig1', 'path' => '/qiymetler', 'user_id' => $member->id]);
        // A later ChatGPT visit, and an untagged one that isn't listed.
        $this->event('2026-09-11 08:00:00', ['session_id' => 'gpt', 'visitor_hash' => 'v2', 'path' => '/blog/x', 'utm_source' => 'chatgpt.com']);
        $this->event('2026-09-11 09:00:00', ['session_id' => 'plain', 'visitor_hash' => 'v3']);

        $visits = $this->report('from=2026-09-10&to=2026-09-11')->json('utm_visits');

        $this->assertCount(2, $visits);
        $this->assertSame('chatgpt.com', $visits[0]['source']);
        $this->assertSame([
            'at' => '2026-09-10T16:05:00+00:00',
            'source' => 'ig',
            'medium' => 'social',
            'campaign' => null,
            'site' => 'landing',
            'landing' => '/',
            'views' => 2,
            'signed_in' => true,
            'device' => 'mobile',
            'country' => 'AZ',
            'city' => 'Baku',
        ], $visits[1]);
        $this->assertFalse($visits[0]['signed_in']);

        for ($i = 1; $i <= 26; $i++) {
            $this->event('2026-09-12 10:00:00', ['session_id' => "t{$i}", 'visitor_hash' => "t{$i}", 'utm_source' => 'ig']);
        }
        $admin = $this->admin();
        $page = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/analytics/utm-visits?from=2026-09-10&to=2026-09-12')
            ->assertOk();
        $this->assertSame(28, $page->json('total'));
        $this->assertCount(25, $page->json('data'));
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/analytics/utm-visits?from=2026-09-10&to=2026-09-12&page=2')
            ->assertOk()
            ->assertJsonPath('data.2.source', 'ig')
            ->assertJsonPath('data.2.landing', '/');

        $this->actingAs($member, 'sanctum')->getJson('/api/admin/analytics/utm-visits')->assertForbidden();
    }

    public function test_a_single_day_is_charted_hour_by_hour_in_baku_time(): void
    {
        // 06:10 UTC is 10:10 in Baku; two views by one visitor, one by another.
        $this->event('2026-09-10 06:10:00');
        $this->event('2026-09-10 06:40:00');
        $this->event('2026-09-10 06:50:00', ['visitor_hash' => 'v2', 'session_id' => 's2']);
        $this->event('2026-09-10 19:30:00'); // 23:30 in Baku
        $this->user(['created_at' => '2026-09-10 06:15:00']);

        $report = $this->report('from=2026-09-10&to=2026-09-10');

        $this->assertSame('hour', $report->json('granularity'));
        $this->assertCount(24, $report->json('series'));
        $this->assertSame(
            ['day' => '2026-09-10', 'hour' => '10:00', 'pageviews' => 3, 'visits' => 2, 'visitors' => 2, 'users' => 0, 'signups' => 1],
            $report->json('series.10'),
        );
        $this->assertSame(1, $report->json('series.23.pageviews'));
        $this->assertSame(0, $report->json('series.11.pageviews'));

        $this->assertSame('day', $this->report('from=2026-09-09&to=2026-09-10')->json('granularity'));
    }

    public function test_report_says_from_when_the_numbers_are_exact(): void
    {
        $this->report()->assertOk()->assertJsonPath('accurate_since', null);

        config(['analytics.accurate_since' => '2026-10-05']);
        $this->report()->assertJsonPath('accurate_since', '2026-10-05');
    }

    public function test_range_defaults_and_validation(): void
    {
        // Today in Baku (16:00 there) and the 29 days before it.
        $range = $this->report()->json('range');
        $this->assertSame(['from' => '2026-08-22', 'to' => '2026-09-20', 'days' => 30], $range);

        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/analytics?from=2026-09-10&to=2026-09-01')->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/analytics?from=2025-01-01&to=2026-09-01')->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/analytics?from=yesterday')->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/analytics?site=blog')->assertStatus(422);
    }
}
