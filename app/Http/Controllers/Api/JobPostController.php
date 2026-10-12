<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Organization;
use App\Support\LocalTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Qurum job posts (routes under /org/{organization}/jobs). Gated by org-admin
 * membership — staff owners and promoted teacher org-admins alike.
 */
class JobPostController extends Controller
{
    public function index(Request $request, int $organizationId): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $organizationId);

        $posts = $org->jobPosts()
            ->withCount('applications')
            ->latest()
            ->get();

        return response()->json($posts);
    }

    public function store(Request $request, int $organizationId): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $organizationId);

        $post = $org->jobPosts()->create(
            ['user_id' => $request->user()->id] + $this->validated($request),
        );

        return response()->json($post, 201);
    }

    public function update(Request $request, int $organizationId, int $id): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $organizationId);

        $post = $org->jobPosts()->findOrFail($id);
        $post->update($this->validated($request));

        return response()->json($post->loadCount('applications'));
    }

    public function destroy(Request $request, int $organizationId, int $id): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $organizationId);

        $org->jobPosts()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** Applicants for one of the qurum's posts, with public-profile pointers. */
    public function applications(Request $request, int $organizationId, int $id): JsonResponse
    {
        $org = $this->orgAsAdmin($request, $organizationId);

        $post = $org->jobPosts()->findOrFail($id);

        $applications = $post->applications()
            ->with(['user:id,name,email', 'user.teacherProfile:id,user_id,slug,headline,is_public'])
            ->latest()
            ->get()
            ->map(fn (JobApplication $app) => [
                'id' => $app->id,
                'name' => $app->user->name,
                'email' => $app->user->email,
                'cover_message' => $app->cover_message,
                'status' => $app->status,
                'created_at' => $app->created_at->toIso8601String(),
                'profile_slug' => $app->user->teacherProfile?->is_public
                    ? $app->user->teacherProfile->slug
                    : null,
                'headline' => $app->user->teacherProfile?->headline,
            ]);

        return response()->json([
            'post' => $post->loadCount('applications'),
            'applications' => $applications,
        ]);
    }

    public function updateApplication(Request $request, int $organizationId, int $id, int $application): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(JobApplication::STATUSES)],
        ]);

        $org = $this->orgAsAdmin($request, $organizationId);

        $post = $org->jobPosts()->findOrFail($id);
        $app = $post->applications()->findOrFail($application);
        $app->update($data);

        return response()->json($app);
    }

    private function orgAsAdmin(Request $request, int $organizationId): Organization
    {
        return $request->user()->adminOrganizations()->findOrFail($organizationId);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'location' => ['nullable', 'string', 'max:255'],
            'employment_type' => ['nullable', Rule::in(JobPost::EMPLOYMENT_TYPES)],
            'salary' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in([JobPost::STATUS_OPEN, JobPost::STATUS_CLOSED])],
            'expires_at' => ['nullable', 'date'],
        ]);

        // A UTC instant whatever offset (or none: Baku) was sent.
        if (array_key_exists('expires_at', $data)) {
            $data['expires_at'] = LocalTime::parse($data['expires_at']);
        }

        return $data;
    }
}
