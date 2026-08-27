<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use Illuminate\Http\JsonResponse;

/**
 * The blog, read side. No auth: these feed the public /blog pages, which are
 * server-rendered for search engines. Drafts (published_at null) do not exist
 * as far as this controller is concerned.
 */
class PublicPostController extends Controller
{
    public function index(): JsonResponse
    {
        return response()
            ->json([
                'posts' => Post::query()
                    ->whereNotNull('published_at')
                    ->orderByDesc('published_at')
                    ->get(['slug', 'title', 'excerpt', 'published_at']),
            ])
            ->header('Cache-Control', 'public, max-age=300');
    }

    public function show(string $slug): JsonResponse
    {
        $post = Post::query()
            ->whereNotNull('published_at')
            ->where('slug', $slug)
            ->firstOrFail();

        return response()
            ->json([
                'post' => $post->only(['slug', 'title', 'excerpt', 'body', 'published_at', 'updated_at']),
            ])
            ->header('Cache-Control', 'public, max-age=300');
    }
}
