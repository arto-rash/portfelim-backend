<?php

namespace App\Console\Commands;

use App\Models\AnalyticsEvent;
use App\Models\AnalyticsSalt;
use App\Services\Analytics\VisitorHasher;
use Illuminate\Console\Command;

/**
 * Nightly housekeeping for the analytics tables (scheduled in
 * bootstrap/app.php): drops events past the retention window and the salts
 * of every period but the current one — deleting a salt is what makes that
 * period's visitor hashes unlinkable. Idempotent; --dry only reports.
 */
class AnalyticsPruneCommand extends Command
{
    protected $signature = 'analytics:prune {--dry : Report what would be deleted without deleting}';

    protected $description = 'Delete analytics events past the retention window and salts of past periods';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');
        $cutoff = now()->copy()
            ->setTimezone(config('analytics.timezone'))
            ->subDays((int) config('analytics.retention_days'))
            ->toDateString();
        $period = VisitorHasher::periodKey();

        $events = 0;
        if ($dry) {
            $events = AnalyticsEvent::where('day', '<', $cutoff)->count();
        } else {
            // One day per statement: bounded transactions without relying
            // on DELETE ... LIMIT, which Postgres does not have.
            while (($oldest = AnalyticsEvent::where('day', '<', $cutoff)->min('day')) !== null) {
                $events += AnalyticsEvent::where('day', $oldest)->delete();
            }
        }

        $salts = AnalyticsSalt::where('period_key', '!=', $period);
        $saltCount = $dry ? $salts->count() : $salts->delete();

        $this->info(($dry ? '[dry-run] ' : '')."Pruned {$events} event(s) before {$cutoff} and {$saltCount} salt(s) outside period {$period}.");

        return self::SUCCESS;
    }
}
