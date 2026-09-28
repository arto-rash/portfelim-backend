<?php

namespace App\Console\Commands;

use App\Models\TeacherProfile;
use App\Support\AvatarImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Re-encode avatars stored before uploads were normalised (see AvatarImage).
 *
 * Writes each one to a fresh .jpg path and only then swaps the column and
 * deletes the original, so a failure part-way leaves every profile with a
 * working picture. Safe to run again: an already-small JPEG just gets
 * re-saved.
 */
class NormalizeAvatarsCommand extends Command
{
    protected $signature = 'avatars:normalize {--dry-run : List what would change without writing}';

    protected $description = 'Re-encode stored teacher avatars as small plain JPEGs (drops HDR gain maps and metadata)';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $failed = 0;

        TeacherProfile::whereNotNull('avatar_path')->each(function (TeacherProfile $profile) use ($disk, &$failed) {
            $old = $profile->avatar_path;

            if (! $disk->exists($old)) {
                $this->warn("#{$profile->id} {$profile->slug}: file missing ({$old}), skipped.");

                return;
            }

            try {
                $bytes = AvatarImage::normalize($disk->get($old));
            } catch (Throwable $e) {
                $failed++;
                $this->error("#{$profile->id} {$profile->slug}: {$e->getMessage()}");

                return;
            }

            $before = $disk->size($old);
            $this->line(sprintf('#%d %s: %d KB -> %d KB', $profile->id, $profile->slug, $before / 1024, strlen($bytes) / 1024));

            if ($this->option('dry-run')) {
                return;
            }

            $new = dirname($old).'/'.Str::random(40).'.jpg';
            $disk->put($new, $bytes);
            $profile->forceFill(['avatar_path' => $new])->save();
            $disk->delete($old);
        });

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
