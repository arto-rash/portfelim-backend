<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public job board. No auth middleware — a bearer token, when present, adds
 * the viewer's own application state to `show`.
 */
class PublicJobController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = JobPost::query()
            ->where('status', JobPost::STATUS_OPEN)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with(['user:id,name,organization', 'organization:id,name,slug']);

        if ($q = trim((string) $request->query('q'))) {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(function ($w) use ($like) {
                $w->whereRaw('lower(title) like ?', [$like])
                    ->orWhereRaw('lower(description) like ?', [$like]);
            });
        }
        if ($subject = trim((string) $request->query('subject'))) {
            $query->whereRaw('lower(coalesce(subject, ?)) like ?', ['', '%'.mb_strtolower($subject).'%']);
        }
        if ($location = trim((string) $request->query('location'))) {
            $query->whereRaw('lower(coalesce(location, ?)) like ?', ['', '%'.mb_strtolower($location).'%']);
        }
        if ($type = $request->query('type')) {
            $query->where('employment_type', $type);
        }

        $page = $query->latest()->paginate(10);

        $page->getCollection()->transform(fn (JobPost $post) => $this->card($post));

        return response()->json($page);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        // Closed/expired posts still render (with a closed flag) so shared
        // links don't dead-end.
        $post = JobPost::with(['user:id,name,organization', 'organization:id,name,slug'])->findOrFail($id);

        $viewer = auth('sanctum')->user();
        $application = $viewer
            ? $post->applications()->where('user_id', $viewer->id)->first()
            : null;

        return response()->json([
            ...$this->card($post),
            'description' => $post->description,
            'is_owner' => $viewer?->id === $post->user_id,
            'has_applied' => (bool) $application,
            'application_status' => $application?->status,
        ]);
    }

    private function card(JobPost $post): array
    {
        return [
            'id' => $post->id,
            'title' => $post->title,
            'subject' => $post->subject,
            'location' => $post->location,
            'employment_type' => $post->employment_type,
            'salary' => $post->salary,
            'organization' => $post->organizationLabel(),
            'organization_slug' => $post->organization?->slug,
            'is_open' => $post->isOpen(),
            'expires_at' => $post->expires_at?->toIso8601String(),
            'created_at' => $post->created_at->toIso8601String(),
        ];
    }
}
