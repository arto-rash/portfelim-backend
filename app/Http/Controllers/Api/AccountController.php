<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccountDeletion;
use App\Services\GoogleIdToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "Delete my account" — the owner's own, self-service way out.
 *
 * A session alone is not enough: whoever asks must prove again that they are
 * the owner — the password, or for a Google-only account a fresh Google
 * sign-in to the same Google account. Then the account is scheduled, not
 * erased (AccountDeletion): closed now, purged after the grace period.
 */
class AccountController extends Controller
{
    public function destroy(Request $request, GoogleIdToken $google): JsonResponse
    {
        $user = $request->user();

        // An admin viewing as someone must never be able to delete them.
        abort_if($user->impersonatorId() !== null, 403, trans('account.impersonating'));

        if ($user->is_admin) {
            throw ValidationException::withMessages(['account' => [trans('account.admin')]]);
        }

        if (filled($user->password)) {
            $request->validate(['password' => ['required', 'string', 'current_password']]);
        } else {
            $data = $request->validate(['credential' => ['required', 'string']]);
            $claims = $google->verify($data['credential']);
            if ($claims === null || $user->google_id === null || ! hash_equals($user->google_id, (string) $claims['sub'])) {
                throw ValidationException::withMessages(['credential' => [trans('account.google_mismatch')]]);
            }
        }

        $blocking = AccountDeletion::blockingOrganizations($user);
        if ($blocking->isNotEmpty()) {
            throw ValidationException::withMessages(['account' => [
                trans('account.owns_organization', ['names' => $blocking->pluck('name')->implode(', ')]),
            ]]);
        }

        AccountDeletion::schedule($user);

        return response()->json(['purge_at' => AccountDeletion::purgeAt($user)?->toIso8601String()]);
    }
}
