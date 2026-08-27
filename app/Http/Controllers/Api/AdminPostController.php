<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Blog authoring, admin-only. The public read side lives in
 * PublicPostController; this is everything with a pen in its hand.
 *
 * Same gate style as AdminController: an inline ensureAdmin rather than
 * middleware, because that is what every other /admin endpoint already does
 * and two gate mechanisms are one too many.
 */
class AdminPostController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json([
            'posts' => Post::query()
                ->orderByDesc('created_at')
                ->get(['id', 'slug', 'title', 'excerpt', 'published_at', 'created_at', 'updated_at']),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json(['post' => Post::findOrFail($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);
        $data = $this->validated($request);

        $post = Post::create([
            'slug' => Post::slugFromTitle($data['title']),
            'title' => $data['title'],
            'excerpt' => $data['excerpt'] ?? null,
            'body' => $data['body'],
            'published_at' => ($data['published'] ?? false) ? now() : null,
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['post' => $post], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);
        $post = Post::findOrFail($id);
        $data = $this->validated($request);

        // The slug survives edits: it is the public URL, and retitling a
        // published post must not break links already shared.
        $post->update([
            'title' => $data['title'],
            'excerpt' => $data['excerpt'] ?? null,
            'body' => $data['body'],
            // Publishing stamps now; re-saving an already published post keeps
            // its original date rather than bumping it to the top of the list.
            'published_at' => ($data['published'] ?? false)
                ? ($post->published_at ?? now())
                : null,
        ]);

        return response()->json(['post' => $post]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);
        Post::findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'excerpt' => ['nullable', 'string', 'max:500'],
            'body' => ['required', 'string', 'max:200000'],
            'published' => ['nullable', 'boolean'],
        ]);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_admin, 403, 'Admins only.');
    }
}
