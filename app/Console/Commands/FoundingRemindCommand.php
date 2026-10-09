<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\CompleteProfileReminder;
use App\Services\FoundingMembers;
use Illuminate\Console\Command;

/**
 * Mail teachers who signed up but never published, telling them about the
 * founding offer and how many spots are left. Manual and one-off by design:
 * nobody should get this twice because a schedule fired again.
 */
class FoundingRemindCommand extends Command
{
    protected $signature = 'founding:remind {--dry-run : List recipients, send nothing} {--except= : Comma-separated user ids to leave out (reached another way, or not real)}';

    protected $description = 'Email teachers with an unpublished profile about the founding-teacher offer';

    public function handle(): int
    {
        $left = FoundingMembers::spots()['left'];
        if ($left === 0) {
            $this->warn('No founding spots left — nothing to remind about.');

            return self::SUCCESS;
        }

        $recipients = User::query()
            ->where('role', User::ROLE_TEACHER)
            ->whereNull('founding_member_no')
            ->whereDoesntHave('teacherProfile', fn ($q) => $q->where('is_public', true))
            ->orderBy('id')
            ->get()
            ->filter(fn (User $u) => FoundingMembers::eligible($u))
            ->reject(fn (User $u) => in_array($u->id, array_map('intval', array_filter(explode(',', (string) $this->option('except')))), true));

        foreach ($recipients as $user) {
            if (! $this->option('dry-run')) {
                $user->notify(new CompleteProfileReminder($left));
            }
            $this->line("{$user->name} <{$user->email}>".($this->option('dry-run') ? '' : '  (mail queued)'));
        }

        $this->info(($this->option('dry-run') ? 'Would send ' : 'Queued ').$recipients->count()." reminder(s); {$left} spots left.");

        return self::SUCCESS;
    }
}
