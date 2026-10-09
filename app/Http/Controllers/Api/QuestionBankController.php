<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\QuestionSet;
use App\Support\SearchText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The question bank: every question a teacher has made, in any test,
 * searchable and reusable. Reuse copies — a question taken into another test
 * is that test's own, and editing it never changes the test it came from
 * (meta.source_question_id remembers where it came from).
 */
class QuestionBankController extends Controller
{
    private const PER_PAGE = 20;

    /** The teacher's questions, newest first, narrowed by what they search and pick. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'subject' => ['nullable', 'string', 'max:100'],
            'grade' => ['nullable', 'string', 'max:50'],
            'type' => ['nullable', 'in:'.implode(',', Question::TYPES)],
            'skill' => ['nullable', 'string', 'max:200'],
            'figure' => ['nullable', 'boolean'],
            'exclude_set' => ['nullable', 'integer'],
            'set' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        // One test's questions, as they stand in it.
        if (! empty($data['set'])) {
            $questions = $this->mine($request)->where('questions.question_set_id', $data['set'])->reorder('questions.position')->get();
            $questions->each->makeHidden(['search']);

            return response()->json(['data' => $questions, 'current_page' => 1, 'last_page' => 1, 'per_page' => $questions->count(), 'total' => $questions->count()]);
        }

        $query = $this->mine($request)
            ->with('questionSet:id,title,subject,grade,variant_number,group_id,purpose,created_at')
            ->orderByDesc('questions.id');

        foreach (preg_split('/\s+/u', SearchText::fold($data['q'] ?? '')) ?: [] as $word) {
            if ($word !== '') {
                $query->where('questions.search', 'like', '%'.addcslashes($word, '%_\\').'%');
            }
        }
        if (! empty($data['type'])) {
            $query->where('questions.type', $data['type']);
        }
        if (! empty($data['skill'])) {
            $query->where('questions.meta->skill', $data['skill']);
        }
        if (! empty($data['figure'])) {
            $query->whereNotNull('questions.figure');
        }
        // Each question once: copies and repeats of the same text show as the newest one.
        $query->whereIn('questions.id', fn ($q) => $q->selectRaw('max(questions.id)')
            ->from('questions')
            ->join('question_sets', 'question_sets.id', '=', 'questions.question_set_id')
            ->where('question_sets.user_id', $request->user()->id)
            ->where('question_sets.status', 'completed')
            ->groupBy('questions.type', 'questions.search'));
        // Adding to a test: what it already has is left out.
        if (! empty($data['exclude_set'])) {
            $query->where('questions.question_set_id', '!=', $data['exclude_set'])
                ->whereNotIn('questions.search', fn ($q) => $q->select('search')->from('questions')->where('question_set_id', $data['exclude_set'])->whereNotNull('search'));
        }
        foreach (['subject', 'grade'] as $field) {
            if (! empty($data[$field])) {
                $query->whereHas('questionSet', fn (Builder $q) => $q->where($field, $data[$field]));
            }
        }

        $page = $query->paginate(self::PER_PAGE);
        $page->getCollection()->each->makeHidden(['search']);

        return response()->json($page);
    }

    /**
     * The teacher's finished tests to browse the bank by, newest first, each
     * with its subject and how many questions it holds.
     */
    public function tests(Request $request): JsonResponse
    {
        $data = $request->validate(['subject' => ['nullable', 'string', 'max:100'], 'exclude_set' => ['nullable', 'integer']]);
        $sets = $request->user()->questionSets()
            ->where('status', 'completed')
            ->when($data['subject'] ?? null, fn ($q, $s) => $q->where('subject', $s))
            ->when($data['exclude_set'] ?? null, fn ($q, $id) => $q->where('id', '!=', $id))
            ->withCount('questions')
            ->has('questions')
            ->latest()
            ->get(['id', 'title', 'subject', 'grade', 'variant_number', 'group_id', 'created_at']);

        return response()->json($sets);
    }

    /** What the filters can offer: the teacher's subjects, grades and skills. */
    public function facets(Request $request): JsonResponse
    {
        $sets = $request->user()->questionSets()->where('status', 'completed');

        return response()->json([
            'subjects' => (clone $sets)->whereNotNull('subject')->distinct()->orderBy('subject')->pluck('subject'),
            'grades' => (clone $sets)->whereNotNull('grade')->distinct()->orderBy('grade')->pluck('grade'),
            'skills' => $this->mine($request)->get(['questions.meta'])
                ->map(fn ($q) => is_string($q->meta['skill'] ?? null) ? trim($q->meta['skill']) : null)
                ->filter()->countBy()->sortDesc()->keys()->take(80)->values(),
            'total' => $this->mine($request)->distinct()->count(DB::raw("questions.type || '|' || coalesce(questions.search, '')")),
        ]);
    }

    /** Chosen questions copied to the end of one of the teacher's tests. */
    public function addTo(Request $request, int $id): JsonResponse
    {
        $set = $request->user()->questionSets()->findOrFail($id);
        $picked = $this->picked($request);

        DB::transaction(function () use ($set, $picked) {
            $position = (int) $set->questions()->max('position');
            foreach ($picked as $q) {
                $this->copy($q, $set, ++$position);
            }
            $this->recount($set);
        });

        return response()->json($set->fresh()->load('questions'));
    }

    /** A new test made of the chosen questions. */
    public function newSet(Request $request): JsonResponse
    {
        $title = $request->validate(['title' => ['required', 'string', 'max:255']])['title'];
        $picked = $this->picked($request);
        $first = $picked->first()->questionSet;

        $set = DB::transaction(function () use ($request, $title, $picked, $first) {
            $set = QuestionSet::create([
                'user_id' => $request->user()->id,
                'group_id' => (string) Str::uuid(),
                'variant_number' => 1,
                'title' => $title,
                'purpose' => $first->purpose,
                'subject' => $first->subject,
                'grade' => $first->grade,
                'language' => $first->language,
                'num_mcq' => 0,
                'num_open' => 0,
                'status' => 'completed',
                'credits_spent' => 0,
            ]);
            foreach ($picked->values() as $i => $q) {
                $this->copy($q, $set, $i + 1);
            }
            $this->recount($set);

            return $set;
        });

        return response()->json($set->fresh()->load('questions'), 201);
    }

    /** The teacher's questions in finished tests. */
    private function mine(Request $request): Builder
    {
        return Question::query()
            ->select('questions.*')
            ->join('question_sets', 'question_sets.id', '=', 'questions.question_set_id')
            ->where('question_sets.user_id', $request->user()->id)
            ->where('question_sets.status', 'completed');
    }

    /**
     * The questions asked for, the teacher's own only, in the order given.
     *
     * @return Collection<int, Question>
     */
    private function picked(Request $request): Collection
    {
        $ids = $request->validate([
            'question_ids' => ['required', 'array', 'min:1', 'max:100'],
            'question_ids.*' => ['integer'],
        ])['question_ids'];
        $found = $this->mine($request)->with('questionSet')->whereIn('questions.id', $ids)->get()->keyBy('id');
        abort_if($found->isEmpty(), 404);

        return collect($ids)->unique()->map(fn ($id) => $found->get($id))->filter()->values();
    }

    private function copy(Question $q, QuestionSet $into, int $position): Question
    {
        $copy = $q->replicate(['search']);
        $copy->question_set_id = $into->id;
        $copy->position = $position;
        $copy->meta = [...($q->meta ?? []), 'source_question_id' => $q->id];
        $copy->save();

        return $copy;
    }

    private function recount(QuestionSet $set): void
    {
        $types = $set->questions()->pluck('type');
        $set->update(['num_mcq' => $types->filter(fn ($t) => $t !== Question::TYPE_OPEN)->count(), 'num_open' => $types->filter(fn ($t) => $t === Question::TYPE_OPEN)->count()]);
    }
}
