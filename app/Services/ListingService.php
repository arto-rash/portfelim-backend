<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\TeacherProfile;

/**
 * A teacher's directory listing window.
 *
 * This is the payment seam for paid posting. Today `services.listing.price_azn`
 * is 0, so activation is genuinely free and the UI says so — nobody is shown a
 * price they aren't charged. When a provider is wired in, the charge goes where
 * the TODO is and the price config moves off zero; nothing else changes, because
 * the window (`listing_until`), the publish gate and the revenue row already
 * exist.
 *
 * Modelled on PremiumService, which does the same thing for placement.
 */
class ListingService
{
    /** Extends an open window, otherwise starts one from now. */
    public static function activate(TeacherProfile $profile, ?int $months = null): TeacherProfile
    {
        // While listing is free it never runs out: no end date to show or reach.
        if (self::isFree()) {
            return $profile;
        }

        $months = max(1, $months ?? (int) config('services.listing.months', 1));
        $price = (float) config('services.listing.price_azn', 0);

        // TODO: when a payment provider exists, confirm payment before this
        // point (webhook -> activate). Until then the grant is unconditional
        // and free, which is why price_azn defaults to 0.

        $base = $profile->isListed() ? $profile->listing_until : now();
        $profile->listing_until = $base->copy()->addMonthsNoOverflow($months);
        $profile->save();

        // Only log revenue when there is revenue. A stream of 0 AZN rows would
        // pollute the admin report with purchases that never happened.
        if ($price > 0) {
            Purchase::create([
                'user_id' => $profile->user_id,
                'kind' => Purchase::KIND_LISTING,
                'reference' => "listing-{$months}mo",
                'credits' => null,
                'amount_azn' => $price * $months,
                'description' => "Directory listing ({$months} month)",
            ]);
        }

        return $profile;
    }

    /** Whether listing currently costs anything. Drives the copy the teacher sees. */
    public static function isFree(): bool
    {
        return (float) config('services.listing.price_azn', 0) <= 0;
    }
}
