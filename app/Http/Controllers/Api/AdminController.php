<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ResourceExtractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminController extends Controller
{
    public function stats(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json([
            'users' => User::count(),
            'sets' => QuestionSet::count(),
            'global_resources' => Document::where('is_global', true)->count(),
        ]);
    }

    /** Shared resources every teacher can pick from (the books-library). */
    public function resources(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json(
            Document::where('is_global', true)->latest()->get()->makeHidden('extracted_text'),
        );
    }

    public function storeResource(Request $request, ResourceExtractor $extractor): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'url', 'max:2000'],
            'file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif,pdf,docx,pptx', 'max:20480'],
        ]);

        if (empty($data['url']) && ! $request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => ['Upload a file or provide a URL.']]);
        }

        $userId = $request->user()->id;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $path = $file->store('documents/global', 'local');
            $document = Document::create([
                'user_id' => $userId,
                'title' => $data['title'] ?: $file->getClientOriginalName(),
                'kind' => 'file',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? $file->getClientMimeType(),
                'size' => $file->getSize(),
                'extracted_text' => $extractor->fromFile(
                    Storage::disk('local')->path($path),
                    $file->getClientOriginalName(),
                ),
                'is_global' => true,
            ]);
        } else {
            try {
                $text = $extractor->fromUrl($data['url']);
            } catch (Throwable $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            $document = Document::create([
                'user_id' => $userId,
                'title' => $data['title'] ?: $data['url'],
                'kind' => 'url',
                'source_url' => $data['url'],
                'path' => '',
                'original_name' => $data['url'],
                'mime_type' => 'text/html',
                'size' => mb_strlen($text),
                'extracted_text' => $text,
                'is_global' => true,
            ]);
        }

        return response()->json($document->makeHidden('extracted_text'), 201);
    }

    public function destroyResource(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $document = Document::where('is_global', true)->findOrFail($id);

        if ($document->path) {
            Storage::disk('local')->delete($document->path);
        }
        $document->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_admin, 403, 'Admins only.');
    }
}
