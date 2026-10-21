<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Services\AccountDeletion;
use App\Services\GoogleIdToken;
use App\Services\RosterLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc,filter', 'max:255', 'unique:users,email'],
            // Which roles may self-register is config-driven: teacher-only
            // during the AI-first relaunch (see config/features.php).
            'role' => ['required', Rule::in(config('features.registration_roles', ['teacher']))],
            'school' => ['nullable', 'string', 'max:255'],
            'organization' => ['nullable', 'string', 'max:255', 'required_if:role,staff'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'ref' => ['nullable', 'string', 'max:12'],
        ]);

        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'role' => $data['role'],
                'school' => $data['school'] ?? null,
                'organization' => $data['organization'] ?? null,
                'password' => $data['password'],
                'credits' => 0,
                'is_admin' => $data['email'] === config('services.admin.email'),
            ]);

            // A staff registration IS a qurum: the org entity is created with
            // the account and the registrant becomes its owner/admin.
            if ($user->isStaff()) {
                $org = Organization::create([
                    'owner_id' => $user->id,
                    'name' => $data['organization'],
                    'slug' => Organization::generateSlug($data['organization']),
                    'invite_code' => Organization::generateInviteCode(),
                    'plan' => Organization::PLAN_TRIAL,
                    'plan_until' => now()->addDays((int) config('services.org_plan.trial_days', 30)),
                ]);
                $org->members()->attach($user->id, [
                    'org_role' => Organization::ROLE_ADMIN,
                    'status' => Organization::MEMBER_ACTIVE,
                ]);
            }

            return $user;
        });

        // Credits only mean something to teachers (exam generation).
        $bonus = (int) config('credits.signup_bonus', 0);
        if ($bonus > 0 && $user->isTeacher()) {
            $user->grantCredits($bonus, 'Signup bonus');
        }

        // Referral: credit the referrer (up to their invite cap) when someone
        // signs up with their code. Set the link first, then award for the
        // first REFERRAL_MAX_INVITES joins only.
        if (! empty($data['ref'])) {
            $referrer = User::where('referral_code', $data['ref'])->first();
            if ($referrer && $referrer->id !== $user->id) {
                $user->referred_by = $referrer->id;
                $user->save();

                if ($referrer->referrals()->count() <= User::REFERRAL_MAX_INVITES) {
                    $referrer->grantCredits(User::REFERRAL_CREDITS, 'Referral: '.$user->name.' joined');
                }
            }
        }

        // A new student may already be on a teacher's roster by email.
        RosterLinker::linkNewStudent($user);

        // Confirmation mail, non-blocking: the account works immediately and
        // the app shows a banner until the link is clicked. A mail failure
        // must not eat the registration — the banner's resend button covers it.
        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e);
        }

        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'user' => $user->withOrgMembership(),
            'token' => $token,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $user = User::where('email', $data['email'])->first();

        // blank($user->password) is a Google-only account. It must fail the
        // same way a wrong password does, not with a distinguishable error:
        // otherwise this endpoint reports which addresses are registered.
        if (! $user || blank($user->password) || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => [trans('auth.failed')],
            ]);
        }

        // Checked after the credentials, never before: answering "deactivated"
        // to a wrong password would tell an attacker the address is registered.
        $restored = $this->cancelPendingDeletion($user);
        $this->refuseIfDeactivated($user);

        $token = $this->signInToken($user, $request->boolean('remember', true));

        return response()->json([
            'user' => $user->withOrgMembership(),
            'token' => $token,
            'deletion_cancelled' => $restored,
        ]);
    }

    /**
     * Sign in (or sign up) with a Google ID token from the browser.
     *
     * One endpoint for both, because from the visitor's side "Google ilə davam
     * edin" is one action — asking them whether they already have an account
     * is asking them something they should not have to remember.
     *
     * Matching is by Google's subject id first, then by verified email. The
     * email fallback is what links a Google sign-in to an account that was
     * originally created with a password, instead of raising "that email is
     * taken" against the person who owns it. It is only safe because the token
     * is verified and email_verified is required — see GoogleIdToken.
     */
    public function google(Request $request, GoogleIdToken $verifier): JsonResponse
    {
        $data = $request->validate([
            'credential' => ['required', 'string'],
            'ref' => ['nullable', 'string', 'max:12'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $claims = $verifier->verify($data['credential']);

        if ($claims === null) {
            throw ValidationException::withMessages([
                'credential' => [trans('auth.google_failed')],
            ]);
        }

        $existing = User::where('google_id', $claims['sub'])->first()
            ?? User::where('email', $claims['email'])->first();

        // Google is the other front door; a suspension that only closed the
        // password one would not be a suspension at all.
        $restored = $existing ? $this->cancelPendingDeletion($existing) : false;
        if ($existing) {
            $this->refuseIfDeactivated($existing);
        }

        $user = $existing
            ? $this->linkGoogle($existing, $claims['sub'])
            : $this->createFromGoogle($claims, $data['ref'] ?? null);

        return response()->json([
            'user' => $user->withOrgMembership(),
            'token' => $this->signInToken($user, $request->boolean('remember', true)),
            // The status code already says this, but a client reading through a
            // fetch wrapper does not see it — and this is what decides whether
            // someone lands in onboarding or on their dashboard.
            'created' => ! $existing,
            'deletion_cancelled' => $restored,
        ], $existing ? 200 : 201);
    }

    /**
     * Stop a suspended account at either sign-in door.
     *
     * The message is deliberately incurious about why — it says the account is
     * deactivated and where to ask, and nothing else. Any surviving tokens are
     * dropped here too: a suspension has to reach the sessions the person
     * already had open, not just the next login.
     */
    /**
     * The owner signing in during the grace period takes the account back.
     * Only a deletion they asked for: a suspension still stands.
     */
    private function cancelPendingDeletion(User $user): bool
    {
        if ($user->deletion_requested_at === null || $user->deactivated_at !== null) {
            return false;
        }
        AccountDeletion::cancel($user);

        return true;
    }

    private function refuseIfDeactivated(User $user): void
    {
        if (! $user->isDeactivated()) {
            return;
        }

        $user->tokens()->delete();

        throw ValidationException::withMessages([
            'email' => [trans('auth.deactivated')],
        ]);
    }

    /** Attach the Google identity to an account that already exists. */
    private function linkGoogle(User $user, string $sub): User
    {
        if ($user->google_id !== $sub) {
            $user->google_id = $sub;
            $user->save();
        }

        return $user;
    }

    /**
     * @param  array{sub:string,email:string,name:?string}  $claims
     */
    private function createFromGoogle(array $claims, ?string $ref): User
    {
        // Self-registration is role-gated (config/features.php); Google
        // sign-up gets the same first allowed role rather than its own policy,
        // so the two doors cannot drift apart.
        $role = config('features.registration_roles', ['teacher'])[0] ?? 'teacher';

        $user = User::create([
            'name' => $claims['name'] ?: mb_strstr($claims['email'], '@', true),
            'email' => $claims['email'],
            'google_id' => $claims['sub'],
            'role' => $role,
            // No password: this account signs in through Google only, and the
            // password path refuses an account without one.
            'password' => null,
            'credits' => 0,
            'is_admin' => $claims['email'] === config('services.admin.email'),
        ]);

        // Google only issues tokens for verified addresses (GoogleIdToken
        // enforces email_verified), so the account arrives confirmed — no
        // mail, no banner.
        $user->markEmailAsVerified();

        $bonus = (int) config('credits.signup_bonus', 0);
        if ($bonus > 0 && $user->isTeacher()) {
            $user->grantCredits($bonus, 'Signup bonus');
        }

        if (filled($ref)) {
            $referrer = User::where('referral_code', $ref)->first();
            if ($referrer && $referrer->id !== $user->id) {
                $user->referred_by = $referrer->id;
                $user->save();

                if ($referrer->referrals()->count() <= User::REFERRAL_MAX_INVITES) {
                    $referrer->grantCredits(User::REFERRAL_CREDITS, 'Referral: '.$user->name.' joined');
                }
            }
        }

        RosterLinker::linkNewStudent($user);

        return $user;
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($request->user()->withOrgMembership());
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    /** How long a sign-in lasts without "Məni xatırla": a school day on a shared computer. */
    private const SESSION_HOURS = 12;

    /**
     * A sign-in token: kept until sign-out when the teacher asks to be
     * remembered, otherwise expiring after a school day (the browser also
     * forgets it when it closes).
     */
    private function signInToken(User $user, bool $remember): string
    {
        return $user->createToken('api', ['*'], $remember ? null : now()->addHours(self::SESSION_HOURS))->plainTextToken;
    }
}
