<?php

namespace App\Support;

use App\Models\User;

/**
 * What a generation costs, in one place.
 *
 * The platform is in a free-usage period: AI generation is unmetered while the
 * product finds its footing, and teachers are told so rather than left to
 * discover it. Rather than zeroing every price in the environment — which would
 * leave the reason scattered across five variables and impossible to read back —
 * a single flag decides, and every charge is routed through here.
 *
 * Balances, ledgers and the purchase flow are all left running underneath. When
 * the flag flips, billing resumes with its history intact; nothing has to be
 * rebuilt, and no teacher loses credits they were granted in the meantime.
 */
final class Credits
{
    /** Whether generation is currently unmetered. */
    public static function free(): bool
    {
        return (bool) config('credits.free', false);
    }

    /**
     * The price to charge $user for a generation whose list price is $base.
     *
     * Zero during the free period. Every caller already treats a zero cost as
     * "do not charge and do not gate" — a balance is never below zero, so the
     * affordability checks pass without needing to know about the flag.
     */
    public static function cost(int $base, ?User $user = null): int
    {
        // Founding teachers (Teachers' Day 2026) never pay for the AI tools.
        if ($user?->founding_member_no) {
            return 0;
        }

        return self::free() ? 0 : max(0, $base);
    }
}
