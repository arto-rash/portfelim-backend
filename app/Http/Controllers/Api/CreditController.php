<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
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

    /** The purchasable credit packs (with computed effective rate). */
    public function packs(): JsonResponse
    {
        return response()->json(['packs' => self::availablePacks()]);
    }

    /**
     * Buy a credit pack. Self-service for now (no payment step) — a real
     * provider later confirms payment before this grants; the AZN value is
     * recorded to `purchases` either way so revenue reporting works.
     */
    public function purchase(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pack' => ['required', 'string'],
        ]);

        $pack = collect(self::availablePacks())->firstWhere('id', $data['pack']);
        abort_if($pack === null, 422, 'Unknown pack.');

        $user = $request->user();
        $total = $pack['credits'] + $pack['bonus'];

        $user->grantCredits($total, "Purchased {$pack['id']} pack");

        Purchase::create([
            'user_id' => $user->id,
            'kind' => Purchase::KIND_CREDITS,
            'reference' => $pack['id'],
            'credits' => $total,
            'amount_azn' => $pack['price_azn'],
            'description' => "{$total} credits ({$pack['id']} pack)",
        ]);

        return response()->json(['credits' => $user->credits]);
    }

    /** Normalized pack list from config, with the effective per-credit rate. */
    public static function availablePacks(): array
    {
        return collect(config('credits.packs', []))
            ->map(fn (array $p) => [
                'id' => $p['id'],
                'credits' => $p['credits'],
                'bonus' => $p['bonus'] ?? 0,
                'total' => $p['credits'] + ($p['bonus'] ?? 0),
                'price_azn' => $p['price_azn'],
                'popular' => (bool) ($p['popular'] ?? false),
                'best_value' => (bool) ($p['best_value'] ?? false),
            ])
            ->values()
            ->all();
    }
}
