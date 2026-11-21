<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\CreditLedger;
use App\Support\Money;
use Illuminate\Console\Command;

class GrantAdminCommand extends Command
{
    protected $signature = 'promptedit:make-admin {email} {--credits=0 : Credits (USD) to grant}';

    protected $description = 'Mark a user as an admin and optionally grant credits';

    public function handle(CreditLedger $ledger): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $user->update(['is_admin' => true]);

        $credits = (string) $this->option('credits');
        if (Money::compare($credits, '0') > 0) {
            $ledger->grant($user, Money::round($credits, 2), 'Admin grant');
        }

        $this->info("{$user->email} is now an admin. Balance: ".Money::format((string) $user->fresh()->credit_balance, 2));

        return self::SUCCESS;
    }
}
