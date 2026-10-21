<?php

namespace App\Http\Controllers\Api;

use App\Support\VennMath;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateExamJob;
use App\Jobs\RefineExamJob;
use App\Jobs\WarmMathImages;
use App\Models\Document;
use App\Models\Question;
use App\Models\QuestionSet;
use App\Models\User;
use App\Services\ExamRequestInterpreter;
use App\Services\QuestionMixResolver;
use App\Services\RefineIntent;
use App\Services\ResourceExtractor;
use App\Support\Credits;
use App\Support\Diagrams;
use App\Support\FigureSpec;
use App\Support\MusicMath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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

        $sets = $query->get();

        // How many of each type the set really has, for the list's "12 qapalı ·
        // 3 açıq · 5 doğru/yanlış": counted from the questions in one grouped
        // query (they are the truth after any edit), else what the blueprint
        // asked for while a set is still being made.
        $counted = Question::query()
            ->whereIn('question_set_id', $sets->pluck('id'))
            ->selectRaw('question_set_id, type, count(*) as n')
            ->groupBy('question_set_id', 'type')
            ->get()
            ->groupBy('question_set_id');

        $sets->each(function (QuestionSet $set) use ($counted) {
            $real = ($counted[$set->id] ?? collect())->mapWithKeys(fn ($row) => [$row->type => (int) $row->n])->all();
            $counts = $real ?: ($set->blueprint['produced_counts'] ?? $set->blueprint['counts'] ?? []);
            $ordered = [];
            foreach (Question::TYPES as $type) {
                if ((int) ($counts[$type] ?? 0) > 0) {
                    $ordered[$type] = (int) $counts[$type];
                }
            }
            $set->setAttribute('type_counts', $ordered ?: null);
        });

        return response()->json($sets);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->with('questions')->findOrFail($id);

        // Its variants, so the test page can switch between them (this one included).
        $variants = $set->group_id
            ? $request->user()->questionSets()->where('group_id', $set->group_id)->orderBy('variant_number')
                ->get(['id', 'variant_number', 'status', 'error_message'])
            : collect();

        return response()->json([...$set->toArray(), 'siblings' => $variants->count() > 1 ? $variants : []]);
    }

    /**
     * The new-exam page's one sentence read into the form's fields ("9-cu
     * sinif, kvadratik funksiya, 15 sual") – shown as chips while the teacher
     * types, never required: understood=false means "keep your defaults".
     */
    public function interpret(Request $request, ExamRequestInterpreter $interpreter): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:2000'],
            'locale' => ['nullable', 'string', 'in:az,ru,en'],
            'purpose' => ['nullable', 'in:exam,homework'],
        ]);

        return response()->json($interpreter->interpret(
            $request->user(),
            $data['text'],
            $data['locale'] ?? 'az',
            $data['purpose'] ?? QuestionSet::PURPOSE_EXAM,
        ));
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
            // Legacy pair (old clients) — the counts map below wins when present.
            'num_mcq' => ['nullable', 'integer', 'min:0', 'max:'.$maxQuestions],
            'num_open' => ['nullable', 'integer', 'min:0', 'max:'.$maxQuestions],
            // Assessment spec (new flow) — all optional, smart-defaulted client-side.
            'subject' => ['nullable', 'string', 'max:100'],
            'grade' => ['nullable', 'string', 'max:50'],
            'curriculum' => ['nullable', 'string', 'max:100'],
            // A standardized exam (config/exams.php) instead of a school grade.
            'exam' => ['nullable', 'string', Rule::in(array_keys(config('exams')))],
            'assessment_type' => ['nullable', 'in:'.implode(',', QuestionSet::ASSESSMENT_TYPES)],
            'difficulty' => ['nullable', 'in:'.implode(',', QuestionSet::DIFFICULTIES)],
            'counts' => ['nullable', 'array'],
            'counts.*' => ['integer', 'min:0', 'max:'.$maxQuestions],
            'bloom' => ['nullable', 'array'],
            'bloom.*' => ['integer', 'min:0', 'max:100'],
            // Share of PRACTICAL questions (0 = fully theoretical). Absent
            // means the model balances by its own judgment.
            'practice_pct' => ['nullable', 'integer', 'min:0', 'max:100'],
            'use_passage' => ['nullable', 'boolean'],
            // The teacher may supply the reading text themselves; left empty the
            // model writes one. The count is how many questions hang off it.
            'passage_text' => ['nullable', 'string', 'max:5000'],
            'passage_count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'use_curriculum' => ['nullable', 'boolean'],
            // The school's sector (Azerbaijani / Russian / English): in ru/en,
            // Azərbaycan dili is taught as the state language.
            'sector' => ['nullable', 'in:az,ru,en'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'num_variants' => ['nullable', 'integer', 'min:1', 'max:10'],
            // The teacher's own finished tests to model this one on ("like my X, but…").
            'reference_set_ids' => ['nullable', 'array', 'max:3'],
            'reference_set_ids.*' => ['integer', 'distinct', Rule::exists('question_sets', 'id')
                ->where('user_id', $request->user()->id)
                ->where('status', QuestionSet::STATUS_COMPLETED)],
            'document_ids' => ['nullable', 'array', 'max:20'],
            'document_ids.*' => ['integer'],
            'files' => ['nullable', 'array', 'max:20'],
            'files.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif,pdf,docx,pptx', 'max:20480'],
        ]);
        // A title made from a long request: cut at a whole word, as the editor allows 120.
        $data['title'] = self::shortTitle($data['title']);

        // Effective per-type counts: the new counts map, else the legacy pair.
        $counts = collect($data['counts'] ?? [])
            ->only(Question::TYPES)
            ->map(fn ($n) => (int) $n)
            ->filter(fn ($n) => $n > 0)
            ->all();

        if ($counts === []) {
            $counts = array_filter([
                'mcq' => (int) ($data['num_mcq'] ?? 0),
                'open' => (int) ($data['num_open'] ?? 0),
            ]);
        }

        $total = array_sum($counts);

        if ($total < 1) {
            throw ValidationException::withMessages([
                'counts' => ['Request at least one question in total.'],
            ]);
        }

        if ($total > $maxQuestions) {
            throw ValidationException::withMessages([
                'counts' => ["You can request at most {$maxQuestions} questions in total."],
            ]);
        }

        // The teacher's own words decide the mix when they set one ("25 sual:
        // 15 qapalı, 10 açıq", "bütün suallar test olsun") — over the form's
        // automatic or hand-edited balance. Read once, so every variant agrees.
        $requestedCounts = $counts;
        $mix = app(QuestionMixResolver::class)->resolve($data['instructions'] ?? null, $counts, $maxQuestions);
        $counts = $mix['counts'];
        $total = array_sum($counts);

        $bloom = collect($data['bloom'] ?? [])
            ->only(['remember', 'understand', 'apply', 'analyze', 'evaluate', 'create'])
            ->map(fn ($n) => (int) $n)
            ->filter(fn ($n) => $n > 0)
            ->all();

        // The reading block is a slice of the exam, not an addition to it: its
        // questions come out of the same total, so asking for more of them than
        // the exam has is a contradiction rather than a bigger exam.
        $usePassage = (bool) ($data['use_passage'] ?? false);
        $passageText = $usePassage ? trim((string) ($data['passage_text'] ?? '')) : '';
        $passageText = $passageText !== '' ? $passageText : null;
        $passageCount = null;

        if ($usePassage) {
            $requested = (int) ($data['passage_count'] ?? 0);
            $passageCount = $requested > 0 ? $requested : min(4, $total);

            if ($passageCount > $total) {
                throw ValidationException::withMessages([
                    'passage_count' => ["The reading block cannot cover more than the {$total} questions in the exam."],
                ]);
            }
        }

        $blueprint = array_filter([
            'counts' => $counts,
            'counts_source' => $mix['source'] === 'instructions' ? 'instructions' : null,
            'requested_counts' => $mix['source'] === 'instructions' ? $requestedCounts : null,
            'bloom' => $bloom ?: null,
            // isset(), not truthiness: 0 is a real choice ("fully theoretical")
            // and must survive the filter below.
            'practice_pct' => isset($data['practice_pct']) ? (int) $data['practice_pct'] : null,
            'use_passage' => $usePassage,
            'passage_text' => $passageText,
            'passage_count' => $passageCount,
            // Default ON; only stored as false when the teacher turned it off.
            'use_curriculum' => array_key_exists('use_curriculum', $data) ? (bool) $data['use_curriculum'] : true,
            'reference_set_ids' => array_values(array_map('intval', $data['reference_set_ids'] ?? [])),
            'sector' => $data['sector'] ?? null,
        ], fn ($v) => $v !== null && $v !== []);

        $user = $request->user();

        $cost = Credits::cost(max(
            (int) config('credits.min_cost', 1),
            $total * (int) config('credits.cost_per_question', 1),
        ), $user);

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
            // A zero cost never trips this: a balance cannot be below zero, so
            // the free period runs every variant without a special case.
            if ($user->credits < $cost) {
                break;
            }

            $set = DB::transaction(function () use ($user, $data, $documentIds, $cost, $groupId, $v, $counts, $blueprint) {
                $set = $user->questionSets()->create([
                    'title' => $data['title'],
                    'purpose' => $data['purpose'] ?? QuestionSet::PURPOSE_EXAM,
                    'subject' => $data['subject'] ?? null,
                    'grade' => $data['grade'] ?? null,
                    // An exam brings its own format, so no school curriculum rides along.
                    'curriculum' => empty($data['exam']) ? ($data['curriculum'] ?? null) : null,
                    'exam' => $data['exam'] ?? null,
                    'assessment_type' => $data['assessment_type'] ?? null,
                    'difficulty' => $data['difficulty'] ?? null,
                    'blueprint' => $blueprint,
                    'language' => $data['language'], // requested (may be "auto"); the job resolves it
                    'instructions' => $data['instructions'] ?? null,
                    'group_id' => $groupId,
                    'variant_number' => $v,
                    'num_mcq' => $counts['mcq'] ?? 0,
                    'num_open' => $counts['open'] ?? 0,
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

        // A retry costs what the first try did — nothing for a founding teacher.
        $cost = $user->founding_member_no ? 0 : (int) $set->credits_spent;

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
     * Refine a finished exam with AI from one instruction in the teacher's own
     * words ("make question 3 harder", "translate to Russian").
     *
     * The questions stay untouched until the model returns a valid replacement,
     * and the set remembers them for one step so the teacher can undo a rewrite
     * they dislike. Cost matches generating the same number of questions.
     */
    public function refine(Request $request, int $id, RefineIntent $intentReader): JsonResponse
    {
        $user = $request->user();
        $set = $user->questionSets()->with('questions')->findOrFail($id);

        $data = $request->validate([
            'instruction' => ['required', 'string', 'max:2000'],
            // Only make new variants if that is what the instruction asks; an
            // edit is then answered {kind: "edit"} and nothing happens, so the
            // page can ask "replace the questions?" before sending it again.
            'only_variants' => ['nullable', 'boolean'],
        ]);

        // A set already being worked on is the common case here — a second click,
        // or a refine asked for while the first is still running. Say so, rather
        // than the generic "not finished", which reads as an error.
        if ($set->status === QuestionSet::STATUS_PROCESSING) {
            return response()->json(['message' => 'This exam is already being worked on.'], 409);
        }

        if ($set->status !== QuestionSet::STATUS_COMPLETED) {
            return response()->json(['message' => 'Only a finished exam can be refined.'], 422);
        }

        $questions = $set->questions;

        if ($questions->isEmpty()) {
            return response()->json(['message' => 'This exam has no questions to refine.'], 422);
        }

        // "создай второй вариант", "2-ci variant", "another version": new
        // variants beside this test, which itself stays exactly as it is.
        $intent = $intentReader->classify($data['instruction']);
        if ($intent['kind'] === 'new_variants') {
            return $this->makeVariants($user, $set, $intent['count'], $intent['note'] ?: null);
        }
        // "Cavablar altında olmasın": students get the test without answers
        // already – the page says so and offers both files; nothing is rewritten.
        if ($intent['kind'] === 'answers_apart') {
            return response()->json(['kind' => 'answers_apart']);
        }
        if ($request->boolean('only_variants')) {
            return response()->json(['kind' => 'edit']);
        }

        $cost = Credits::cost(max(
            (int) config('credits.min_cost', 1),
            $questions->count() * (int) config('credits.cost_per_question', 1),
        ), $user);

        if ($cost > 0 && $user->credits < $cost) {
            return response()->json([
                'message' => "Not enough credits. Refining needs {$cost} credit(s) but you have {$user->credits}.",
                'needed' => $cost,
                'available' => $user->credits,
            ], 402);
        }

        // completed -> processing atomically, so a double-click cannot charge
        // twice or run two rewrites over each other.
        $snapshot = $questions->map(fn (Question $q) => [
            'type' => $q->type,
            'position' => $q->position,
            'prompt' => $q->prompt,
            'passage' => $q->passage,
            'figure' => $q->figure,
            'options' => $q->options,
            'option_figures' => $q->option_figures,
            'answer' => $q->answer,
            'answer_figure' => $q->answer_figure,
            'explanation' => $q->explanation,
            'meta' => $q->meta,
            'points' => $q->points,
        ])->values()->all();

        $started = DB::transaction(function () use ($set, $user, $cost, $data, $snapshot) {
            $claimed = QuestionSet::whereKey($set->id)
                ->where('status', QuestionSet::STATUS_COMPLETED)
                ->update([
                    'status' => QuestionSet::STATUS_PROCESSING,
                    'error_message' => null,
                    'previous_questions' => json_encode($snapshot),
                    'refine_instruction' => $data['instruction'],
                ]);

            if (! $claimed) {
                return false;
            }

            if ($cost > 0) {
                $user->spendCredits($cost, 'Refining "'.$set->title.'"');
            }

            return true;
        });

        if (! $started) {
            return response()->json(['message' => 'This exam is already being worked on.'], 409);
        }

        RefineExamJob::dispatch($set->id, $data['instruction'], $cost);

        return response()->json($set->fresh()->load('questions'));
    }

    /** Marks the variant brief in a new variant's instructions, so a variant of a variant does not repeat it. */
    private const VARIANT_BRIEF = 'PARALLEL VARIANT:';

    /**
     * One or more new parallel variants of a finished test ("+ Yeni variant").
     * The test itself is not touched.
     */
    public function variant(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'count' => ['nullable', 'integer', 'min:1', 'max:'.(ExamRequestInterpreter::MAX_VARIANTS - 1)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $set = $request->user()->questionSets()->with('questions')->findOrFail($id);

        return $this->makeVariants($request->user(), $set, (int) ($data['count'] ?? 1), $data['note'] ?? null);
    }

    /**
     * New sets in the test's group, each a parallel variant: the same mix of
     * types (as the test is now, after any edits), blueprint, language and
     * materials, generated with every finished variant of the group as the
     * reference to differ from – the same skills and difficulty, different
     * numbers, contexts and wording. Charged like a normal generation, per
     * variant, as far as the credits go.
     */
    private function makeVariants(User $user, QuestionSet $set, int $count, ?string $note): JsonResponse
    {
        if ($set->status === QuestionSet::STATUS_PROCESSING) {
            return response()->json(['message' => 'This exam is already being worked on.'], 409);
        }
        if ($set->status !== QuestionSet::STATUS_COMPLETED || $set->questions->isEmpty()) {
            return response()->json(['message' => 'Only a finished exam can have new variants.'], 422);
        }

        $groupId = $set->group_id;
        if (! $groupId) {
            // Only the grouping is set: the test's questions and content stay as they are.
            $groupId = (string) Str::uuid();
            QuestionSet::whereKey($set->id)->toBase()->update(['group_id' => $groupId, 'variant_number' => 1]);
            $set->group_id = $groupId;
            $set->variant_number = 1;
        }

        $siblings = $user->questionSets()->where('group_id', $groupId)->get(['id', 'variant_number', 'status']);
        $room = ExamRequestInterpreter::MAX_VARIANTS - $siblings->count();
        if ($room < 1) {
            return response()->json(['message' => 'This exam already has '.ExamRequestInterpreter::MAX_VARIANTS.' variants.'], 422);
        }
        $count = max(1, min($count, $room));

        $produced = array_count_values($set->questions->pluck('type')->all());
        $counts = [];
        foreach (Question::TYPES as $type) {
            if (($produced[$type] ?? 0) > 0) {
                $counts[$type] = $produced[$type];
            }
        }
        $total = array_sum($counts);

        $cost = Credits::cost(max(
            (int) config('credits.min_cost', 1),
            $total * (int) config('credits.cost_per_question', 1),
        ), $user);

        if ($user->credits < $cost) {
            return response()->json([
                'message' => "Not enough credits. A new variant needs {$cost} credit(s) but you have {$user->credits}.",
                'needed' => $cost,
                'available' => $user->credits,
            ], 402);
        }

        $blueprint = $set->blueprint ?? [];
        $references = $siblings->where('status', QuestionSet::STATUS_COMPLETED)->sortByDesc('variant_number')->pluck('id')
            ->concat($blueprint['reference_set_ids'] ?? [])
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        $blueprint = array_merge(Arr::except($blueprint, ['counts_source', 'requested_counts']), [
            'counts' => $counts,
            'reference_set_ids' => $references,
            'parallel_variant' => true,
        ]);

        $own = trim(Str::before((string) $set->instructions, self::VARIANT_BRIEF));
        $instructions = trim(implode("\n\n", array_filter([
            $own,
            self::VARIANT_BRIEF.' this test is one more variant of the reference exam(s) attached – the same test for other '
                .'students. Keep the same skills, sub-topics, kinds and mix of questions and the same difficulty, but use different '
                .'numbers, contexts, examples and wording: no question may repeat, translate or lightly reword one of theirs.',
            $note ? "Teacher's wish for this variant: {$note}" : null,
        ])));

        $next = (int) max(1, $siblings->max('variant_number') ?? 1);
        $documentIds = $set->documents()->pluck('documents.id')->all();
        $variants = [];

        for ($i = 1; $i <= $count; $i++) {
            if ($user->credits < $cost) {
                break;
            }
            $number = $next + $i;

            $variant = DB::transaction(function () use ($user, $set, $groupId, $number, $blueprint, $instructions, $counts, $cost, $documentIds) {
                $variant = $user->questionSets()->create([
                    'title' => $set->title,
                    'purpose' => $set->purpose ?? QuestionSet::PURPOSE_EXAM,
                    'subject' => $set->subject,
                    'grade' => $set->grade,
                    'curriculum' => $set->curriculum,
                    'exam' => $set->exam,
                    'assessment_type' => $set->assessment_type,
                    'difficulty' => $set->difficulty,
                    'blueprint' => $blueprint,
                    'language' => $set->language,
                    'instructions' => $instructions,
                    'group_id' => $groupId,
                    'variant_number' => $number,
                    'num_mcq' => $counts['mcq'] ?? 0,
                    'num_open' => $counts['open'] ?? 0,
                    'status' => QuestionSet::STATUS_PROCESSING,
                    'credits_spent' => $cost,
                ]);
                $variant->documents()->attach($documentIds);
                $user->spendCredits($cost, 'Generating "'.$set->title.'" – variant '.$number);

                return $variant;
            });

            GenerateExamJob::dispatch($variant->id, (string) $set->language);
            $variants[] = $variant;
        }

        return response()->json(['group_id' => $groupId, 'variants' => $variants], 201);
    }

    /**
     * Put back the questions as they were before the last AI refine. One step,
     * and the snapshot is spent once used — the button disappears with it.
     */
    public function undoRefine(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->findOrFail($id);

        if ($set->status !== QuestionSet::STATUS_COMPLETED) {
            return response()->json(['message' => 'Wait for the exam to finish before undoing.'], 422);
        }

        $previous = $set->previous_questions;

        if (! is_array($previous) || $previous === []) {
            return response()->json(['message' => 'There is nothing to undo.'], 422);
        }

        DB::transaction(function () use ($set, $previous) {
            $set->questions()->delete();

            foreach (array_values($previous) as $i => $q) {
                $set->questions()->create([
                    'type' => $q['type'],
                    'position' => $i + 1,
                    'prompt' => $q['prompt'] ?? '',
                    'passage' => $q['passage'] ?? null,
                    'figure' => FigureSpec::clean($q['figure'] ?? null),
                    'options' => $q['options'] ?? [],
                    'option_figures' => FigureSpec::cleanList($q['option_figures'] ?? null, count($q['options'] ?? [])),
                    'answer_figure' => FigureSpec::clean($q['answer_figure'] ?? null),
                    'answer' => $q['answer'] ?? '',
                    'explanation' => $q['explanation'] ?? null,
                    // A snapshot from before the fields were retired may still carry them.
                    'meta' => Arr::except($q['meta'] ?? [], ['standard', 'minutes']) ?: null,
                    'points' => (int) ($q['points'] ?? 1),
                ]);
            }

            $set->update([
                'previous_questions' => null,
                'refine_instruction' => null,
                'error_message' => null,
                'num_mcq' => collect($previous)->where('type', 'mcq')->count(),
                'num_open' => collect($previous)->where('type', 'open')->count(),
            ]);
        });

        WarmMathImages::forSet($set);

        return response()->json($set->fresh()->load('questions'));
    }

    /**
     * Save teacher edits: set metadata + the full list of questions.
     *
     * Questions that come back with their id are updated in place; ones
     * without (or with an id seen twice — a duplicated card) are created; the
     * rest are deleted. Keeping ids matters: quiz answers are stored by
     * question id, so replacing every row on save (as this used to) zeroed
     * the score of anyone whose page was loaded before the save.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->findOrFail($id);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'language' => ['sometimes', 'required', 'string', 'max:100'],
            'questions' => ['required', 'array', 'min:1'],
            'questions.*.id' => ['nullable', 'integer'],
            'questions.*.type' => ['required', 'in:'.implode(',', Question::TYPES)],
            'questions.*.prompt' => ['required', 'string'],
            'questions.*.passage' => ['nullable', 'string', 'max:10000'],
            // Shape-checked by FigureSpec below, not here: it drops what it
            // does not know instead of failing the whole save.
            'questions.*.figure' => ['nullable', 'array'],
            'questions.*.option_figures' => ['nullable', 'array', 'max:8'],
            'questions.*.answer_figure' => ['nullable', 'array'],
            // Strings for mcq/true_false/ordering; {l, r} objects for matching.
            'questions.*.options' => ['nullable', 'array'],
            'questions.*.answer' => ['nullable', 'string'],
            'questions.*.explanation' => ['nullable', 'string'],
            'questions.*.meta' => ['nullable', 'array'],
            'questions.*.meta.bloom' => ['nullable', 'in:remember,understand,apply,analyze,evaluate,create'],
            'questions.*.meta.difficulty' => ['nullable', 'in:easy,medium,hard,olympiad'],
            'questions.*.meta.skill' => ['nullable', 'string', 'max:100'],
            'questions.*.meta.accept' => ['nullable', 'array'],
            'questions.*.meta.accept.*' => ['string', 'max:500'],
            // The answer check's marks (AnswerChecker), kept through saves.
            'questions.*.meta.verified' => ['nullable', 'in:calc,matrix,music,run,stats'],
            'questions.*.meta.stats_wrong' => ['nullable', 'boolean'],
            // A fill-in answered by writing notes (on the stave, the piano or the guitar the question shows).
            'questions.*.meta.music_input' => ['nullable', 'in:stave,piano,guitar'],
            // An open question written into the parts of its Venn figure, and its model answer part by part.
            'questions.*.meta.venn_input' => ['nullable', 'boolean'],
            'questions.*.meta.venn_key' => ['nullable', 'array'],
            // A matching question on a library diagram: students place the parts' names on its numbers.
            'questions.*.meta.diagram_match' => ['nullable', 'boolean'],
            'questions.*.meta.key_fixed' => ['nullable', 'boolean'],
            'questions.*.meta.check_key' => ['nullable', 'boolean'],
            'questions.*.meta.key_suggestion' => ['nullable', 'string', 'max:300'],
            'questions.*.meta.ambiguous' => ['nullable', 'array', 'max:8'],
            'questions.*.meta.ambiguous.*' => ['string', 'max:2'],
            'questions.*.points' => ['nullable', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($set, $data) {
            $set->fill(array_filter([
                'title' => $data['title'] ?? null,
                'language' => $data['language'] ?? null,
            ], fn ($v) => ! is_null($v)));

            $mcq = 0;
            $open = 0;

            $existing = $set->questions()->get()->keyBy('id');
            $kept = [];

            foreach ($data['questions'] as $i => $q) {
                $type = $q['type'];
                $type === 'mcq' && $mcq++;
                $type === 'open' && $open++;

                $options = array_values($q['options'] ?? []);
                $optionFigures = null;
                if ($type === 'matching') {
                    // Keep only well-formed pairs.
                    $options = array_values(array_filter(array_map(
                        fn ($p) => is_array($p) && trim((string) ($p['l'] ?? '')) !== '' && trim((string) ($p['r'] ?? '')) !== ''
                            ? ['l' => (string) $p['l'], 'r' => (string) $p['r']]
                            : null,
                        $options,
                    )));
                } elseif (in_array($type, ['open', 'fill_blank'], true)) {
                    $options = [];
                } else {
                    // Options and their figures travel together: an empty
                    // option is dropped with its figure, so they stay aligned.
                    $figures = array_values((array) ($q['option_figures'] ?? []));
                    $keptOptions = [];
                    $keptFigures = [];
                    foreach ($options as $oi => $o) {
                        if (is_string($o) && $o !== '') {
                            $keptOptions[] = $o;
                            $keptFigures[] = $figures[$oi] ?? null;
                        }
                    }
                    $options = $keptOptions;
                    $optionFigures = in_array($type, ['mcq', 'true_false'], true) ? FigureSpec::cleanList($keptFigures, count($options)) : null;
                }

                // "standard" and "minutes" were retired (2026-10-06); an older
                // client may still send them, so they are dropped here.
                $meta = array_filter(
                    Arr::except($q['meta'] ?? [], ['standard', 'minutes']),
                    fn ($v) => $v !== null && $v !== '' && $v !== [],
                );

                // A key the answer check flagged is settled once the teacher
                // changes that answer (confirming it drops the flag in the editor).
                $was = isset($q['id']) ? $existing->get((int) $q['id']) : null;
                if ($was && ! empty($meta['check_key']) && (in_array($type, ['matching', 'ordering'], true)
                    ? $was->options != $options
                    : $was->answer !== ($q['answer'] ?? ''))) {
                    unset($meta['check_key'], $meta['key_suggestion']);
                }
                // Several right options: settled once the teacher changes the options.
                if ($was && ! empty($meta['ambiguous']) && $was->options != $options) {
                    unset($meta['ambiguous']);
                }

                // Notes as the answer: only for a fill-in whose figure is music; the key in its standard spelling.
                $figure = FigureSpec::clean($q['figure'] ?? null);
                $answer = $q['answer'] ?? '';
                if (isset($meta['music_input'])) {
                    if ($type !== 'fill_blank' || ($figure['kind'] ?? null) !== 'music') {
                        unset($meta['music_input']);
                    } else {
                        $answer = MusicMath::canonicalAnswer($meta['music_input'], $answer) ?? $answer;
                        unset($meta['accept']);
                    }
                }

                // Written into a Venn diagram's parts: only an open question on a Venn figure; the model
                // answer is worded from its parts (what the AI grader and the answer sheet read).
                if (! empty($meta['venn_input']) && $type === 'open' && ($figure['kind'] ?? null) === 'venn') {
                    $meta['venn_input'] = true;
                    $meta['venn_key'] = VennMath::parse($meta['venn_key'] ?? [], $figure);
                    if ($meta['venn_key'] === []) {
                        unset($meta['venn_key']);
                    } else {
                        $answer = VennMath::text($figure, $meta['venn_key'], str_contains(strtolower((string) $set->language), 'rus') ? 'ru' : 'az', true);
                    }
                } else {
                    unset($meta['venn_input'], $meta['venn_key']);
                }

                // Names placed on a diagram's numbers: the pairs always come from the figure itself
                // (number → the part's name), so they can never disagree with what students see.
                $diagramPairs = ! empty($meta['diagram_match']) && $type === 'matching'
                    ? Diagrams::pairs($figure, str_contains(strtolower((string) $set->language), 'rus') ? 'ru' : (str_contains(strtolower((string) $set->language), 'engl') ? 'en' : 'az'))
                    : [];
                if ($diagramPairs !== []) {
                    $meta['diagram_match'] = true;
                    $options = $diagramPairs;
                } else {
                    unset($meta['diagram_match']);
                }

                $attributes = [
                    'type' => $type,
                    'position' => $i + 1,
                    'prompt' => $q['prompt'],
                    'passage' => isset($q['passage']) && trim((string) $q['passage']) !== '' ? $q['passage'] : null,
                    'figure' => $figure,
                    'options' => $options,
                    'option_figures' => $optionFigures,
                    'answer' => $answer,
                    'answer_figure' => FigureSpec::clean($q['answer_figure'] ?? null),
                    'explanation' => $q['explanation'] ?? null,
                    'meta' => $meta !== [] ? $meta : null,
                    'points' => $q['points'] ?? 1,
                ];

                $id = isset($q['id']) ? (int) $q['id'] : null;
                if ($id !== null && $existing->has($id) && ! isset($kept[$id])) {
                    $existing[$id]->update($attributes);
                    $kept[$id] = true;
                } else {
                    $kept[$set->questions()->create($attributes)->id] = true;
                }
            }

            $set->questions()->whereNotIn('id', array_keys($kept))->delete();

            $set->num_mcq = $mcq;
            $set->num_open = $open;
            $set->save();
        });

        WarmMathImages::forSet($set);

        return response()->json($set->load('questions'));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->findOrFail($id);

        $set->delete(); // cascades questions + pivot links; library resources are kept

        return response()->json(['message' => 'Deleted.']);
    }

    /** A title cut at the last whole word within 120 characters, "…" when cut. */
    public static function shortTitle(string $title, int $max = 120): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        if (mb_strlen($t) <= $max) {
            return $t;
        }
        $cut = mb_substr($t, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        $cut = $space !== false && $space > $max * 0.6 ? mb_substr($cut, 0, $space) : $cut;

        return (preg_replace('/[\s,;:(–-]+$/u', '', $cut) ?? $cut).'…';
    }
}
