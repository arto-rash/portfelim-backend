<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Teacher invite links: /join/{code} previews the qurum and lets the
 * logged-in teacher REQUEST membership. An org admin approves the request
 * before any access is granted (best practice — a leaked link only floods
 * the approval queue, it never grants access by itself).
 */
class OrgInviteController extends Controller
{
    /** Public preview so the landing page can show what's being joined. */
    public function show(string $code): JsonResponse
    {
        $org = Organization::where('invite_code', strtoupper($code))->firstOrFail();

        return response()->json([
            'name' => $org->name,
            'slug' => $org->slug,
            'location' => $org->location,
            'members_count' => $org->members()->count(),
        ]);
    }

    /** Request membership as org_role=teacher (route is role:teacher gated). */
    public function join(Request $request, string $code): JsonResponse
    {
        $org = Organization::where('invite_code', strtoupper($code))->firstOrFail();
        $membership = $org->membershipOf($request->user());

        // Suspended members can't re-request through the link — that's an
        // admin decision to reverse.
        abort_if($membership?->status === Organization::MEMBER_SUSPENDED, 403, trans('org.suspended'));

        if ($membership === null) {
            $org->members()->attach($request->user()->id, [
                'org_role' => Organization::ROLE_TEACHER,
                'status' => Organization::MEMBER_PENDING,
            ]);
        }

        $status = $membership?->status ?? Organization::MEMBER_PENDING;

        return response()->json([
            'organization' => ['id' => $org->id, 'name' => $org->name, 'slug' => $org->slug],
            'status' => $status,
            'message' => $status === Organization::MEMBER_ACTIVE
                ? trans('org.joined')
                : trans('org.request_sent'),
        ]);
    }
}
