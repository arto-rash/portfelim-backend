<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Calendar days and wall-clock input in the local (Baku) zone.
 *
 * The app runs and stores in UTC, but a "day" means a Baku day: a payment at
 * 01:30 Baku on the 12th is 21:30 UTC on the 11th and must count on the 12th.
 * Every helper returns UTC instants (for queries and storage) or Y-m-d
 * strings (for grouping and display).
 */
final class LocalTime
{
    public static function zone(): string
    {
        return (string) config('app.local_timezone', 'Asia/Baku');
    }

    /** Today's date (Y-m-d) in the local zone. */
    public static function today(): string
    {
        return now(self::zone())->toDateString();
    }

    /** The local calendar day (Y-m-d) an instant falls on. */
    public static function day(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(self::zone())->toDateString();
    }

    /** First instant (UTC) of a local day, given as Y-m-d (or anything parseable). */
    public static function startOfDay(string $day): Carbon
    {
        return Carbon::parse($day, self::zone())->startOfDay()->utc();
    }

    /** Last instant (UTC) of a local day. */
    public static function endOfDay(string $day): Carbon
    {
        return Carbon::parse($day, self::zone())->endOfDay()->utc();
    }

    /** First instant (UTC) of the current local month. */
    public static function startOfMonth(): Carbon
    {
        return now(self::zone())->startOfMonth()->utc();
    }

    /**
     * A date/time from a request as a UTC instant. An explicit offset ("Z",
     * "+04:00") is honoured; a bare wall-clock value ("2026-10-12 10:00",
     * "2026-10-12T10:00") means that time in the local zone.
     *
     * Always hand Eloquent the UTC instant: given a Carbon in another zone
     * it would store that zone's wall time as if it were UTC.
     */
    public static function parse(?string $value): ?Carbon
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return Carbon::parse($value, self::zone())->utc();
    }

    /**
     * An "until" date from a form: a bare Y-m-d means through the end of that
     * local day; anything with a time is parsed like parse().
     */
    public static function until(?string $value): ?Carbon
    {
        if ($value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value))) {
            return self::endOfDay(trim($value));
        }

        return self::parse($value);
    }
}
