<?php

namespace App\Console\Commands;

use App\Models\PhotoPaper;
use App\Services\PhotoChecks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Photos of checked papers are kept a while for the teacher to look back at, then deleted (the grades stay). */
class PrunePhotoChecks extends Command
{
    protected $signature = 'photo:prune';

    protected $description = 'Delete photo-check page photos older than the keeping period';

    public function handle(): int
    {
        $count = 0;
        PhotoPaper::where('created_at', '<', now()->subDays(PhotoChecks::KEEP_DAYS))->whereNot('images', '[]')->chunkById(200, function ($papers) use (&$count) {
            foreach ($papers as $paper) {
                foreach ($paper->images ?? [] as $path) {
                    Storage::disk('local')->delete($path);
                    $count++;
                }
                $paper->forceFill(['images' => []])->saveQuietly();
            }
        });
        $this->info("Deleted {$count} page photos.");

        return self::SUCCESS;
    }
}
