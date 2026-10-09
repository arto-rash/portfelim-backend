<?php

namespace App\Services;

use App\Models\PhotoCheck;
use App\Models\PhotoPaper;
use App\Models\QuestionSet;
use App\Models\Quiz;
use App\Models\QuizSubmission;
use App\Models\User;
use App\Support\QuestionGrading;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Photo check: papers in, grades out. Keeps a Jabish test's papers in that
 * test's results (a quiz marked `photo`, one per test), so its analysis and
 * Excel include them like online attempts.
 */
class PhotoChecks
{
    /** How long a paper's photos are kept, for the teacher to look back at. */
    public const KEEP_DAYS = 90;

    /** Longest side a page is kept and read at: sharp enough for handwriting, light on tokens. */
    private const MAX_SIDE = 2000;

    public function start(User $teacher, ?QuestionSet $set, ?string $title): PhotoCheck
    {
        return PhotoCheck::create([
            'user_id' => $teacher->id,
            'question_set_id' => $set?->id,
            'quiz_id' => $set ? $this->quizFor($teacher, $set)->id : null,
            'title' => $set?->title ?? (trim((string) $title) ?: '—'),
        ]);
    }

    /**
     * A new paper from its pages (stored, shrunk to a sensible size), waiting
     * to be read.
     *
     * @param  list<UploadedFile>  $pages
     */
    public function add(PhotoCheck $check, array $pages, ?string $name): PhotoPaper
    {
        $paper = $check->papers()->create(['student_name' => trim((string) $name) ?: null, 'images' => [], 'status' => PhotoPaper::READING]);
        $paths = [];
        foreach (array_values($pages) as $i => $file) {
            $path = "photo-checks/{$check->id}/{$paper->id}-".($i + 1).'.jpg';
            Storage::disk('local')->put($path, $this->jpeg((string) file_get_contents($file->getRealPath())));
            $paths[] = $path;
        }
        $paper->update(['images' => $paths]);

        return $paper;
    }

    /** The pages of a paper, as JPEG bytes. @return list<string> */
    public function pages(PhotoPaper $paper): array
    {
        return array_map(fn ($p) => (string) Storage::disk('local')->get($p), $paper->images ?? []);
    }

    /**
     * After a reading or a teacher's correction: the paper's totals, and its
     * place in the test's results.
     */
    public function settle(PhotoPaper $paper): void
    {
        $items = $paper->items ?? [];
        $paper->score = round(array_sum(array_column($items, 'earned')), 2);
        $paper->max_score = round(array_sum(array_column($items, 'max')), 2);
        $paper->save();

        $check = $paper->check;
        $set = $check->questionSet()->with('questions')->first();
        if (! $set || ! $check->quiz_id || $paper->status !== PhotoPaper::READY) {
            return;
        }

        $answers = [];
        $grades = [];
        foreach ($items as $item) {
            if (! isset($item['qid'])) {
                continue;
            }
            if (array_key_exists('answer', $item) && $item['answer'] !== null && $item['answer'] !== '' && $item['answer'] !== []) {
                $answers[$item['qid']] = $item['answer'];
            }
            if ($item['type'] === 'open') {
                $grades[$item['qid']] = (float) $item['earned'];
            }
        }
        $auto = 0.0;
        foreach ($set->questions as $q) {
            if (QuestionGrading::isAutoGraded($q)) {
                $auto += QuestionGrading::score($q, $answers[$q->id] ?? null);
            }
        }

        $submission = $paper->submission ?? new QuizSubmission(['quiz_id' => $check->quiz_id, 'token' => (string) Str::uuid()]);
        $submission->fill([
            'question_set_id' => $set->id,
            'student_name' => $paper->student_name ?: '—',
            'answers' => $answers,
            'grades' => $grades,
            'score' => round($auto, 2),
            'max_score' => QuestionGrading::autoMax($set->questions),
            'submitted_at' => $submission->submitted_at ?? now(),
        ])->save();
        if ($paper->quiz_submission_id !== $submission->id) {
            $paper->update(['quiz_submission_id' => $submission->id]);
        }
    }

    public function forget(PhotoPaper $paper): void
    {
        foreach ($paper->images ?? [] as $path) {
            Storage::disk('local')->delete($path);
        }
        $paper->submission?->delete();
        $paper->delete();
    }

    /** The test's quiz for papers checked by photo (made once per test). */
    private function quizFor(User $teacher, QuestionSet $set): Quiz
    {
        $quiz = Quiz::where('user_id', $teacher->id)->where('group_id', $set->group_id)->where('photo', true)->first();

        return $quiz ?? Quiz::create([
            'user_id' => $teacher->id,
            'group_id' => $set->group_id ?? (string) Str::uuid(),
            'title' => $set->title,
            'kind' => $set->purpose ?? Quiz::KIND_EXAM,
            'code' => strtoupper(Str::random(6)),
            'is_open' => false,
            'password_required' => false,
            'show_results' => false,
            'photo' => true,
        ]);
    }

    /** Any photo as a JPEG no larger than MAX_SIDE (unreadable input is kept as it came). */
    private function jpeg(string $bytes): string
    {
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            return $bytes;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $k = min(1, self::MAX_SIDE / max($w, $h));
        if ($k < 1) {
            $small = imagescale($img, (int) round($w * $k), (int) round($h * $k));
            if ($small !== false) {
                imagedestroy($img);
                $img = $small;
            }
        }
        ob_start();
        imagejpeg($img, null, 85);
        imagedestroy($img);

        return (string) ob_get_clean();
    }
}
