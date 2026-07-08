<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReferralController extends Controller
{
    /** The signed-in teacher's referral status: code, invitees, and credits earned. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $code = $user->ensureReferralCode();

        $referrals = $user->referrals()
            ->latest()
            ->get(['id', 'name', 'created_at']);

        $invited = $referrals->count();
        $awarded = min($invited, User::REFERRAL_MAX_INVITES);

        return response()->json([
            'code' => $code,
            'invited' => $invited,
            'max' => User::REFERRAL_MAX_INVITES,
            'credits_per_referral' => User::REFERRAL_CREDITS,
            'credits_earned' => $awarded * User::REFERRAL_CREDITS,
            'referrals' => $referrals->map(fn (User $r) => [
                'name' => $r->name,
                'joined_at' => $r->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }
}
