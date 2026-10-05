<?php

namespace App\Console\Commands;

use App\Models\TeacherProfile;
use App\Services\FoundingMembers;
use Illuminate\Console\Command;

/**
 * Give founding numbers to teachers who published before the offer existed,
 * in the order their profiles were created, and send each the welcome mail.
 * Already-numbered teachers keep their number, so running it twice is safe.
 */
class FoundingBackfillCommand extends Command
{
    protected $signature = 'founding:backfill
        {--dry-run : List who would get which number, change nothing}
        {--no-mail : Assign numbers without sending the welcome mail}';

    protected $description = 'Assign founding-teacher numbers to profiles that are already public';

    public function handle(): int
    {
        $profiles = TeacherProfile::query()
            ->where('is_public', true)
            ->with('user')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (TeacherProfile $p) => $p->user && FoundingMembers::eligible($p->user));

        $next = FoundingMembers::spots()['taken'];

        foreach ($profiles as $profile) {
            $user = $profile->user;

            if ($this->option('dry-run')) {
                $label = $user->founding_member_no ? "keeps #{$user->founding_member_no}" : '#'.(++$next);
                $this->line("{$label}  {$user->name} <{$user->email}>");

                continue;
            }

            $had = $user->founding_member_no;
            $no = FoundingMembers::claim($user, notify: ! $this->option('no-mail'));
            $this->line(match (true) {
                $had !== null => "keeps #{$had}  {$user->name}",
                $no !== null => "#{$no}  {$user->name} <{$user->email}>".($this->option('no-mail') ? '' : '  (mail queued)'),
                default => "no spot left  {$user->name}",
            });
        }

        $spots = FoundingMembers::spots();
        $this->info("Taken {$spots['taken']}/{$spots['limit']}, {$spots['left']} left.");

        return self::SUCCESS;
    }
}
