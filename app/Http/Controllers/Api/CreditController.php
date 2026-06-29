<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'credits' => $user->credits,
            'transactions' => $user->creditTransactions()->latest()->limit(50)->get(),
        ]);
    }

    /**
     * Self-service top-up. For now this simply grants the requested amount with
     * no payment step — swap in Stripe/Paddle here later (see User::grantCredits).
     */
    public function topup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);

        $user = $request->user();
        $user->grantCredits($data['amount'], 'Self-service top-up');

        return response()->json([
            'credits' => $user->credits,
        ]);
    }
}
