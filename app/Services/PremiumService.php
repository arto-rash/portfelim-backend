<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\TeacherProfile;
use App\Models\User;

/**
 * Premium placement activation. Like credit purchases, this is the payment
 * seam: today it activates instantly with no charge; a real provider later
 * confirms payment (webhook) before calling activate(). The AZN value is
 * recorded to `purchases` for revenue reporting.
 */
class PremiumService
{
    public static function activate(User $user, int $months = 1): TeacherProfile
    {
        $profile = TeacherProfile::firstOrCreate(
            ['user_id' => $user->id],
            ['slug' => TeacherProfile::generateSlug($user)],
        );

        // Extend from the current expiry when still active, else from now.
        // Calendar month(s): same day next month, clamped to month-end when
        // that day doesn't exist (Jan 30 -> Feb 28/29, Aug 31 -> Sep 30).
        $base = $profile->isPremium() ? $profile->premium_until : now();
        $profile->premium_until = $base->copy()->addMonthsNoOverflow($months);
        $profile->save();

        $price = (int) config('services.premium.price_azn', 5);
        Purchase::create([
            'user_id' => $user->id,
            'kind' => Purchase::KIND_PREMIUM,
            'reference' => "premium-{$months}mo",
            'credits' => null,
            'amount_azn' => $price * $months,
            'description' => "Premium ({$months} month)",
        ]);

        return $profile;
    }
}
