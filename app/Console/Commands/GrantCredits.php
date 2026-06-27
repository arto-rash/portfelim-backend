<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class GrantCredits extends Command
{
    protected $signature = 'credits:grant {email : Teacher email} {amount : Number of credits to add}';

    protected $description = 'Add credits to a teacher account (manual top-up until payments are added)';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error("No user found with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $amount = (int) $this->argument('amount');

        if ($amount === 0) {
            $this->error('Amount must be a non-zero integer.');

            return self::FAILURE;
        }

        $amount > 0
            ? $user->grantCredits($amount, 'Manual top-up (CLI)')
            : $user->spendCredits(abs($amount), 'Manual deduction (CLI)');

        $this->info("Done. {$user->email} now has {$user->credits} credit(s).");

        return self::SUCCESS;
    }
}
