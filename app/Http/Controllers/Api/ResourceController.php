<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Services\ResourceExtractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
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

    /**
     * The uploaded file itself, for anyone who sees it in their list.
     * ?thumb=1 gives a small JPEG of an image, for the list.
     */
    public function file(Request $request, int $id): Response
    {
        $user = $request->user();
        $orgIds = $user->activeOrganizations()->pluck('organizations.id');
        $document = Document::query()
            ->where(fn ($q) => $q->where('user_id', $user->id)
                ->orWhere('is_global', true)
                ->orWhereIn('organization_id', $orgIds))
            ->findOrFail($id);
        abort_unless($document->kind === 'file' && $document->path && Storage::disk('local')->exists($document->path), 404);

        $headers = ['Cache-Control' => 'private, max-age=86400'];
        if ($request->boolean('thumb') && str_starts_with((string) $document->mime_type, 'image/')) {
            $thumb = self::thumbnail(Storage::disk('local')->path($document->path), 240);
            if ($thumb !== null) {
                return response($thumb, 200, $headers + ['Content-Type' => 'image/jpeg']);
            }
        }

        return Storage::disk('local')->response($document->path, $document->original_name,
            $headers + ['Content-Type' => (string) $document->mime_type], 'inline');
    }

    /** A JPEG at most $max px on its long side, or null when GD can't read it. */
    private static function thumbnail(string $file, int $max): ?string
    {
        $src = @imagecreatefromstring((string) @file_get_contents($file));
        if ($src === false) {
            return null;
        }
        // Phone photos carry their rotation in EXIF.
        $orientation = function_exists('exif_read_data') ? (@exif_read_data($file)['Orientation'] ?? 1) : 1;
        $src = match ((int) $orientation) {
            3 => imagerotate($src, 180, 0),
            6 => imagerotate($src, -90, 0),
            8 => imagerotate($src, 90, 0),
            default => $src,
        };
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $max / max($w, $h));
        $dst = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        ob_start();
        imagejpeg($dst, null, 80);

        return (string) ob_get_clean();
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
