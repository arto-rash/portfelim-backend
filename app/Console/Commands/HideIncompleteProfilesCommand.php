<?php

namespace App\Console\Commands;

use App\Models\TeacherProfile;
use Illuminate\Console\Command;

/**
 * Take down public profiles that do not meet the publish rules
 * (TeacherProfile::publishErrors). Until 2026-10-05 a refused publish could
 * still leave the profile public; this cleans up what got through. The
 * teacher keeps everything they entered — only the visibility changes.
 */
class HideIncompleteProfilesCommand extends Command
{
    protected $signature = 'profiles:hide-incomplete {--dry-run : List them, change nothing}';

    protected $description = 'Hide public teacher profiles that fail the publish requirements';

    public function handle(): int
    {
        $hidden = 0;

        TeacherProfile::where('is_public', true)
            ->with(['user:id,name,email', 'rates', 'subjectRows', 'gradeRows'])
            ->orderBy('id')
            ->each(function (TeacherProfile $profile) use (&$hidden) {
                $missing = array_keys($profile->publishErrors());
                if ($missing === []) {
                    return;
                }

                $hidden++;
                $this->line(sprintf(
                    '%s  %s <%s>  missing: %s',
                    $profile->slug,
                    $profile->user?->name,
                    $profile->user?->email,
                    implode(', ', $missing),
                ));

                if (! $this->option('dry-run')) {
                    $profile->forceFill(['is_public' => false])->save();
                }
            });

        $this->info(($this->option('dry-run') ? 'Would hide ' : 'Hid ')."{$hidden} profile(s).");

        return self::SUCCESS;
    }
}
