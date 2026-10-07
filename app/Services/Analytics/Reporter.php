<?php

namespace App\Services\Analytics;

use App\Models\AnalyticsEvent;
use App\Models\TeacherProfile;
use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Reads the events table into the shapes the admin console draws.
 *
 * Everything is aggregated on read from raw rows, and every query is plain
 * SQL-92 (count distinct, min/max, group by) so Postgres in production and
 * SQLite under test give the same answers. Session duration and bounce rate
 * are computed in PHP from one grouped query per window rather than with
 * dialect-specific date arithmetic — fine at this volume; driver-conditional
 * epoch math is the upgrade if it ever matters.
 */
final class Reporter
{
    public const DIMENSIONS = [
        'pages', 'entry_pages', 'referrers', 'utm_sources', 'utm_campaigns',
        'devices', 'browsers', 'os', 'countries', 'cities', 'languages', 'teachers',
    ];

    private const COLUMNS = [
        'pages' => 'path',
        'entry_pages' => 'path',
        'referrers' => 'referrer_host',
        'utm_sources' => 'utm_source',
        'utm_campaigns' => 'utm_campaign',
        'devices' => 'device',
        'browsers' => 'browser',
        'os' => 'os',
        'countries' => 'country',
        'cities' => 'city',
        'languages' => 'language',
        'teachers' => 'path',
    ];

    private const TEACHER_PREFIX = '/teacher/';

    /**
     * @return array<string, mixed>
     */
    public static function report(string $from, string $to, string $site): array
    {
        $days = (int) Carbon::parse($from)->startOfDay()->diffInDays(Carbon::parse($to)->startOfDay()) + 1;
        $previousTo = Carbon::parse($from)->subDay()->toDateString();
        $previousFrom = Carbon::parse($from)->subDays($days)->toDateString();

        $breakdowns = [];
        foreach (self::DIMENSIONS as $dimension) {
            $rows = self::rows($dimension, $from, $to, $site)->limit(10)->get();
            $breakdowns[$dimension] = self::decorate($dimension, $rows, $from, $to, $site)->all();
        }

        return [
            'range' => ['from' => $from, 'to' => $to, 'days' => $days],
            // Visitor identity and location are only exact from this day on.
            'accurate_since' => config('analytics.accurate_since') ?: null,
            'summary' => self::summary($from, $to, $site) + ['live_visitors' => self::liveVisitors($site)],
            'previous' => self::summary($previousFrom, $previousTo, $site),
            // One day is shown hour by hour; longer ranges day by day.
            'granularity' => $from === $to ? 'hour' : 'day',
            'series' => $from === $to ? self::hourlySeries($from, $site) : self::series($from, $to, $site),
            'breakdowns' => $breakdowns,
            'utm_visits' => self::utmVisitRows(self::utmVisitQuery($from, $to, $site)->limit(10)->get(), $from, $to, $site)->all(),
            'events' => [
                'contact_reveal' => self::base($from, $to, $site, 'contact_reveal')->count(),
            ],
        ];
    }

    /** One dimension, 25 rows a page, same row shape as the report's top ten. */
    public static function breakdown(string $dimension, string $from, string $to, string $site, int $page): LengthAwarePaginator
    {
        $paginator = self::rows($dimension, $from, $to, $site)->paginate(25, ['*'], 'page', $page);
        $paginator->setCollection(self::decorate($dimension, $paginator->getCollection(), $from, $to, $site));

        return $paginator;
    }

    /** Every visit that arrived with a UTM tag, 25 a page, newest first. */
    public static function utmVisits(string $from, string $to, string $site, int $page): LengthAwarePaginator
    {
        $paginator = self::utmVisitQuery($from, $to, $site)->paginate(25, ['*'], 'page', $page);
        $paginator->setCollection(self::utmVisitRows($paginator->getCollection(), $from, $to, $site));

        return $paginator;
    }

    /**
     * The first tagged view of each session — when the visit came in, from
     * which source and where it landed.
     */
    private static function utmVisitQuery(string $from, string $to, string $site): Builder
    {
        $firstTagged = self::base($from, $to, $site)
            ->whereNotNull('utm_source')
            ->selectRaw('min(id)')
            ->groupBy('session_id')
            ->toBase();

        return AnalyticsEvent::query()
            ->whereIn('id', $firstTagged)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');
    }

    /**
     * Tagged views → list rows, with how far each visit went: its page
     * views in the window and whether the visitor was signed in.
     *
     * @param  Collection<int, AnalyticsEvent>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private static function utmVisitRows(Collection $rows, string $from, string $to, string $site): Collection
    {
        $sessions = $rows->pluck('session_id')->all();
        $stats = $sessions === [] ? collect() : self::base($from, $to, $site)
            ->whereIn('session_id', $sessions)
            ->selectRaw('session_id, count(*) as views, max(user_id) as user_id')
            ->groupBy('session_id')
            ->get()
            ->keyBy('session_id');

        return $rows->map(fn (AnalyticsEvent $row) => [
            'at' => $row->occurred_at->toIso8601String(),
            'source' => $row->utm_source,
            'medium' => $row->utm_medium,
            'campaign' => $row->utm_campaign,
            'site' => $row->site,
            'landing' => $row->path,
            'views' => (int) ($stats[$row->session_id]->views ?? 1),
            'signed_in' => ($stats[$row->session_id]->user_id ?? null) !== null,
            'device' => $row->device,
            'country' => $row->country,
            'city' => $row->city,
        ])->values();
    }

    private static function base(string $from, string $to, string $site, string $event = 'pageview'): Builder
    {
        $query = AnalyticsEvent::query()
            ->where('event', $event)
            ->whereBetween('day', [$from, $to]);

        if ($site !== 'all') {
            $query->where('site', $site);
        }

        return $query;
    }

    /**
     * @return array<string, int|float>
     */
    private static function summary(string $from, string $to, string $site): array
    {
        $totals = self::base($from, $to, $site)
            ->selectRaw('count(*) as pageviews, count(distinct visitor_hash) as visitors, count(distinct session_id) as visits, count(distinct user_id) as users')
            ->first();

        $pageviews = (int) $totals->pageviews;
        $visits = (int) $totals->visits;

        // One row per session: how many views it had and when it started and
        // ended. SQLite hands min/max back as strings, hence the parse.
        $sessions = self::base($from, $to, $site)
            ->selectRaw('session_id, count(*) as views, min(occurred_at) as first_at, max(occurred_at) as last_at')
            ->groupBy('session_id')
            ->get();

        $bounces = 0;
        $seconds = 0;
        foreach ($sessions as $session) {
            if ((int) $session->views === 1) {
                $bounces++;
            }
            $seconds += (int) Carbon::parse($session->first_at)->diffInSeconds(Carbon::parse($session->last_at));
        }

        [$start, $end] = self::utcBounds($from, $to);

        return [
            'pageviews' => $pageviews,
            'visits' => $visits,
            'visitors' => (int) $totals->visitors,
            'users' => (int) $totals->users,
            // Accounts are created on the app only, so sign-ups ignore the
            // site filter: they are the outcome the landing exists to drive.
            'signups' => User::whereBetween('created_at', [$start, $end])->count(),
            'views_per_visit' => $visits > 0 ? round($pageviews / $visits, 2) : 0,
            'bounce_rate' => $visits > 0 ? round($bounces / $visits * 100, 1) : 0,
            'avg_visit_seconds' => $visits > 0 ? (int) round($seconds / $visits) : 0,
        ];
    }

    /**
     * Daily rows over the whole range, zero-filled so the chart never has to
     * guess where the gaps are.
     *
     * @return list<array<string, int|string>>
     */
    private static function series(string $from, string $to, string $site): array
    {
        $rows = self::base($from, $to, $site)
            ->selectRaw('day, count(*) as pageviews, count(distinct visitor_hash) as visitors, count(distinct session_id) as visits, count(distinct user_id) as users')
            ->groupBy('day')
            ->get()
            ->keyBy(fn (AnalyticsEvent $row) => $row->day->toDateString());

        // users.created_at is UTC; bucket each sign-up into its Baku day.
        $tz = config('analytics.timezone');
        [$start, $end] = self::utcBounds($from, $to);
        $signups = User::whereBetween('created_at', [$start, $end])
            ->pluck('created_at')
            ->countBy(fn (Carbon $at) => $at->copy()->setTimezone($tz)->toDateString());

        $series = [];
        foreach (CarbonPeriod::create($from, $to) as $date) {
            $day = $date->toDateString();
            $row = $rows->get($day);
            $series[] = [
                'day' => $day,
                'pageviews' => (int) ($row->pageviews ?? 0),
                'visits' => (int) ($row->visits ?? 0),
                'visitors' => (int) ($row->visitors ?? 0),
                'users' => (int) ($row->users ?? 0),
                'signups' => (int) ($signups[$day] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * One reporting-zone day in 24 hourly rows, zero-filled, each with the
     * day too so the chart reads them like daily rows. Bucketed in PHP — a
     * day's events are few, and it keeps the SQL portable.
     *
     * @return list<array<string, int|string>>
     */
    private static function hourlySeries(string $day, string $site): array
    {
        $tz = config('analytics.timezone');
        $hourOf = fn (Carbon $at) => (int) $at->copy()->setTimezone($tz)->format('G');

        $byHour = self::base($day, $day, $site)
            ->get(['occurred_at', 'visitor_hash', 'session_id', 'user_id'])
            ->groupBy(fn (AnalyticsEvent $e) => $hourOf($e->occurred_at));

        [$start, $end] = self::utcBounds($day, $day);
        $signups = User::whereBetween('created_at', [$start, $end])
            ->pluck('created_at')
            ->countBy(fn (Carbon $at) => $hourOf($at));

        $series = [];
        for ($h = 0; $h < 24; $h++) {
            $events = $byHour->get($h, collect());
            $series[] = [
                'day' => $day,
                'hour' => sprintf('%02d:00', $h),
                'pageviews' => $events->count(),
                'visits' => $events->pluck('session_id')->unique()->count(),
                'visitors' => $events->pluck('visitor_hash')->unique()->count(),
                'users' => $events->pluck('user_id')->filter()->unique()->count(),
                'signups' => (int) ($signups[$h] ?? 0),
            ];
        }

        return $series;
    }

    /** Distinct visitors with any event in the last five minutes. */
    private static function liveVisitors(string $site): int
    {
        $query = AnalyticsEvent::query()->where('occurred_at', '>=', now()->subMinutes(5));

        if ($site !== 'all') {
            $query->where('site', $site);
        }

        return $query->distinct()->count('visitor_hash');
    }

    /**
     * The grouped query behind one dimension. Ordered by views then key so
     * pagination is stable when counts tie.
     */
    private static function rows(string $dimension, string $from, string $to, string $site): Builder
    {
        $column = self::COLUMNS[$dimension];

        $query = self::base($from, $to, $site)
            ->selectRaw("{$column} as dim, count(*) as pageviews, count(distinct visitor_hash) as visitors")
            ->whereNotNull($column)
            ->groupBy($column)
            ->orderByDesc('pageviews')
            ->orderBy($column);

        if ($dimension === 'entry_pages') {
            // The first view of each session in the window.
            $query->whereIn('id', function ($sub) use ($from, $to, $site) {
                $sub->selectRaw('min(id)')
                    ->from('analytics_events')
                    ->where('event', 'pageview')
                    ->whereBetween('day', [$from, $to]);
                if ($site !== 'all') {
                    $sub->where('site', $site);
                }
                $sub->groupBy('session_id');
            });
        }

        if ($dimension === 'teachers') {
            // Exactly /teacher/{slug} — deeper paths would map two keys to
            // one slug.
            $query->where('path', 'like', self::TEACHER_PREFIX.'_%')
                ->where('path', 'not like', self::TEACHER_PREFIX.'%/%');
        }

        return $query;
    }

    /**
     * Grouped rows → the uniform `{key, pageviews, visitors}` shape; teacher
     * rows also carry the name and how often the contact was revealed.
     *
     * @param  Collection<int, AnalyticsEvent>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private static function decorate(string $dimension, Collection $rows, string $from, string $to, string $site): Collection
    {
        if ($dimension !== 'teachers') {
            return $rows->map(fn (AnalyticsEvent $row) => [
                'key' => (string) $row->dim,
                'pageviews' => (int) $row->pageviews,
                'visitors' => (int) $row->visitors,
            ])->values();
        }

        $paths = $rows->pluck('dim')->map(fn ($p) => (string) $p)->all();
        $slugs = array_map(fn (string $path) => substr($path, strlen(self::TEACHER_PREFIX)), $paths);

        $names = TeacherProfile::query()
            ->whereIn('slug', $slugs)
            ->with('user:id,name')
            ->get()
            ->mapWithKeys(fn (TeacherProfile $profile) => [$profile->slug => $profile->user?->name]);

        $reveals = $paths === [] ? collect() : self::base($from, $to, $site, 'contact_reveal')
            ->whereIn('path', $paths)
            ->selectRaw('path, count(*) as n')
            ->groupBy('path')
            ->pluck('n', 'path');

        return $rows->map(function (AnalyticsEvent $row) use ($names, $reveals) {
            $path = (string) $row->dim;
            $slug = substr($path, strlen(self::TEACHER_PREFIX));

            return [
                'key' => $slug,
                'label' => $names[$slug] ?? null,
                'pageviews' => (int) $row->pageviews,
                'visitors' => (int) $row->visitors,
                'contact_reveals' => (int) ($reveals[$path] ?? 0),
            ];
        })->values();
    }

    /**
     * The UTC instants that bound a range of reporting-zone days, for the
     * tables (users) that were not stamped with a `day`.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private static function utcBounds(string $from, string $to): array
    {
        $tz = config('analytics.timezone');

        return [
            Carbon::parse($from, $tz)->startOfDay()->utc(),
            Carbon::parse($to, $tz)->endOfDay()->utc(),
        ];
    }
}
