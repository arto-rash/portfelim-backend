<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * "Forgot password": a link by mail (Laravel's password broker, 60 minutes),
 * then a new password. Also how a Google-only account gets a password.
 *
 * The request never says whether the address has an account — the answer and
 * its timing are the same either way (the mail goes out after the response).
 * The new password logs out every device; the app then signs in through the
 * ordinary /login, so deactivation and pending deletion are handled there.
 */
class PasswordResetController extends Controller
{
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        dispatch(function () use ($data) {
            // A broker refusal (unknown address, a link sent a minute ago)
            // is deliberately invisible to the caller.
            Password::sendResetLink(['email' => $data['email']]);
        })->afterResponse();

        return response()->json(['message' => trans('passwords.sent_if')]);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::reset($data, function (User $user, string $password) {
            $user->password = $password;
            // The link came to this inbox: that is the proof a confirmation mail asks for.
            $user->email_verified_at ??= now();
            $user->save();
            $user->tokens()->delete();
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            // Unknown address and a bad or used token read the same.
            throw ValidationException::withMessages(['token' => [trans('passwords.token')]]);
        }

        return response()->json(['message' => trans('passwords.reset')]);
    }
}
