<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use App\Models\JobPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A teacher applying to job posts (routes under role:teacher).
 */
class JobApplicationController extends Controller
{
    public function store(Request $request, int $jobId): JsonResponse
    {
        $data = $request->validate([
            'cover_message' => ['nullable', 'string', 'max:5000'],
        ]);

        $post = JobPost::findOrFail($jobId);

        abort_unless($post->isOpen(), 403, trans('jobs.closed'));

        if ($post->applications()->where('user_id', $request->user()->id)->exists()) {
            return response()->json(['message' => trans('jobs.already_applied')], 409);
        }

        $application = $post->applications()->create([
            'user_id' => $request->user()->id,
            'cover_message' => $data['cover_message'] ?? null,
        ]);

        return response()->json($application, 201);
    }

    /** The teacher's own applications with job + hirer context. */
    public function index(Request $request): JsonResponse
    {
        $applications = $request->user()->jobApplications()
            ->with(['jobPost.user:id,name,organization', 'jobPost.organization:id,name,slug'])
            ->latest()
            ->get()
            ->map(fn (JobApplication $app) => [
                'id' => $app->id,
                'status' => $app->status,
                'cover_message' => $app->cover_message,
                'created_at' => $app->created_at->toIso8601String(),
                'job' => $app->jobPost ? [
                    'id' => $app->jobPost->id,
                    'title' => $app->jobPost->title,
                    'organization' => $app->jobPost->organizationLabel(),
                    'is_open' => $app->jobPost->isOpen(),
                ] : null,
            ]);

        return response()->json($applications);
    }

    /** Withdraw an application while it is still pending. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $application = $request->user()->jobApplications()->findOrFail($id);

        abort_unless($application->status === JobApplication::STATUS_PENDING, 403, trans('jobs.not_pending'));

        $application->delete();

        return response()->json(['message' => 'Withdrawn.']);
    }
}
