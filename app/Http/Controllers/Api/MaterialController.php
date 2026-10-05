<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateMaterialJob;
use App\Models\Document;
use App\Models\Material;
use App\Services\MaterialExport;
use App\Services\ResourceExtractor;
use App\Support\Credits;
use App\Support\ExamMarkup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * AI class materials (lesson plans / worksheets / study notes). Same
 * credits-reserved + background-job lifecycle as exam generation.
 */
class MaterialController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $materials = $request->user()->materials()
            ->latest()
            ->get()
            ->map(fn (Material $m) => $this->summary($m));

        return response()->json($materials);
    }

    public function store(Request $request, ResourceExtractor $extractor): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::in(Material::KINDS)],
            'language' => ['required', 'string', 'max:100'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'document_ids' => ['nullable', 'array', 'max:20'],
            'document_ids.*' => ['integer'],
            'files' => ['nullable', 'array', 'max:20'],
            'files.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif,pdf,docx,pptx', 'max:20480'],
        ]);

        $user = $request->user();
        $cost = Credits::cost((int) config('credits.material_cost', 3), $user);

        if ($user->credits < $cost) {
            return response()->json([
                'message' => "Not enough credits. This generation needs {$cost} credit(s) but you have {$user->credits}.",
                'needed' => $cost,
                'available' => $user->credits,
            ], 402);
        }

        // Library picks: own, admin-global, or shared to one of the user's qurums.
        $existing = collect();
        if (! empty($data['document_ids'])) {
            $orgIds = $user->activeOrganizations()->pluck('organizations.id');
            $existing = Document::query()
                ->where(fn ($q) => $q->where('user_id', $user->id)
                    ->orWhere('is_global', true)
                    ->orWhereIn('organization_id', $orgIds))
                ->whereIn('id', $data['document_ids'])
                ->get();
        }

        $newDocs = collect();
        foreach ($request->file('files', []) as $file) {
            $path = $file->store('documents/'.$user->id, 'local');
            $newDocs->push(Document::create([
                'user_id' => $user->id,
                'title' => $file->getClientOriginalName(),
                'kind' => 'file',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? $file->getClientMimeType(),
                'size' => $file->getSize(),
                'extracted_text' => $extractor->fromFile(
                    Storage::disk('local')->path($path),
                    $file->getClientOriginalName(),
                ),
            ]));
        }

        $documentIds = $existing->concat($newDocs)->pluck('id')->all();

        $material = DB::transaction(function () use ($user, $data, $documentIds, $cost) {
            $material = $user->materials()->create([
                'title' => $data['title'],
                'kind' => $data['kind'],
                'language' => $data['language'], // may be "auto"; the job resolves it
                'instructions' => $data['instructions'] ?? null,
                'status' => Material::STATUS_PROCESSING,
                'credits_spent' => $cost,
            ]);
            $material->documents()->sync($documentIds);
            $user->spendCredits($cost, 'Material: "'.$data['title'].'"');

            return $material;
        });

        GenerateMaterialJob::dispatch($material->id, $data['language']);

        return response()->json($this->summary($material), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $material = $request->user()->materials()->findOrFail($id);

        return response()->json([
            ...$this->summary($material),
            'instructions' => $material->instructions,
            'content' => $material->content,
            'content_html' => $material->content
                ? ExamMarkup::markdownToHtml($material->content)
                : null,
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $material = $request->user()->materials()->findOrFail($id);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'content' => ['sometimes', 'nullable', 'string', 'max:200000'],
        ]);

        $material->update($data);

        return response()->json($this->summary($material));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $request->user()->materials()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** Share to (or unshare from) one of the caller's qurums. */
    public function share(Request $request, int $id): JsonResponse
    {
        $material = $request->user()->materials()->findOrFail($id);

        $data = $request->validate([
            'organization_id' => ['nullable', 'integer'],
        ]);

        $orgId = $data['organization_id'] ?? null;
        if ($orgId !== null) {
            $request->user()->activeOrganizations()->findOrFail($orgId);
        }

        $material->update(['organization_id' => $orgId]);

        return response()->json($this->summary($material->fresh()));
    }

    /** Share with the teacher's own classes — students there can read it. */
    public function shareClasses(Request $request, int $id): JsonResponse
    {
        $material = $request->user()->materials()->findOrFail($id);

        $data = $request->validate([
            'classroom_ids' => ['present', 'array'],
            'classroom_ids.*' => ['integer'],
        ]);

        // Only the teacher's OWN classes can be targeted; anything else in
        // the list simply doesn't survive the intersection.
        $ownIds = $request->user()->classrooms()->pluck('id');
        $material->classrooms()->sync(
            collect($data['classroom_ids'])->map(fn ($v) => (int) $v)->intersect($ownIds)->values()->all(),
        );

        return response()->json($this->summary($material->fresh()));
    }

    public function pdf(Request $request, int $id, MaterialExport $export): Response
    {
        $material = $this->completed($request, $id);

        return response($export->pdf($material), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$export->filename($material, 'pdf').'"',
        ]);
    }

    public function docx(Request $request, int $id, MaterialExport $export): Response
    {
        $material = $this->completed($request, $id);

        return response($export->docx($material), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$export->filename($material, 'docx').'"',
        ]);
    }

    private function completed(Request $request, int $id): Material
    {
        $material = $request->user()->materials()->findOrFail($id);
        abort_unless($material->status === Material::STATUS_COMPLETED, 409, 'This material is not ready yet.');

        return $material;
    }

    private function summary(Material $m): array
    {
        return [
            'id' => $m->id,
            'title' => $m->title,
            'kind' => $m->kind,
            'language' => $m->language,
            'status' => $m->status,
            'error_message' => $m->error_message,
            'credits_spent' => $m->credits_spent,
            'organization_id' => $m->organization_id,
            'classroom_ids' => $m->classrooms()->pluck('classrooms.id'),
            'created_at' => $m->created_at->toIso8601String(),
        ];
    }
}
