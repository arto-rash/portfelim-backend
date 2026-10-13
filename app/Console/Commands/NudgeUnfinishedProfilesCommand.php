<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\UnfinishedProfileReminder;
use App\Services\FoundingMembers;
use Illuminate\Console\Command;

/**
 * Daily: one email to each teacher who signed up 1–7 days ago and whose
 * profile is still hidden, saying what is left. Never twice to the same
 * teacher (users.profile_nudged_at).
 */
class NudgeUnfinishedProfilesCommand extends Command
{
    protected $signature = 'profiles:nudge-unfinished {--dry-run : List recipients, send nothing}';

    protected $description = 'Email new teachers whose profile is still hidden what is left to open it';

    public function handle(): int
    {
        $spots = FoundingMembers::spots()['left'];
        $users = User::query()
            ->with('teacherProfile')
            ->where('role', User::ROLE_TEACHER)
            ->where('is_admin', false)
            ->whereNull('profile_nudged_at')
            ->whereNull('deactivated_at')
            ->whereBetween('created_at', [now()->subDays(7), now()->subDay()])
            ->orderBy('id')
            ->get()
            ->reject(fn (User $u) => $u->teacherProfile?->is_public);

        foreach ($users as $user) {
            $missing = $user->teacherProfile?->stillMissing() ?? ['subjects', 'grades', 'rates', 'phone'];
            $offer = FoundingMembers::eligible($user) ? $spots : 0;
            if (! $this->option('dry-run')) {
                $user->notify(new UnfinishedProfileReminder($missing, $offer));
                $user->forceFill(['profile_nudged_at' => now()])->saveQuietly();
            }
            $this->line("{$user->id} {$user->name} <{$user->email}> missing: ".implode(',', $missing));
        }

        $this->info(($this->option('dry-run') ? 'Would send ' : 'Queued ').$users->count().' reminder(s).');

        return self::SUCCESS;
    }
}
