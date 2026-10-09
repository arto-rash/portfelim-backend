<?php

namespace App\Jobs;

use App\Models\PhotoPaper;
use App\Services\PaperReader;
use App\Services\PhotoChecks;
use App\Support\Credits;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Reads and grades one photographed paper in the background. A failed call
 * is tried once more; a shaky reading (a poor photo, many unsure answers) is
 * asked once more of the stronger model. Credits are charged when the
 * reading succeeds, per page.
 */
class ReadPaperJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $paperId) {}

    public function handle(PaperReader $reader, PhotoChecks $checks): void
    {
        $paper = PhotoPaper::with('check.user', 'check.questionSet.questions')->find($this->paperId);
        if (! $paper || $paper->status !== PhotoPaper::READING) {
            return;
        }
        $check = $paper->check;
        $set = $check->questionSet;
        $language = $set?->language ?: 'Azerbaijani';
        $pages = $checks->pages($paper);

        try {
            // A busy or flaky AI service gets one more try before the paper is marked as not read.
            try {
                $result = $reader->read($pages, $set, $language);
            } catch (Throwable) {
                $result = $reader->read($pages, $set, $language);
            }
            if (PaperReader::doubtful($result)) {
                $again = $reader->read($pages, $set, $language, (string) config('services.openrouter.vision_strong_model'));
                if (! PaperReader::doubtful($again) || $again['quality'] === 'good') {
                    $result = $again;
                }
            }
        } catch (Throwable $e) {
            report($e);
            $paper->update(['status' => PhotoPaper::FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return;
        }

        $cost = Credits::cost((int) config('credits.photo_check_per_page', 2) * count($pages), $check->user);
        $paper->update([
            'status' => PhotoPaper::READY,
            'items' => $result['items'],
            'model' => $result['model'],
            'student_name' => $paper->student_name ?: ($result['student_name'] ?: null),
            'credits_spent' => $cost,
            'error' => null,
        ]);
        $check->user?->spendCredits($cost, 'Photo check: '.$check->title);
        $checks->settle($paper);
    }
}
