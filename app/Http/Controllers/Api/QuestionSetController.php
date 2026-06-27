<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\QuestionSet;
use App\Services\OpenRouterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class QuestionSetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sets = $request->user()->questionSets()
            ->withCount('questions')
            ->latest()
            ->get();

        return response()->json($sets);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->with('questions')->findOrFail($id);

        return response()->json($set);
    }

    /**
     * Upload material + generate an editable question set.
     */
    public function store(Request $request, OpenRouterService $ai): JsonResponse
    {
        $maxQuestions = (int) config('credits.max_questions_per_set', 50);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'language' => ['required', 'string', 'max:100'],
            'num_mcq' => ['required', 'integer', 'min:0', 'max:'.$maxQuestions],
            'num_open' => ['required', 'integer', 'min:0', 'max:'.$maxQuestions],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'files' => ['nullable', 'array', 'max:20'],
            'files.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif,pdf', 'max:20480'],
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

        // Persist uploads first so the AI service can read them off disk.
        $documents = collect();
        foreach ($request->file('files', []) as $file) {
            $path = $file->store('documents/'.$user->id, 'local');
            $documents->push(Document::create([
                'user_id' => $user->id,
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? $file->getClientMimeType(),
                'size' => $file->getSize(),
            ]));
        }

        try {
            $result = $ai->generateQuestions(
                $documents,
                $data['language'],
                $data['num_mcq'],
                $data['num_open'],
                $data['instructions'] ?? null,
            );
        } catch (Throwable $e) {
            // Generation failed: clean up files and do NOT charge the teacher.
            foreach ($documents as $doc) {
                Storage::disk('local')->delete($doc->path);
                $doc->delete();
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }

        $set = DB::transaction(function () use ($user, $data, $documents, $result, $cost) {
            $set = $user->questionSets()->create([
                'title' => $data['title'],
                'language' => $data['language'],
                'instructions' => $data['instructions'] ?? null,
                'num_mcq' => $data['num_mcq'],
                'num_open' => $data['num_open'],
                'status' => QuestionSet::STATUS_COMPLETED,
                'credits_spent' => $cost,
                'model_used' => $result['model'],
            ]);

            $documents->each(fn (Document $doc) => $doc->update(['question_set_id' => $set->id]));

            foreach ($result['questions'] as $i => $q) {
                $set->questions()->create([
                    'type' => $q['type'],
                    'position' => $i + 1,
                    'prompt' => $q['prompt'],
                    'options' => $q['options'],
                    'answer' => $q['answer'],
                    'explanation' => $q['explanation'],
                    'points' => $q['points'],
                ]);
            }

            $user->spendCredits(
                $cost,
                'Generated "'.$data['title'].'" ('.count($result['questions']).' questions)',
            );

            return $set;
        });

        return response()->json($set->load('questions'), 201);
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
        $set = $request->user()->questionSets()->with('documents')->findOrFail($id);

        foreach ($set->documents as $doc) {
            Storage::disk('local')->delete($doc->path);
            $doc->delete();
        }

        $set->delete(); // cascades questions

        return response()->json(['message' => 'Deleted.']);
    }
}
