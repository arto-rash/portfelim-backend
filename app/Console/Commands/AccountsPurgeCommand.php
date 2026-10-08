<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountDeletion;
use Illuminate\Console\Command;
use Throwable;

/**
 * Nightly: delete for good the accounts whose deletion grace period has run
 * out (scheduled in bootstrap/app.php). One failure is logged and skipped,
 * never allowed to stop the rest; it is tried again the next night.
 */
class AccountsPurgeCommand extends Command
{
    protected $signature = 'accounts:purge {--dry-run : List the accounts without deleting them}';

    protected $description = 'Delete accounts whose deletion grace period has ended';

    public function handle(): int
    {
        $due = User::whereNotNull('deletion_requested_at')
            ->where('deletion_requested_at', '<=', now()->subDays(AccountDeletion::GRACE_DAYS))
            ->get();

        foreach ($due as $user) {
            if ($this->option('dry-run')) {
                $this->line("would delete #{$user->id} {$user->email}");

                continue;
            }
            try {
                AccountDeletion::purge($user);
                $this->info("deleted #{$user->id}");
            } catch (Throwable $e) {
                report($e);
                $this->error("could not delete #{$user->id}: {$e->getMessage()}");
            }
        }

        $this->info($due->count().' due');

        return self::SUCCESS;
    }
}
