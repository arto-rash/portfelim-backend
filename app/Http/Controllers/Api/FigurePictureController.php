<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FigurePictures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pictures for question figures: a teacher's upload, a search among
 * openly-licensed images, and importing one of the results — plus the
 * public address the quiz shows them from.
 */
class FigurePictureController extends Controller
{
    public function upload(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120']]);
        $stored = FigurePictures::store((string) file_get_contents($request->file('file')->getRealPath()));
        if ($stored === null) {
            throw ValidationException::withMessages(['file' => [trans('validation.image', ['attribute' => 'file'])]]);
        }

        return response()->json(['v' => 1, 'kind' => 'image'] + $stored);
    }

    public function search(Request $request): JsonResponse
    {
        $q = $request->validate(['q' => ['required', 'string', 'max:120']])['q'];
        $results = FigurePictures::search($q);

        // Kept briefly, so "import" can only ever fetch a result we found —
        // the client names it by id, never by URL.
        foreach ($results as $r) {
            Cache::put('figure-picture:'.$r['id'], $r, now()->addHour());
        }

        return response()->json(array_map(fn ($r) => [
            'id' => $r['id'],
            'title' => $r['title'],
            'preview' => FigurePictures::preview($r),
            'credit' => $r['credit'],
        ], $results));
    }

    public function import(Request $request): JsonResponse
    {
        $id = $request->validate(['id' => ['required', 'string', 'max:64']])['id'];
        $result = Cache::get('figure-picture:'.$id);
        abort_if(! is_array($result), 404, 'Search again: that result is no longer available.');

        $stored = FigurePictures::import($result);
        abort_if($stored === null, 422, 'That picture could not be downloaded. Try another one.');

        return response()->json(['v' => 1, 'kind' => 'image'] + $stored);
    }

    /**
     * A picture, publicly: the quiz is taken without signing in, and an
     * <img> cannot carry a token. The name is a content hash — unguessable,
     * and the same bytes forever, so it is cached for good.
     */
    public function show(string $file): Response
    {
        $bytes = FigurePictures::bytes($file);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
