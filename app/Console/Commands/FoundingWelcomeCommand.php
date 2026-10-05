<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FoundingMembers;
use Illuminate\Console\Command;

/**
 * Send the "you are founding teacher #N" mail to every founding teacher who
 * has not had it yet — the ones numbered by `founding:backfill --no-mail`.
 * New founding teachers get it automatically when they publish.
 */
class FoundingWelcomeCommand extends Command
{
    protected $signature = 'founding:welcome {--dry-run : List recipients, send nothing}';

    protected $description = 'Email founding teachers who have not yet received their welcome mail';

    public function handle(): int
    {
        $users = User::whereNotNull('founding_member_no')
            ->whereNull('founding_welcomed_at')
            ->orderBy('founding_member_no')
            ->get();

        foreach ($users as $user) {
            if (! $this->option('dry-run')) {
                FoundingMembers::welcome($user);
            }
            $this->line("#{$user->founding_member_no}  {$user->name} <{$user->email}>".($this->option('dry-run') ? '' : '  (mail queued)'));
        }

        $this->info(($this->option('dry-run') ? 'Would send ' : 'Queued ').$users->count().' welcome mail(s).');

        return self::SUCCESS;
    }
}
