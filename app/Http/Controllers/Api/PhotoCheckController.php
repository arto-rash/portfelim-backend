<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ReadPaperJob;
use App\Models\PhotoCheck;
use App\Models\PhotoPaper;
use App\Services\PaperReader;
use App\Services\PhotoChecks;
use App\Support\Credits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Photo check for the teacher: start one, add a student's pages, see and correct what was read. */
class PhotoCheckController extends Controller
{
    private const MAX_PAGES = 8;

    public function __construct(private PhotoChecks $checks) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(
            PhotoCheck::where('user_id', $request->user()->id)->withCount('papers')->latest()->limit(100)->get(['id', 'title', 'question_set_id', 'quiz_id', 'created_at']),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'question_set_id' => ['nullable', 'integer'],
            'title' => ['nullable', 'required_without:question_set_id', 'string', 'max:255'],
        ]);
        $set = isset($data['question_set_id']) ? $request->user()->questionSets()->where('status', 'completed')->findOrFail($data['question_set_id']) : null;

        return response()->json($this->summary($this->checks->start($request->user(), $set, $data['title'] ?? null)), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->summary($this->mine($request, $id)));
    }

    /** One student's pages: stored, then read in the background (poll show()). */
    public function addPaper(Request $request, int $id): JsonResponse
    {
        $check = $this->mine($request, $id);
        $data = $request->validate([
            'pages' => ['required', 'array', 'min:1', 'max:'.self::MAX_PAGES],
            'pages.*' => ['file', 'image', 'max:15360'],
            'name' => ['nullable', 'string', 'max:120'],
        ]);
        $cost = Credits::cost((int) config('credits.photo_check_per_page', 2) * count($data['pages']), $request->user());
        abort_if($cost > 0 && $request->user()->credits < $cost, 402, trans('teaching.photo.no_credits', ['n' => $cost]));

        $paper = $this->checks->add($check, $data['pages'], $data['name'] ?? null);
        ReadPaperJob::dispatch($paper->id);

        return response()->json($this->paper($paper->fresh()), 201);
    }

    /**
     * The teacher's corrections: the name, and per question what the student
     * answered (a choice question regrades by the key) or the points.
     */
    public function update(Request $request, int $id, int $paperId): JsonResponse
    {
        $check = $this->mine($request, $id);
        $paper = $check->papers()->findOrFail($paperId);
        $data = $request->validate([
            'student_name' => ['nullable', 'string', 'max:120'],
            'items' => ['nullable', 'array'],
            'items.*.n' => ['required', 'integer'],
            'items.*.student_answer' => ['nullable', 'string', 'max:500'],
            'items.*.earned' => ['nullable', 'numeric', 'min:0'],
        ]);
        if (array_key_exists('student_name', $data)) {
            $paper->student_name = trim((string) $data['student_name']) ?: null;
        }
        if (! empty($data['items']) && $paper->status === PhotoPaper::READY) {
            $questions = $check->questionSet?->questions()->get()->keyBy('id');
            $items = $paper->items ?? [];
            foreach ($data['items'] as $change) {
                foreach ($items as $k => $item) {
                    if ($item['n'] !== (int) $change['n']) {
                        continue;
                    }
                    $q = isset($item['qid']) ? $questions?->get($item['qid']) : null;
                    if (array_key_exists('student_answer', $change) && $change['student_answer'] !== null && $q) {
                        $items[$k] = array_merge($item, ['student_answer' => $change['student_answer']], PaperReader::grade($q, $change['student_answer'], ['earned' => $item['earned'], 'is_correct' => $item['earned'] > 0, 'confidence' => 1]), ['confidence' => 1]);
                    }
                    if (array_key_exists('earned', $change) && $change['earned'] !== null) {
                        $items[$k]['earned'] = round(min((float) $item['max'], (float) $change['earned']), 2);
                        $items[$k]['confidence'] = 1;
                    }
                }
            }
            $paper->items = $items;
        }
        $paper->save();
        $this->checks->settle($paper);

        return response()->json($this->paper($paper->fresh()));
    }

    public function retry(Request $request, int $id, int $paperId): JsonResponse
    {
        $paper = $this->mine($request, $id)->papers()->findOrFail($paperId);
        abort_unless($paper->status === PhotoPaper::FAILED, 422);
        $paper->update(['status' => PhotoPaper::READING, 'error' => null]);
        ReadPaperJob::dispatch($paper->id);

        return response()->json($this->paper($paper));
    }

    public function destroyPaper(Request $request, int $id, int $paperId): JsonResponse
    {
        $this->checks->forget($this->mine($request, $id)->papers()->findOrFail($paperId));

        return response()->json(['message' => 'Deleted.']);
    }

    public function image(Request $request, int $id, int $paperId, int $page): StreamedResponse
    {
        $paper = $this->mine($request, $id)->papers()->findOrFail($paperId);
        $path = ($paper->images ?? [])[$page - 1] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    private function mine(Request $request, int $id): PhotoCheck
    {
        return PhotoCheck::where('user_id', $request->user()->id)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function summary(PhotoCheck $check): array
    {
        return [
            'id' => $check->id,
            'title' => $check->title,
            'question_set_id' => $check->question_set_id,
            'quiz_id' => $check->quiz_id,
            'by_key' => $check->question_set_id !== null,
            'per_page' => Credits::cost((int) config('credits.photo_check_per_page', 2), $check->user),
            'papers' => $check->papers()->latest()->get()->map(fn ($p) => $this->paper($p))->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function paper(PhotoPaper $p): array
    {
        return [
            'id' => $p->id,
            'student_name' => $p->student_name,
            'status' => $p->status,
            'pages' => count($p->images ?? []),
            'items' => $p->items ?? [],
            'score' => $p->score,
            'max_score' => $p->max_score,
            'unsure' => count(array_filter($p->items ?? [], fn ($i) => ($i['confidence'] ?? 1) < 0.7)),
            'error' => $p->status === PhotoPaper::FAILED ? trans('teaching.photo.failed') : null,
            'created_at' => $p->created_at,
        ];
    }
}
