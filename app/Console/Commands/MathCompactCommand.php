<?php

namespace App\Console\Commands;

use App\Support\MathImages;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Re-encodes the formula images already cached as 8-bit greyscale — the
 * pixels stay exactly the same, the files (and every PDF and Word export
 * that embeds them) get smaller. New formulas are saved this way already.
 * Safe to run again: what is already compact is left alone.
 */
class MathCompactCommand extends Command
{
    protected $signature = 'math:compact {--dry-run : Only report what would be saved}';

    protected $description = 'Shrink the cached formula images losslessly (8-bit greyscale)';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $files = array_filter($disk->allFiles('math-cache'), fn (string $p) => str_ends_with($p, '.png'));
        [$done, $before, $after] = [0, 0, 0];

        foreach ($files as $path) {
            $png = (string) $disk->get($path);
            $small = MathImages::compact($png);
            if ($small === null) {
                continue;
            }
            $done++;
            $before += strlen($png);
            $after += strlen($small);
            if (! $this->option('dry-run')) {
                $disk->put($path, $small);
            }
        }

        $this->info(sprintf(
            '%d of %d images %s: %d KB → %d KB.',
            $done, count($files), $this->option('dry-run') ? 'would shrink' : 'shrunk', intdiv($before, 1024), intdiv($after, 1024),
        ));

        return self::SUCCESS;
    }
}
