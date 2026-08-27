<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PremiumService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Teacher premium placement (routes under role:teacher).
 */
class PremiumController extends Controller
{
    public function activate(Request $request): JsonResponse
    {
        // See config/features.php: with the storefront hidden, this endpoint
        // granting premium for free must be closed too.
        abort_unless((bool) config('features.premium', false), 403, 'Premium is not available right now.');

        $profile = PremiumService::activate($request->user());

        return response()->json([
            'premium' => [
                'active' => true,
                'until' => $profile->premium_until->toIso8601String(),
                'price_azn' => (int) config('services.premium.price_azn', 5),
            ],
        ]);
    }
}
