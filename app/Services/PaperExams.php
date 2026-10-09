<?php

namespace App\Services;

use App\Models\AnswerSheet;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use App\Support\ExamLabels;
use App\Support\QuestionGrading;
use App\Support\SheetLayout;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Paper exams: printed answer sheets, read back by a phone (the reader is in
 * the browser, frontend lib/omr) and graded like an online attempt. A paper
 * exam is a quiz marked `paper` — closed to online students — so its results,
 * analysis and Excel are the ones every quiz has.
 */
class PaperExams
{
    /** How long the photo of a read sheet is kept, for disputes. */
    public const KEEP_SCANS_DAYS = 90;

    /**
     * A paper exam for a test: a sheet per name given (variants taking turns,
     * so neighbours differ), or `count` sheets with no name.
     *
     * @param  list<string>  $names
     */
    public function create(User $teacher, string $group, string $title, array $names, int $count): Quiz
    {
        $variants = $teacher->questionSets()->where('group_id', $group)->where('status', 'completed')->orderBy('variant_number')->get();
        abort_if($variants->isEmpty(), 404);
        $names = array_values(array_filter(array_map(fn ($n) => trim((string) $n), $names), fn ($n) => $n !== ''));
        $total = $names !== [] ? count($names) : $count;

        return DB::transaction(function () use ($teacher, $group, $title, $names, $total, $variants) {
            $quiz = Quiz::create([
                'user_id' => $teacher->id,
                'group_id' => $group,
                'title' => $title,
                'kind' => $variants->first()->purpose ?? Quiz::KIND_EXAM,
                'code' => strtoupper(Str::random(6)),
                'is_open' => false,
                'password_required' => false,
                'paper' => true,
                'show_results' => false,
            ]);
            for ($i = 0; $i < $total; $i++) {
                AnswerSheet::create([
                    'quiz_id' => $quiz->id,
                    'question_set_id' => $variants[$i % $variants->count()]->id,
                    'code' => AnswerSheet::newCode(),
                    'number' => $i + 1,
                    'student_name' => $names[$i] ?? null,
                ]);
            }

            return $quiz;
        });
    }

    /**
     * Every variant's sheet layout, by variant id (the reader's map of each sheet).
     *
     * @return array<int, array<string, mixed>>
     */
    public function layouts(Quiz $quiz): array
    {
        return $this->variants($quiz)->mapWithKeys(fn (QuestionSet $s) => [$s->id => SheetLayout::layout($s) + ['variant_number' => $s->variant_number]])->all();
    }

    /** The sheets, ready to print. */
    public function pdf(Quiz $quiz): string
    {
        $variants = $this->variants($quiz);
        $first = $variants->first();
        $sheets = $quiz->sheets()->orderBy('number')->get();

        return Pdf::loadView('pdf.answer-sheet', [
            'sheets' => $sheets,
            'layouts' => $variants->mapWithKeys(fn ($s) => [$s->id => SheetLayout::layout($s)])->all(),
            'variants' => $variants->mapWithKeys(fn ($s) => [$s->id => $s->variant_number])->all(),
            'title' => $quiz->title,
            't' => ExamLabels::for($first),
            'qr' => fn (AnswerSheet $sheet, int $page) => $this->qr($sheet->qrText($page)),
        ])->setPaper('a4')->setOption('isRemoteEnabled', false)->output();
    }

    /**
     * One page of a sheet as the phone read it: what was marked in each field
     * of each question, the straightened photo, and the name if the teacher
     * typed one. Pages of a sheet add up; reading a page again replaces it.
     *
     * @param  array<string, array<string, int|string|null>>  $read  question id => field key => value
     */
    public function record(AnswerSheet $sheet, int $page, array $read, ?string $jpeg, ?string $name): QuizSubmission
    {
        $set = $sheet->questionSet()->with('questions')->firstOrFail();
        $layout = SheetLayout::layout($set);
        abort_unless($page >= 1 && $page <= $layout['pages'], 422);

        $submission = $sheet->submission ?? new QuizSubmission([
            'quiz_id' => $sheet->quiz_id,
            'question_set_id' => $set->id,
            'answer_sheet_id' => $sheet->id,
            'token' => (string) Str::uuid(),
        ]);

        $state = $submission->scan_read ?? ['pages' => [], 'images' => []];
        // Only this page's questions come from this page.
        $onPage = collect($layout['blocks'])->where('page', $page)->pluck('qid')->all();
        $state['pages'][(string) $page] = array_intersect_key($read, array_flip(array_map('strval', $onPage)));
        if ($jpeg !== null) {
            $path = "scans/{$sheet->quiz_id}/{$sheet->code}-{$page}.jpg";
            Storage::disk('local')->put($path, $jpeg);
            $state['images'][(string) $page] = $path;
        }

        $merged = [];
        foreach ($state['pages'] as $values) {
            $merged += $values;
        }
        $answers = [];
        $score = 0.0;
        $max = 0;
        $blocks = collect($layout['blocks'])->keyBy('qid');
        foreach ($set->questions as $q) {
            $block = $blocks->get($q->id);
            if ($block !== null && isset($merged[(string) $q->id])) {
                $answer = SheetLayout::answerFor($q, $block, $merged[(string) $q->id]);
                if ($answer !== null) {
                    $answers[$q->id] = $answer;
                }
            }
            if (QuestionGrading::isAutoGraded($q)) {
                $max += $q->points;
                $score += QuestionGrading::score($q, $answers[$q->id] ?? null);
            }
        }

        $submission->fill([
            'student_name' => trim((string) $name) ?: ($sheet->student_name ?? $submission->student_name ?? '№ '.$sheet->number),
            'answers' => $answers,
            'score' => round($score, 2),
            'max_score' => $max,
            'scan_read' => $state,
            'submitted_at' => now(),
        ])->save();

        return $submission;
    }

    /** @return Collection<int, QuestionSet> */
    private function variants(Quiz $quiz): Collection
    {
        return QuestionSet::where('group_id', $quiz->group_id)->where('user_id', $quiz->user_id)->where('status', 'completed')->with('questions')->orderBy('variant_number')->get();
    }

    private function qr(string $text): string
    {
        return (new QRCode(new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'eccLevel' => EccLevel::M,
            'scale' => 8,
            'addQuietzone' => false,
            'outputBase64' => true,
        ])))->render($text);
    }
}
