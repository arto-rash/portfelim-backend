<?php

namespace App\Console\Commands;

use App\Models\TeacherProfile;
use App\Notifications\PhoneMissingReminder;
use App\Services\FoundingMembers;
use Illuminate\Console\Command;

/**
 * Mail teachers whose hidden profile has no phone number (a profile can't be
 * opened without one). Manual and one-off by design: nobody should get this
 * twice because a schedule fired again.
 */
class PhoneReminderCommand extends Command
{
    protected $signature = 'profiles:remind-phone {--dry-run : List recipients, send nothing} {--only= : Comma-separated user ids to send to (and no one else)} {--except= : Comma-separated user ids to leave out} {--call=* : How to address someone, as id=name ("57=Namiq müəllim")}';

    protected $description = 'Email teachers whose hidden profile has no phone number';

    public function handle(): int
    {
        $ids = fn (string $opt) => array_map('intval', array_filter(explode(',', (string) $this->option($opt))));
        $only = $ids('only');
        $except = $ids('except');
        $calls = [];
        foreach ((array) $this->option('call') as $pair) {
            [$id, $name] = array_pad(explode('=', (string) $pair, 2), 2, '');
            if ((int) $id > 0 && trim($name) !== '') {
                $calls[(int) $id] = trim($name);
            }
        }
        $spots = FoundingMembers::spots()['left'];

        $profiles = TeacherProfile::query()
            ->with('user')
            ->where('is_public', false)
            ->get()
            ->filter(fn (TeacherProfile $p) => $p->user !== null && blank($p->phone) && $p->user->deletion_scheduled_at === null)
            ->filter(fn (TeacherProfile $p) => $only === [] || in_array($p->user_id, $only, true))
            ->reject(fn (TeacherProfile $p) => in_array($p->user_id, $except, true))
            ->sortBy('user_id');

        foreach ($profiles as $p) {
            $missing = array_keys($p->publishErrors());
            // Founding spots are for teachers who can still take one.
            $offer = FoundingMembers::eligible($p->user) ? $spots : 0;
            if (! $this->option('dry-run')) {
                $p->user->notify(new PhoneMissingReminder($missing, $offer, $calls[$p->user_id] ?? null));
            }
            $this->line("{$p->user_id} {$p->user->name} <{$p->user->email}> missing: ".implode(',', $missing)
                .($this->option('dry-run') ? '' : '  (mail queued)'));
        }

        $this->info(($this->option('dry-run') ? 'Would send ' : 'Queued ').$profiles->count().' reminder(s).');

        return self::SUCCESS;
    }
}
