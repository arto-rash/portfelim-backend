<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\Purchase;

/**
 * Qurum plan activation. Same payment seam as PremiumService: today the admin
 * activates manually (no charge collected in-app); a real provider later
 * confirms payment before calling activate(). The AZN value is recorded to
 * `purchases` for revenue reporting.
 */
class OrgPlanService
{
    public static function activate(Organization $organization, int $months = 1): Organization
    {
        // Extend from the current expiry when still active, else from now.
        $base = $organization->isPlanActive() ? $organization->plan_until : now();

        $organization->update([
            'plan' => Organization::PLAN_ACTIVE,
            'plan_until' => $base->copy()->addMonthsNoOverflow($months),
        ]);

        $price = (int) config('services.org_plan.price_azn', 50);
        Purchase::create([
            'user_id' => $organization->owner_id,
            'kind' => Purchase::KIND_ORG_PLAN,
            'reference' => "org-{$organization->id}-{$months}mo",
            'credits' => null,
            'amount_azn' => $price * $months,
            'description' => "Qurum plan — {$organization->name} ({$months} month)",
        ]);

        return $organization;
    }
}
