<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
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
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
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
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => [trans('auth.failed')],
            ]);
        }

        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'user' => $user->withOrgMembership(),
            'token' => $token,
        ]);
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
}
