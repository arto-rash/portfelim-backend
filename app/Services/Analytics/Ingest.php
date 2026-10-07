<?php

namespace App\Services\Analytics;

use App\Models\AnalyticsEvent;
use App\Support\BotDetector;
use App\Support\UserAgentParser;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Turns one validated hit into an events row — or nothing.
 *
 * Drops bots (by agent, and Meta's ad crawlers by network) and the team's
 * own signed-in traffic, resolves the visitor
 * hash, attaches the hit to the visitor's open session or starts a new one,
 * and normalises everything the browser sent so that the same page is one
 * key in the reports no matter how it was reached.
 */
final class Ingest
{
    /**
     * @param  array<string, mixed>  $data  the validated request payload
     */
    public static function record(Request $request, array $data): ?AnalyticsEvent
    {
        $ua = (string) $request->userAgent();
        if (BotDetector::isBot($ua)) {
            return null;
        }

        // A POSIX locale ("en-US@posix") comes from a server environment —
        // headless browsers on Linux boxes — never from a person's browser.
        if (str_contains((string) ($data['lang'] ?? ''), '@posix')) {
            return null;
        }

        // Ad platforms' link checkers pass for phones; their address doesn't.
        $client = ClientResolver::resolve($request);
        if (CrawlerNetworks::isCrawler($client['ip'])) {
            return null;
        }

        // The collect route is public; the bearer token, when present, is
        // still resolved so logged-in traffic is counted as such.
        $user = $request->user('sanctum');
        if ($user?->isAnalyticsTeam() || $user?->impersonatorId() !== null) {
            return null;
        }

        $site = (string) $data['site'];
        $event = (string) ($data['event'] ?? 'pageview');
        $vid = $data['vid'] ?? null;
        $fallback = VisitorHasher::hash($client['ip'], $ua);
        $hash = $fallback;
        if (is_string($vid) && $vid !== '') {
            $hash = VisitorHasher::hashId($vid);
            // The page views before the cookie banner was accepted went in
            // under the cookieless identity: hand them to the ID, so the
            // visitor (and their open visit) is counted once.
            AnalyticsEvent::query()
                ->where('visitor_hash', $fallback)
                ->where('occurred_at', '>=', now()->subMinutes((int) config('analytics.session_minutes')))
                ->update(['visitor_hash' => $hash]);
        }
        $now = now();
        $agent = UserAgentParser::parse($ua);

        return AnalyticsEvent::create([
            'site' => $site,
            'event' => $event,
            'path' => self::path((string) $data['path']),
            'referrer_host' => self::referrerHost($data['ref'] ?? null, $site),
            'utm_source' => self::text($data['utm_source'] ?? null, 100),
            'utm_medium' => self::text($data['utm_medium'] ?? null, 100),
            'utm_campaign' => self::text($data['utm_campaign'] ?? null, 100),
            'visitor_hash' => $hash,
            'session_id' => self::sessionId($site, $hash, $now),
            'user_id' => $user?->id,
            'device' => $agent['device'],
            'browser' => $agent['browser'],
            'os' => $agent['os'],
            'country' => $client['country'],
            'region' => $client['region'],
            'city' => $client['city'],
            'language' => self::text($data['lang'] ?? null, 16),
            'screen_width' => isset($data['sw']) ? min(32767, max(0, (int) $data['sw'])) : null,
            'props' => $event === 'pageview' ? null : self::props($data['props'] ?? null),
            'day' => $now->copy()->setTimezone(config('analytics.timezone'))->toDateString(),
            'occurred_at' => $now,
        ]);
    }

    /**
     * The visitor's open session, or a fresh id when their last event is
     * older than the inactivity window.
     */
    private static function sessionId(string $site, string $hash, \DateTimeInterface $now): string
    {
        $last = AnalyticsEvent::query()
            ->where('site', $site)
            ->where('visitor_hash', $hash)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first(['session_id', 'occurred_at']);

        $window = now()->copy()->subMinutes((int) config('analytics.session_minutes'));

        if ($last && $last->occurred_at->gte($window)) {
            return $last->session_id;
        }

        return (string) Str::ulid();
    }

    /** Query and fragment gone, no trailing slash, always rooted, bounded. */
    private static function path(string $path): string
    {
        $path = (string) preg_replace('/[?#].*$/s', '', $path);
        $path = '/'.ltrim($path, '/');
        $path = rtrim($path, '/') ?: '/';

        return mb_substr($path, 0, 512);
    }

    /**
     * The referring host, lowercased and without `www.`; null for internal
     * navigation on the site's own hosts. Landing → app keeps `jabish.az`.
     */
    private static function referrerHost(?string $ref, string $site): ?string
    {
        if (! is_string($ref) || trim($ref) === '') {
            return null;
        }

        $host = parse_url(trim($ref), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = self::bareHost($host);
        $own = array_map(self::bareHost(...), config("analytics.sites.{$site}.hosts", []));

        return in_array($host, $own, true) ? null : mb_substr($host, 0, 255);
    }

    private static function bareHost(string $host): string
    {
        return (string) preg_replace('/^www\./', '', strtolower($host));
    }

    /**
     * At most ten scalar values, strings bounded — enough for `{slug}` and
     * the like without letting a client stash a document in the column.
     *
     * @return array<string, scalar|null>|null
     */
    private static function props(mixed $props): ?array
    {
        if (! is_array($props)) {
            return null;
        }

        $out = [];
        foreach (array_slice($props, 0, 10, true) as $key => $value) {
            if ($value !== null && ! is_scalar($value)) {
                continue;
            }
            $out[mb_substr((string) $key, 0, 64)] = is_string($value) ? mb_substr($value, 0, 200) : $value;
        }

        return $out === [] ? null : $out;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
