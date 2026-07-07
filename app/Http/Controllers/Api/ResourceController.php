<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Services\ResourceExtractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class ResourceController extends Controller
{
    /** Own resources + admin-shared (global) + shared to the user's qurums. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $orgIds = $user->activeOrganizations()->pluck('organizations.id');

        $resources = Document::query()
            ->where(fn ($q) => $q->where('user_id', $user->id)
                ->orWhere('is_global', true)
                ->orWhereIn('organization_id', $orgIds))
            ->with('user:id,name')
            ->latest()
            ->get()
            ->map(function (Document $doc) use ($user) {
                $arr = collect($doc->makeHidden('extracted_text')->toArray())->except('user')->all();
                // Who shared it (only meaningful for a colleague's qurum-shared doc).
                $arr['shared_by'] = $doc->organization_id && $doc->user_id !== $user->id
                    ? $doc->user?->name
                    : null;

                return $arr;
            });

        return response()->json($resources);
    }

    /** Share to (or unshare from) one of the caller's qurums. */
    public function share(Request $request, int $id): JsonResponse
    {
        $document = Document::where('user_id', $request->user()->id)->findOrFail($id);

        $data = $request->validate([
            'organization_id' => ['nullable', 'integer'],
        ]);

        $orgId = $data['organization_id'] ?? null;
        if ($orgId !== null) {
            $request->user()->activeOrganizations()->findOrFail($orgId);
        }

        $document->update(['organization_id' => $orgId]);

        return response()->json($document->fresh()->makeHidden('extracted_text'));
    }

    public function store(Request $request, ResourceExtractor $extractor): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'url', 'max:2000'],
            'file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif,pdf,docx,pptx', 'max:20480'],
        ]);

        $user = $request->user();

        if (empty($data['url']) && ! $request->hasFile('file')) {
            throw ValidationException::withMessages(['file' => ['Upload a file or provide a URL.']]);
        }

        if ($request->hasFile('file')) {
            $document = $this->storeFile($request, $extractor, $data['title'] ?? null);
        } else {
            try {
                $document = $this->storeUrl($user->id, $data['url'], $data['title'] ?? null, $extractor);
            } catch (Throwable $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        return response()->json($document->makeHidden('extracted_text'), 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        // Only the owner can delete; global resources are admin-managed elsewhere.
        $document = Document::where('user_id', $request->user()->id)->findOrFail($id);

        if ($document->path) {
            Storage::disk('local')->delete($document->path);
        }
        $document->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function storeFile(Request $request, ResourceExtractor $extractor, ?string $title): Document
    {
        $user = $request->user();
        $file = $request->file('file');
        $path = $file->store('documents/'.$user->id, 'local');
        $text = $extractor->fromFile(Storage::disk('local')->path($path), $file->getClientOriginalName());

        return Document::create([
            'user_id' => $user->id,
            'title' => $title ?: $file->getClientOriginalName(),
            'kind' => 'file',
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?? $file->getClientMimeType(),
            'size' => $file->getSize(),
            'extracted_text' => $text,
        ]);
    }

    private function storeUrl(int $userId, string $url, ?string $title, ResourceExtractor $extractor): Document
    {
        $text = $extractor->fromUrl($url);

        return Document::create([
            'user_id' => $userId,
            'title' => $title ?: $url,
            'kind' => 'url',
            'source_url' => $url,
            'path' => '',
            'original_name' => $url,
            'mime_type' => 'text/html',
            'size' => mb_strlen($text),
            'extracted_text' => $text,
        ]);
    }
}
