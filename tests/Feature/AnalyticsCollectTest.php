<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The beacon: what gets written, what gets dropped, and who a visitor is.
 */
class AnalyticsCollectTest extends TestCase
{
    use RefreshDatabase;

    private const DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

    private const ANDROID = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36';

    /** One hit with a real browser's user agent unless a header says otherwise. */
    private function hit(array $payload = [], array $headers = []): TestResponse
    {
        return $this->postJson(
            '/api/analytics/collect',
            array_merge(['site' => 'landing', 'path' => '/'], $payload),
            array_merge(['User-Agent' => self::DESKTOP], $headers),
        );
    }

    private function lastHash(): string
    {
        return AnalyticsEvent::orderByDesc('id')->value('visitor_hash');
    }

    public function test_invalid_payloads_are_rejected(): void
    {
        $this->postJson('/api/analytics/collect', [])->assertStatus(422);
        $this->hit(['site' => 'other'])->assertStatus(422);
        $this->hit(['path' => 'no-leading-slash'])->assertStatus(422);
        $this->hit(['event' => 'Bad-Name'])->assertStatus(422);
        $this->hit(['event' => 'contact_reveal', 'props' => ['nested' => ['not' => 'scalar']]])->assertStatus(422);

        $this->assertSame(0, AnalyticsEvent::count());
    }

    public function test_stores_a_pageview_with_parsed_agent_baku_day_and_normalised_path(): void
    {
        // 21:30 UTC is already the next day in Baku (UTC+4).
        Carbon::setTestNow('2026-09-04 21:30:00');

        $this->hit([
            'site' => 'app',
            'path' => '/teachers/?subject=riyaziyyat#top',
            'sw' => 412,
            'lang' => 'az-AZ',
        ], ['User-Agent' => self::ANDROID])->assertNoContent();

        $row = AnalyticsEvent::sole();
        $this->assertSame('app', $row->site);
        $this->assertSame('pageview', $row->event);
        $this->assertSame('/teachers', $row->path);
        $this->assertSame('mobile', $row->device);
        $this->assertSame('Chrome', $row->browser);
        $this->assertSame('Android', $row->os);
        $this->assertSame('2026-09-05', $row->day->toDateString());
        $this->assertSame('2026-09-04 21:30:00', $row->occurred_at->toDateTimeString());
        $this->assertSame(412, $row->screen_width);
        $this->assertSame('az-AZ', $row->language);
        $this->assertNull($row->props);
        $this->assertNull($row->user_id);
        $this->assertNull($row->country);
        $this->assertSame(64, strlen($row->visitor_hash));
        $this->assertSame(26, strlen($row->session_id));
    }

    public function test_bots_and_empty_agents_are_dropped_silently(): void
    {
        $this->hit([], ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])->assertNoContent();
        $this->hit([], ['User-Agent' => 'curl/8.4.0'])->assertNoContent();
        $this->hit([], ['User-Agent' => ''])->assertNoContent();

        $this->assertSame(0, AnalyticsEvent::count());

        // The Cubot phone brand is not a bot.
        $this->hit([], ['User-Agent' => 'Mozilla/5.0 (Linux; Android 10; CUBOT NOTE 7) AppleWebKit/537.36 Chrome/90.0 Mobile Safari/537.36'])->assertNoContent();
        $this->assertSame(1, AnalyticsEvent::count());
    }

    public function test_visitor_hash_is_stable_within_a_period_and_rotates_with_it(): void
    {
        Carbon::setTestNow('2026-09-10 10:00:00');
        $this->hit();
        $first = $this->lastHash();

        $this->hit();
        $this->assertSame($first, $this->lastHash());

        // Same device on the other site is the same visitor.
        $this->hit(['site' => 'app']);
        $this->assertSame($first, $this->lastHash());

        // Later in the same month: same salt.
        Carbon::setTestNow('2026-09-25 10:00:00');
        $this->hit();
        $this->assertSame($first, $this->lastHash());

        // 21:00 UTC on the 30th is already October in Baku: new salt.
        Carbon::setTestNow('2026-09-30 21:00:00');
        $this->hit();
        $october = $this->lastHash();
        $this->assertNotSame($first, $october);
    }

    public function test_a_consenting_browser_is_one_visitor_across_addresses_and_sites(): void
    {
        config(['analytics.secret' => 'shared']);
        $from = fn (string $ip) => ['X-Analytics-Secret' => 'shared', 'X-Analytics-Ip' => $ip];
        $vid = ['vid' => 'k3J9xQ2mT7vB1nZ8wR4p'];

        // A phone flipping between IPv4 and IPv6, on the site and then the app.
        $this->hit($vid, $from('5.191.20.11'))->assertNoContent();
        $this->hit($vid + ['site' => 'app'], $from('2a02:2788:1000:ab::1'))->assertNoContent();
        $this->assertSame(1, AnalyticsEvent::distinct()->count('visitor_hash'));

        // Without consent, IPv6 counts by its /64: a rotated suffix is the same visitor.
        $this->hit([], $from('2a02:2788:1000:ab::1'));
        $sixA = $this->lastHash();
        $this->hit([], $from('2a02:2788:1000:ab:dead:beef:1:2'));
        $this->assertSame($sixA, $this->lastHash());
        $this->hit([], $from('2a02:2788:1000:ac::1'));
        $this->assertNotSame($sixA, $this->lastHash());

        // Views from before the banner was accepted join the ID's visit.
        $this->hit([], $from('5.191.20.99'));
        $this->hit(['path' => '/qiymetler', 'vid' => 'Zz9xQ2mT7vB1nZ8wR4pq'], $from('5.191.20.99'));
        $before = AnalyticsEvent::orderBy('id')->get()->slice(-2)->values();
        $this->assertSame($before[0]->visitor_hash, $before[1]->visitor_hash);
        $this->assertSame($before[0]->session_id, $before[1]->session_id);

        // The ID is never stored, and a malformed one is refused.
        $this->assertDatabaseMissing('analytics_events', ['visitor_hash' => $vid['vid']]);
        $this->hit(['vid' => 'short'])->assertStatus(422);
        $this->hit(['vid' => str_repeat('a', 20).'<script>'])->assertStatus(422);
    }

    public function test_daily_rotation_changes_the_hash_every_day(): void
    {
        config(['analytics.salt_rotation' => 'daily']);

        Carbon::setTestNow('2026-09-10 10:00:00');
        $this->hit();
        $monday = $this->lastHash();

        Carbon::setTestNow('2026-09-10 18:00:00');
        $this->hit();
        $this->assertSame($monday, $this->lastHash());

        Carbon::setTestNow('2026-09-11 10:00:00');
        $this->hit();
        $this->assertNotSame($monday, $this->lastHash());
    }

    public function test_sessions_continue_within_the_window_and_restart_after_it(): void
    {
        Carbon::setTestNow('2026-09-10 10:00:00');
        $this->hit(['path' => '/']);

        Carbon::setTestNow('2026-09-10 10:10:00');
        $this->hit(['path' => '/teachers']);

        // 31 minutes after the last event, not the first.
        Carbon::setTestNow('2026-09-10 10:41:00');
        $this->hit(['path' => '/about']);

        $sessions = AnalyticsEvent::orderBy('id')->pluck('session_id');
        $this->assertCount(3, $sessions);
        $this->assertSame($sessions[0], $sessions[1]);
        $this->assertNotSame($sessions[0], $sessions[2]);
    }

    public function test_forwarded_client_is_believed_only_with_the_secret(): void
    {
        config(['analytics.secret' => 's3']);

        $forwarded = [
            'X-Analytics-Ip' => '5.6.7.8',
            'X-Analytics-Country' => 'az',
            'X-Analytics-Region' => 'Baku City',
            'X-Analytics-City' => 'Baku',
        ];

        $this->hit([], $forwarded + ['X-Analytics-Secret' => 's3'])->assertNoContent();
        $trusted = AnalyticsEvent::sole();
        $this->assertSame('AZ', $trusted->country);
        $this->assertSame('Baku City', $trusted->region);
        $this->assertSame('Baku', $trusted->city);

        // Wrong secret: the headers are ignored, so the visitor is the
        // connection's own address — a different hash, no geo.
        $this->hit([], $forwarded + ['X-Analytics-Secret' => 'nope'])->assertNoContent();
        $wrong = AnalyticsEvent::orderByDesc('id')->first();
        $this->assertNull($wrong->country);
        $this->assertNull($wrong->city);
        $this->assertNotSame($trusted->visitor_hash, $wrong->visitor_hash);

        // No secret at all behaves the same as a wrong one.
        $this->hit([], $forwarded)->assertNoContent();
        $none = AnalyticsEvent::orderByDesc('id')->first();
        $this->assertNull($none->country);
        $this->assertSame($wrong->visitor_hash, $none->visitor_hash);

        // An unconfigured secret trusts nobody, even a matching header.
        config(['analytics.secret' => '']);
        $this->hit([], $forwarded + ['X-Analytics-Secret' => ''])->assertNoContent();
        $this->assertNull(AnalyticsEvent::orderByDesc('id')->value('country'));
    }

    public function test_admin_traffic_is_dropped_and_members_are_attributed(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'sanctum')->hit(['site' => 'app'])->assertNoContent();
        $this->assertSame(0, AnalyticsEvent::count());

        $this->app['auth']->forgetGuards();
        $teacher = User::factory()->create();
        $this->actingAs($teacher, 'sanctum')->hit(['site' => 'app'])->assertNoContent();
        $this->assertSame($teacher->id, AnalyticsEvent::sole()->user_id);

        // The exclusion is a switch, not a rule.
        $this->app['auth']->forgetGuards();
        config(['analytics.exclude_admins' => false]);
        $this->actingAs($admin, 'sanctum')->hit(['site' => 'app'])->assertNoContent();
        $this->assertSame($admin->id, AnalyticsEvent::orderByDesc('id')->value('user_id'));
    }

    public function test_listed_team_accounts_are_dropped_like_admins(): void
    {
        $team = User::factory()->create();
        config(['analytics.team_user_ids' => [$team->id]]);

        $this->actingAs($team, 'sanctum')->hit(['site' => 'app'])->assertNoContent();
        $this->assertSame(0, AnalyticsEvent::count());

        // /me tells the app to mark the browser, so the landing skips it too.
        $this->actingAs($team, 'sanctum')->getJson('/api/me')->assertJsonPath('analytics_ignore', true);

        $this->app['auth']->forgetGuards();
        $teacher = User::factory()->create();
        $this->actingAs($teacher, 'sanctum')->getJson('/api/me')->assertJsonPath('analytics_ignore', false);
    }

    public function test_server_locales_and_audit_tools_are_dropped(): void
    {
        $this->hit(['lang' => 'en-US@posix'])->assertNoContent();
        $this->hit([], ['User-Agent' => self::DESKTOP.' Chrome-Lighthouse'])->assertNoContent();
        $this->assertSame(0, AnalyticsEvent::count());

        $this->hit(['lang' => 'az-AZ'])->assertNoContent();
        $this->assertSame(1, AnalyticsEvent::count());
    }

    public function test_meta_ad_crawlers_are_dropped_by_their_network(): void
    {
        config(['analytics.secret' => 'shared']);
        $from = fn (string $ip) => ['X-Analytics-Secret' => 'shared', 'X-Analytics-Ip' => $ip];

        // Meta checking an ad's link, dressed as an Android phone, over v4 and v6.
        $this->hit(['utm_medium' => 'paid'], $from('173.252.107.4') + ['User-Agent' => self::ANDROID])->assertNoContent();
        $this->hit(['utm_medium' => 'paid'], $from('2a03:2880:20ff:1::face:b00c'))->assertNoContent();
        $this->assertSame(0, AnalyticsEvent::count());

        // A person who tapped the ad, on their own connection.
        $this->hit(['utm_medium' => 'paid'], $from('5.191.20.11') + ['User-Agent' => self::ANDROID])->assertNoContent();
        $this->assertSame(1, AnalyticsEvent::count());
    }

    public function test_referrer_host_is_normalised_and_own_hosts_are_dropped(): void
    {
        // Landing → app is the one internal referral worth keeping.
        $this->hit(['site' => 'app', 'ref' => 'https://www.jabish.az/teachers?x=1']);
        $this->hit(['site' => 'app', 'ref' => 'https://app.jabish.az/dashboard']);
        $this->hit(['site' => 'landing', 'ref' => 'https://www.jabish.az/']);
        $this->hit(['site' => 'landing', 'ref' => 'https://WWW.Google.com/search?q=repetitor']);
        $this->hit(['site' => 'landing', 'ref' => 'not a url']);
        $this->hit(['site' => 'landing']);

        $this->assertSame(
            ['jabish.az', null, null, 'google.com', null, null],
            AnalyticsEvent::orderBy('id')->pluck('referrer_host')->all(),
        );
    }

    public function test_utm_parameters_are_stored(): void
    {
        $this->hit([
            'utm_source' => 'instagram',
            'utm_medium' => 'social',
            'utm_campaign' => 'sentyabr',
        ])->assertNoContent();

        $row = AnalyticsEvent::sole();
        $this->assertSame('instagram', $row->utm_source);
        $this->assertSame('social', $row->utm_medium);
        $this->assertSame('sentyabr', $row->utm_campaign);
    }

    public function test_custom_events_keep_their_props_but_pageviews_do_not(): void
    {
        $this->hit([
            'event' => 'contact_reveal',
            'path' => '/teacher/rashid-aliyev',
            'props' => ['slug' => 'rashid-aliyev', 'n' => 2],
        ])->assertNoContent();
        $this->hit(['props' => ['ignored' => 'yes']])->assertNoContent();

        [$reveal, $view] = AnalyticsEvent::orderBy('id')->get();
        $this->assertSame('contact_reveal', $reveal->event);
        $this->assertSame('/teacher/rashid-aliyev', $reveal->path);
        $this->assertSame(['slug' => 'rashid-aliyev', 'n' => 2], $reveal->props);
        $this->assertSame('pageview', $view->event);
        $this->assertNull($view->props);
    }

    public function test_beacon_is_rate_limited_per_client(): void
    {
        config(['analytics.rate_per_minute' => 5]);

        for ($i = 0; $i < 5; $i++) {
            $this->hit(['path' => "/p{$i}"])->assertNoContent();
        }

        $this->hit(['path' => '/one-too-many'])->assertStatus(429);
        $this->assertSame(5, AnalyticsEvent::count());
    }

    public function test_percent_encoded_city_is_decoded(): void
    {
        // Header values are bytes, so the relay percent-encodes anything that
        // is not ASCII. "Bakı" is the everyday case for this audience.
        config(['analytics.secret' => 'shared']);

        $this->hit([], [
            'X-Analytics-Secret' => 'shared',
            'X-Analytics-Ip' => '203.0.113.7',
            'X-Analytics-Country' => 'az',
            'X-Analytics-City' => 'Bak%C4%B1',
            'X-Analytics-Region' => 'BA',
        ])->assertNoContent();

        $event = AnalyticsEvent::sole();
        $this->assertSame('Bakı', $event->city);
        $this->assertSame('AZ', $event->country);
        $this->assertSame('BA', $event->region);
    }
}
