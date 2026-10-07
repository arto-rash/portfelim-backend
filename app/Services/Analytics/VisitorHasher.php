<?php

namespace App\Services\Analytics;

use App\Models\AnalyticsSalt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * Who a visitor is, as a salted one-way hash.
 *
 * With consent, the browser carries a random ID in a cookie shared by
 * jabish.az and app.jabish.az (`jb_vid`), and the visitor is that ID: one
 * phone stays one visitor across both sites and across the IPv4/IPv6
 * address churn of mobile networks. Without it, the cookieless fallback is
 * the network and browser signature — the same device on both sites still
 * counts once, and an IPv6 address counts by its /64 network, since phones
 * rotate the rest of it.
 *
 * Neither the ID nor the raw IP reaches the events table. The salt is
 * random per period and deleted once the period is over (see
 * analytics:prune), so a hash cannot be recomputed later even by someone
 * holding the inputs. Monthly rotation means one person is one visitor for
 * a whole month; daily is the stricter option.
 */
final class VisitorHasher
{
    /** The cookieless fallback: network + browser signature. */
    public static function hash(string $ip, string $ua): string
    {
        return hash('sha256', self::salt().'|net|'.self::network($ip).'|'.$ua);
    }

    /** A consenting browser's random ID. */
    public static function hashId(string $visitorId): string
    {
        return hash('sha256', self::salt().'|vid|'.$visitorId);
    }

    /** IPv4 as is; IPv6 cut to its /64, the part a phone keeps. */
    private static function network(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $packed = inet_pton($ip);

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /** `2026-09` for monthly rotation, `2026-09-04` for daily — in the reporting zone. */
    public static function periodKey(): string
    {
        $format = config('analytics.salt_rotation') === 'daily' ? 'Y-m-d' : 'Y-m';

        return now()->copy()->setTimezone(config('analytics.timezone'))->format($format);
    }

    /**
     * The current period's salt, created on first use.
     *
     * Cached under the period key so a new period naturally misses the
     * cache and mints a new salt. Two workers can both find no row and both
     * try to insert; the loser hits the primary key and simply reads the
     * winner's salt.
     */
    public static function salt(): string
    {
        $key = self::periodKey();

        return Cache::remember("analytics:salt:{$key}", 3600, function () use ($key): string {
            try {
                return AnalyticsSalt::firstOrCreate(
                    ['period_key' => $key],
                    ['salt' => bin2hex(random_bytes(32)), 'created_at' => now()],
                )->salt;
            } catch (QueryException) {
                return AnalyticsSalt::findOrFail($key)->salt;
            }
        });
    }
}
