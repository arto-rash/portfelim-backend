<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AnswerSheet;
use App\Models\Quiz;
use App\Services\PaperExams;
use App\Support\QuestionGrading;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Paper exams for the teacher: make one, print its sheets, read them back (PaperExams). */
class PaperController extends Controller
{
    public function __construct(private PaperExams $paper) {}

    public function store(Request $request, string $group): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'names' => ['nullable', 'array', 'max:300'],
            'names.*' => ['nullable', 'string', 'max:120'],
            'count' => ['nullable', 'integer', 'min:1', 'max:300'],
        ]);
        $set = $request->user()->questionSets()->where('group_id', $group)->firstOrFail();
        abort_if(empty($data['names']) && empty($data['count']), 422, 'Names or a count are needed.');

        $quiz = $this->paper->create($request->user(), $group, $data['title'] ?? $set->title, $data['names'] ?? [], (int) ($data['count'] ?? 0));

        return response()->json($this->summary($quiz), 201);
    }

    /** The exam, its sheets (read or not) and every variant's layout — all the reader needs. */
    public function show(Request $request, int $id): JsonResponse
    {
        $quiz = $this->mine($request, $id);

        return response()->json([...$this->summary($quiz), 'layouts' => $this->paper->layouts($quiz)]);
    }

    public function sheets(Request $request, int $id): Response
    {
        $quiz = $this->mine($request, $id);
        $name = (Str::slug($quiz->title) ?: 'exam').'-'.Str::slug(trans('quiz.paper.sheets_file')).'.pdf';

        return response($this->paper->pdf($quiz), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /** One page of a sheet, read by the phone. */
    public function scan(Request $request, int $id): JsonResponse
    {
        $quiz = $this->mine($request, $id);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:12'],
            'page' => ['required', 'integer', 'min:1', 'max:4'],
            'read' => ['present', 'array'],
            'read.*' => ['array'],
            'image' => ['nullable', 'string', 'max:3000000'],
            'name' => ['nullable', 'string', 'max:120'],
        ]);
        $sheet = $quiz->sheets()->where('code', strtoupper($data['code']))->first();
        abort_if($sheet === null, 404, trans('quiz.paper.unknown_sheet'));

        $jpeg = null;
        if (! empty($data['image'])) {
            $jpeg = base64_decode((string) preg_replace('#^data:image/jpeg;base64,#', '', $data['image']), true);
            abort_unless($jpeg !== false && str_starts_with($jpeg, "\xFF\xD8"), 422, 'The photo must be a JPEG.');
        }

        $sub = $this->paper->record($sheet, (int) $data['page'], $data['read'], $jpeg, $data['name'] ?? null);
        $sub->load('questionSet.questions');

        return response()->json([
            'submission_id' => $sub->id,
            'student_name' => $sub->student_name,
            ...$sub->totals(),
            'correct' => $sub->questionSet->questions->mapWithKeys(fn ($q) => [$q->id => QuestionGrading::isAutoGraded($q) ? QuestionGrading::isCorrect($q, ($sub->answers ?? [])[$q->id] ?? null) : null]),
        ]);
    }

    /** The straightened photo a page was read from. */
    public function image(Request $request, int $id, int $submission, int $page): StreamedResponse
    {
        $quiz = $this->mine($request, $id);
        $sub = $quiz->submissions()->findOrFail($submission);
        $path = $sub->scan_read['images'][(string) $page] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    private function mine(Request $request, int $id): Quiz
    {
        return $request->user()->quizzes()->where('paper', true)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function summary(Quiz $quiz): array
    {
        $sheets = $quiz->sheets()->with('submission.questionSet.questions')->orderBy('number')->get()->map(fn (AnswerSheet $s) => [
            'id' => $s->id,
            'code' => $s->code,
            'number' => $s->number,
            'student_name' => $s->submission?->student_name ?? $s->student_name,
            'question_set_id' => $s->question_set_id,
            'read' => $s->submission !== null,
            'pages_read' => array_keys($s->submission?->scan_read['pages'] ?? []),
            'submission_id' => $s->submission?->id,
            ...($s->submission ? $s->submission->totals() : []),
        ]);

        return ['id' => $quiz->id, 'title' => $quiz->title, 'group_id' => $quiz->group_id, 'created_at' => $quiz->created_at, 'sheets' => $sheets];
    }
}
