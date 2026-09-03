<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Email confirmation for password sign-ups. Deliberately non-blocking: an
 * unverified account can use everything — the app shows a banner until the
 * link is clicked, and that is the whole enforcement. Google accounts never
 * come through here; they arrive verified (GoogleIdToken requires it).
 */
class EmailVerificationController extends Controller
{
    /**
     * The link from the mail. Browser navigation, not an API call, so both
     * outcomes end as redirects into the app — JSON here would strand the
     * user on a wall of text.
     */
    public function verify(Request $request, int $id, string $hash): RedirectResponse
    {
        $user = User::findOrFail($id);

        // The hash pins the link to the address it was sent to: change the
        // account email and old links die with it. The signature middleware
        // has already vouched for the URL as a whole. A mismatch is a person
        // clicking a dead link, so they get the same landing as an expired
        // one — never a JSON wall.
        if (! hash_equals(sha1($user->email), $hash)) {
            return redirect()->to(self::appUrl().'/login?verify=invalid');
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect()->to(self::appUrl().'/dashboard?verified=1');
    }

    public function resend(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Already verified.']);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => 'Sent.']);
    }

    /** First entry of FRONTEND_URL — the app origin (the rest are marketing hosts). */
    public static function appUrl(): string
    {
        $origins = array_filter(explode(',', (string) config('app.frontend_url')));

        return rtrim($origins[0] ?? 'http://localhost:3000', '/');
    }
}
