<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateExamJob;
use App\Models\Document;
use App\Models\QuestionSet;
use App\Services\ResourceExtractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class QuestionSetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $request->user()->questionSets()
            ->withCount('questions')
            ->latest();

        if ($purpose = $request->query('purpose')) {
            $query->where('purpose', $purpose);
        }

        return response()->json($query->get());
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->with('questions')->findOrFail($id);

        return response()->json($set);
    }

    /**
     * Upload material + generate an editable question set.
     */
    public function store(Request $request, ResourceExtractor $extractor): JsonResponse
    {
        $maxQuestions = (int) config('credits.max_questions_per_set', 50);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'purpose' => ['nullable', 'in:exam,homework'],
            'language' => ['required', 'string', 'max:100'],
            'num_mcq' => ['required', 'integer', 'min:0', 'max:'.$maxQuestions],
            'num_open' => ['required', 'integer', 'min:0', 'max:'.$maxQuestions],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'num_variants' => ['nullable', 'integer', 'min:1', 'max:10'],
            'document_ids' => ['nullable', 'array', 'max:20'],
            'document_ids.*' => ['integer'],
            'files' => ['nullable', 'array', 'max:20'],
            'files.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif,pdf,docx,pptx', 'max:20480'],
        ]);

        $total = $data['num_mcq'] + $data['num_open'];

        if ($total < 1) {
            throw ValidationException::withMessages([
                'num_mcq' => ['Request at least one question in total.'],
            ]);
        }

        if ($total > $maxQuestions) {
            throw ValidationException::withMessages([
                'num_mcq' => ["You can request at most {$maxQuestions} questions in total."],
            ]);
        }

        $cost = max(
            (int) config('credits.min_cost', 1),
            $total * (int) config('credits.cost_per_question', 1),
        );

        $user = $request->user();

        if ($user->credits < $cost) {
            return response()->json([
                'message' => "Not enough credits. This generation needs {$cost} credit(s) but you have {$user->credits}.",
                'needed' => $cost,
                'available' => $user->credits,
            ], 402);
        }

        // Existing library resources the teacher picked (their own, admin-global,
        // or shared to one of their qurums).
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

        // New uploads – persisted and added to the teacher's library (extract text for docx/pptx).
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

        $documents = $existing->concat($newDocs);
        $documentIds = $documents->pluck('id')->all();

        $numVariants = (int) ($data['num_variants'] ?? 1);
        $groupId = (string) Str::uuid();
        $variants = [];

        // Create each variant up front in "processing" status with credits reserved,
        // then generate it in the background – the slow model call must not block the
        // request. The dashboard shows progress and the job marks each completed/failed.
        for ($v = 1; $v <= $numVariants; $v++) {
            if ($user->credits < $cost) {
                break;
            }

            $set = DB::transaction(function () use ($user, $data, $documentIds, $cost, $groupId, $v) {
                $set = $user->questionSets()->create([
                    'title' => $data['title'],
                    'purpose' => $data['purpose'] ?? QuestionSet::PURPOSE_EXAM,
                    'language' => $data['language'], // requested (may be "auto"); the job resolves it
                    'instructions' => $data['instructions'] ?? null,
                    'group_id' => $groupId,
                    'variant_number' => $v,
                    'num_mcq' => $data['num_mcq'],
                    'num_open' => $data['num_open'],
                    'status' => QuestionSet::STATUS_PROCESSING,
                    'credits_spent' => $cost,
                ]);

                $set->documents()->attach($documentIds);
                $user->spendCredits($cost, 'Generating "'.$data['title'].'" – variant '.$v);

                return $set;
            });

            GenerateExamJob::dispatch($set->id, $data['language']);
            $variants[] = $set;
        }

        if (empty($variants)) {
            foreach ($newDocs as $doc) {
                Storage::disk('local')->delete($doc->path);
                $doc->delete();
            }

            return response()->json(['message' => 'Not enough credits to start generation.'], 402);
        }

        return response()->json(['group_id' => $groupId, 'variants' => $variants], 201);
    }

    /**
     * Re-run a failed generation: re-reserve the same credits (they were refunded
     * on failure) and dispatch the job again. Only a failed set can be retried.
     */
    public function retry(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $set = $user->questionSets()->findOrFail($id);

        if ($set->status !== QuestionSet::STATUS_FAILED) {
            return response()->json(['message' => 'Only a failed generation can be retried.'], 422);
        }

        $cost = (int) $set->credits_spent;

        if ($cost > 0 && $user->credits < $cost) {
            return response()->json([
                'message' => "Not enough credits. Retrying needs {$cost} credit(s) but you have {$user->credits}.",
                'needed' => $cost,
                'available' => $user->credits,
            ], 402);
        }

        // Flip failed -> processing atomically so a double-click can't charge twice
        // or dispatch two jobs; only the request that wins the conditional update proceeds.
        $started = DB::transaction(function () use ($set, $user, $cost) {
            $claimed = QuestionSet::whereKey($set->id)
                ->where('status', QuestionSet::STATUS_FAILED)
                ->update(['status' => QuestionSet::STATUS_PROCESSING, 'error_message' => null]);

            if (! $claimed) {
                return false;
            }

            if ($cost > 0) {
                $user->spendCredits($cost, 'Retrying "'.$set->title.'"');
            }

            return true;
        });

        if (! $started) {
            return response()->json(['message' => 'This generation is already being retried.'], 409);
        }

        // $set->language holds the originally requested value (the job resolves "auto").
        GenerateExamJob::dispatch($set->id, $set->language);

        return response()->json($set->fresh());
    }

    /**
     * Save teacher edits: set metadata + a full replacement of the questions.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->findOrFail($id);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'language' => ['sometimes', 'required', 'string', 'max:100'],
            'questions' => ['required', 'array', 'min:1'],
            'questions.*.type' => ['required', 'in:mcq,open'],
            'questions.*.prompt' => ['required', 'string'],
            'questions.*.options' => ['nullable', 'array'],
            'questions.*.options.*' => ['string'],
            'questions.*.answer' => ['nullable', 'string'],
            'questions.*.explanation' => ['nullable', 'string'],
            'questions.*.points' => ['nullable', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($set, $data) {
            $set->fill(array_filter([
                'title' => $data['title'] ?? null,
                'language' => $data['language'] ?? null,
            ], fn ($v) => ! is_null($v)));

            $mcq = 0;
            $open = 0;

            $set->questions()->delete();

            foreach ($data['questions'] as $i => $q) {
                $type = $q['type'];
                $type === 'mcq' ? $mcq++ : $open++;

                $set->questions()->create([
                    'type' => $type,
                    'position' => $i + 1,
                    'prompt' => $q['prompt'],
                    'options' => $type === 'mcq' ? array_values($q['options'] ?? []) : [],
                    'answer' => $q['answer'] ?? '',
                    'explanation' => $q['explanation'] ?? null,
                    'points' => $q['points'] ?? 1,
                ]);
            }

            $set->num_mcq = $mcq;
            $set->num_open = $open;
            $set->save();
        });

        return response()->json($set->load('questions'));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->findOrFail($id);

        $set->delete(); // cascades questions + pivot links; library resources are kept

        return response()->json(['message' => 'Deleted.']);
    }
}
