<?php

namespace App\Services\Analytics;

use App\Models\AnalyticsSalt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * The cookieless visitor identity: sha256(salt | site | ip | user agent).
 *
 * Nothing is stored in the browser and the raw IP never reaches the events
 * table. The salt is random per period and deleted once the period is over
 * (see analytics:prune), so a hash cannot be recomputed later even by
 * someone holding the inputs. Monthly rotation means one person is one
 * visitor for a whole month; daily is the stricter option.
 */
final class VisitorHasher
{
    public static function hash(string $site, string $ip, string $ua): string
    {
        return hash('sha256', self::salt().'|'.$site.'|'.$ip.'|'.$ua);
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
