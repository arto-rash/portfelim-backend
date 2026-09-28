<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use App\Models\Organization;
use App\Models\QuestionSet;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Qurum (organization) space. Access is gated by MEMBERSHIP, not user role:
 * staff owners and promoted teacher org-admins manage; plain teacher members
 * view. Students never have a membership path.
 */
class OrganizationController extends Controller
{
    /** The caller's memberships (drives the Qurumum nav + org switcher). */
    public function index(Request $request): JsonResponse
    {
        $orgs = $request->user()->organizations()->get()->map(fn (Organization $org) => [
            'id' => $org->id,
            'name' => $org->name,
            'slug' => $org->slug,
            'org_role' => $org->pivot->org_role,
            'status' => $org->pivot->status,
        ]);

        return response()->json($orgs);
    }

    /** Org home for any member: details, my role, colleagues, plan state. */
    public function show(Request $request, int $id): JsonResponse
    {
        $org = $this->orgAsMember($request, $id);

        return response()->json($this->payload($org, $request->user()));
    }

    /** Admin-only stats block for the org dashboard. */
    public function overview(Request $request, int $id): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $id);

        $memberIds = $org->activeMembers()->pluck('users.id');
        $teacherIds = $org->activeMembers()->where('users.role', User::ROLE_TEACHER)->pluck('users.id');

        return response()->json([
            'members' => $memberIds->count(),
            'teachers' => $teacherIds->count(),
            'admins' => $org->activeMembers()->wherePivot('org_role', Organization::ROLE_ADMIN)->count(),
            'pending_requests' => $org->members()->wherePivot('status', Organization::MEMBER_PENDING)->count(),
            'open_jobs' => $org->jobPosts()->where('status', 'open')->count(),
            'applications' => JobApplication::whereIn(
                'job_post_id', $org->jobPosts()->select('id'),
            )->count(),
            'exams' => QuestionSet::whereIn('user_id', $teacherIds)->count(),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $id);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'about' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'website' => ['nullable', 'url', 'max:255'],
        ]);

        $org->update($data);

        return response()->json($this->payload($org->fresh(), $request->user()));
    }

    /**
     * Member list — active members are visible to every member (colleagues);
     * pending requests and suspended rows are included for org ADMINS only.
     */
    public function members(Request $request, int $id): JsonResponse
    {
        $org = $this->orgAsMember($request, $id);
        $isAdmin = $org->isAdmin($request->user());

        $query = $org->members()->with('teacherProfile:id,user_id,slug,headline,is_public');
        if (! $isAdmin) {
            $query->wherePivot('status', Organization::MEMBER_ACTIVE);
        }

        $members = $query
            ->orderBy('organization_members.created_at')
            ->get()
            ->map(fn (User $member) => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->role,
                'org_role' => $member->pivot->org_role,
                'status' => $member->pivot->status,
                'is_owner' => $member->id === $org->owner_id,
                'joined_at' => $member->pivot->created_at?->toIso8601String(),
                'profile_slug' => $member->teacherProfile?->is_public
                    ? $member->teacherProfile->slug
                    : null,
                'headline' => $member->teacherProfile?->headline,
            ]);

        return response()->json($members);
    }

    /**
     * Direct add by email (org admin): the classic "admin adds users" path.
     * A pending request for that email is approved; a fresh add is active
     * immediately (the admin IS the approval).
     */
    public function addMember(Request $request, int $id): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $id);

        $data = $request->validate([
            'email' => ['required', 'email:rfc,filter'],
        ]);

        $user = User::whereRaw('lower(email) = ?', [mb_strtolower($data['email'])])->first();

        abort_if($user === null, 404, trans('org.no_such_user'));
        abort_unless($user->role === User::ROLE_TEACHER, 422, trans('org.teachers_only'));

        $membership = $org->membershipOf($user);

        if ($membership === null) {
            $org->members()->attach($user->id, [
                'org_role' => Organization::ROLE_TEACHER,
                'status' => Organization::MEMBER_ACTIVE,
            ]);
        } else {
            // Approves a pending request / reactivates a suspended member.
            $org->members()->updateExistingPivot($user->id, ['status' => Organization::MEMBER_ACTIVE]);
        }

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => Organization::MEMBER_ACTIVE,
        ], 201);
    }

    /**
     * Manage a member (org admin): approve a request, suspend/reactivate,
     * promote/demote. The owner is immutable.
     */
    public function updateMember(Request $request, int $id, int $userId): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $id);

        $data = $request->validate([
            'org_role' => ['sometimes', Rule::in([Organization::ROLE_ADMIN, Organization::ROLE_TEACHER])],
            'status' => ['sometimes', Rule::in([Organization::MEMBER_ACTIVE, Organization::MEMBER_SUSPENDED])],
        ]);

        abort_if($data === [], 422, 'Nothing to update.');
        abort_if($userId === $org->owner_id, 422, trans('org.owner_immutable'));
        abort_unless($org->members()->whereKey($userId)->exists(), 404);

        $org->members()->updateExistingPivot($userId, $data);

        return response()->json(['message' => 'Updated.']);
    }

    /** Remove a member — also serves as "reject request" for pending rows. */
    public function removeMember(Request $request, int $id, int $userId): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $id);

        abort_if($userId === $org->owner_id, 422, trans('org.owner_immutable'));
        abort_unless($org->members()->whereKey($userId)->exists(), 404);

        $org->members()->detach($userId);

        return response()->json(['message' => 'Removed.']);
    }

    /**
     * Leaving on one's own — also lets a pending user cancel their request.
     * Owners can't leave their qurum.
     */
    public function leave(Request $request, int $id): JsonResponse
    {
        // organizations() (not active-only) so pending/suspended rows can be
        // withdrawn by their owner too.
        $org = $request->user()->organizations()->findOrFail($id);

        abort_if($request->user()->id === $org->owner_id, 422, trans('org.owner_immutable'));

        $org->members()->detach($request->user()->id);

        return response()->json(['message' => 'Left.']);
    }

    public function regenerateInvite(Request $request, int $id): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $id);
        $org->regenerateInviteCode();

        return response()->json(['invite_code' => $org->invite_code]);
    }

    /** The qurum's shared library (resources + materials) — any member. */
    public function library(Request $request, int $id): JsonResponse
    {
        $org = $this->orgAsMember($request, $id);

        $documents = \App\Models\Document::query()
            ->where('organization_id', $org->id)
            ->with('user:id,name')
            ->latest()
            ->get()
            ->map(fn ($doc) => [
                'id' => $doc->id,
                'title' => $doc->title,
                'kind' => $doc->kind,
                'original_name' => $doc->original_name,
                'source_url' => $doc->source_url,
                'size' => $doc->size,
                'shared_by' => $doc->user?->name,
                'is_mine' => $doc->user_id === $request->user()->id,
                'created_at' => $doc->created_at->toIso8601String(),
            ]);

        $materials = \App\Models\Material::query()
            ->where('organization_id', $org->id)
            ->where('status', \App\Models\Material::STATUS_COMPLETED)
            ->with('user:id,name')
            ->latest()
            ->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'title' => $m->title,
                'kind' => $m->kind,
                'language' => $m->language,
                'shared_by' => $m->user?->name,
                'is_mine' => $m->user_id === $request->user()->id,
                'created_at' => $m->created_at->toIso8601String(),
            ]);

        return response()->json([
            'documents' => $documents,
            'materials' => $materials,
        ]);
    }

    /** Read a colleague's qurum-shared material (rendered, no edit). */
    public function libraryMaterial(Request $request, int $id, int $materialId): JsonResponse
    {
        $org = $this->orgAsMember($request, $id);

        $material = \App\Models\Material::query()
            ->where('organization_id', $org->id)
            ->where('status', \App\Models\Material::STATUS_COMPLETED)
            ->with('user:id,name')
            ->findOrFail($materialId);

        return response()->json([
            'id' => $material->id,
            'title' => $material->title,
            'kind' => $material->kind,
            'language' => $material->language,
            'shared_by' => $material->user?->name,
            'content_html' => \App\Support\ExamMarkup::markdownToHtml((string) $material->content),
            'created_at' => $material->created_at->toIso8601String(),
        ]);
    }

    public function storeLogo(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $org = $this->orgAsAdmin($request, $id);

        if ($org->logo_path) {
            Storage::disk('local')->delete($org->logo_path);
        }

        $org->logo_path = $request->file('file')->store('orgs/'.$org->id, 'local');
        $org->save();

        return response()->json($this->payload($org, $request->user()));
    }

    public function destroyLogo(Request $request, int $id): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $id);

        if ($org->logo_path) {
            Storage::disk('local')->delete($org->logo_path);
            $org->logo_path = null;
            $org->save();
        }

        return response()->json($this->payload($org, $request->user()));
    }

    private function payload(Organization $org, User $viewer): array
    {
        $isAdmin = $org->isAdmin($viewer);

        return [
            'id' => $org->id,
            'name' => $org->name,
            'slug' => $org->slug,
            'about' => $org->about,
            'location' => $org->location,
            'website' => $org->website,
            'has_logo' => (bool) $org->logo_path,
            'plan' => $org->plan,
            'plan_until' => $org->plan_until?->toIso8601String(),
            'plan_active' => $org->isPlanActive(),
            'members_count' => $org->activeMembers()->count(),
            'my_role' => $isAdmin ? Organization::ROLE_ADMIN : Organization::ROLE_TEACHER,
            'is_owner' => $viewer->id === $org->owner_id,
            // The invite code is a credential — admins only.
            'invite_code' => $isAdmin ? $org->invite_code : null,
        ];
    }

    private function orgAsMember(Request $request, int $id): Organization
    {
        return $request->user()->activeOrganizations()->findOrFail($id);
    }

    private function orgAsAdmin(Request $request, int $id): Organization
    {
        return $request->user()->adminOrganizations()->findOrFail($id);
    }
}
