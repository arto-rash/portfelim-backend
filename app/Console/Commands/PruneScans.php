<?php

namespace App\Console\Commands;

use App\Models\QuizSubmission;
use App\Services\PaperExams;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Photos of read answer sheets are kept for disputes, then deleted (the marks read stay). */
class PruneScans extends Command
{
    protected $signature = 'paper:prune-scans';

    protected $description = 'Delete answer-sheet photos older than the keeping period';

    public function handle(): int
    {
        $cutoff = now()->subDays(PaperExams::KEEP_SCANS_DAYS);
        $count = 0;
        QuizSubmission::whereNotNull('answer_sheet_id')->where('updated_at', '<', $cutoff)->whereNotNull('scan_read')->chunkById(200, function ($subs) use (&$count) {
            foreach ($subs as $sub) {
                $state = $sub->scan_read;
                if (empty($state['images'])) {
                    continue;
                }
                foreach ($state['images'] as $path) {
                    Storage::disk('local')->delete($path);
                    $count++;
                }
                $state['images'] = [];
                $sub->forceFill(['scan_read' => $state])->saveQuietly();
            }
        });
        $this->info("Deleted {$count} sheet photos.");

        return self::SUCCESS;
    }
}
