<?php

namespace App\Services;

use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * The only place a user's balance changes. Every change is an append-only ledger row plus an
 * update to the cached `credit_balance` column, applied atomically under a row lock so concurrent
 * holds/settles can't race. Balance is always ledger-sum; the column is a fast cache of it.
 */
class CreditLedger
{
    /** Free starting credit so reviewers can generate immediately after signing up. */
    public function grant(User $user, string $amount, string $description = 'Welcome credit'): CreditTransaction
    {
        return $this->record($user, CreditTransaction::TYPE_GRANT, $amount, null, $description);
    }

    /** Fake "Buy credits" top-up. */
    public function purchase(User $user, string $amount, string $description = 'Credit purchase'): CreditTransaction
    {
        return $this->record($user, CreditTransaction::TYPE_PURCHASE, $amount, null, $description);
    }

    /** Reserve the estimated max when a generation is submitted (negative). */
    public function hold(User $user, Generation $generation, string $amount): CreditTransaction
    {
        return $this->record($user, CreditTransaction::TYPE_HOLD, Money::mul($amount, '-1'), $generation, 'Estimated hold');
    }

    /** Return a hold once the generation reaches a terminal state (positive). */
    public function release(User $user, Generation $generation, string $amount): CreditTransaction
    {
        return $this->record($user, CreditTransaction::TYPE_RELEASE, $amount, $generation, 'Hold released');
    }

    /** Charge the actual cost on success (negative). */
    public function settle(User $user, Generation $generation, string $amount): CreditTransaction
    {
        return $this->record($user, CreditTransaction::TYPE_SETTLE, Money::mul($amount, '-1'), $generation, 'Generation charge');
    }

    /**
     * Apply a single signed change under a row lock. Safe to call inside an outer transaction
     * (e.g. SettleGeneration) — the locks simply compose.
     */
    private function record(User $user, string $type, string $amount, ?Generation $generation, string $description): CreditTransaction
    {
        return DB::transaction(function () use ($user, $type, $amount, $generation, $description) {
            $locked = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $balanceAfter = Money::add((string) $locked->credit_balance, $amount);
            $locked->credit_balance = $balanceAfter;
            $locked->save();

            // Keep the in-memory instance the caller holds consistent.
            $user->credit_balance = $balanceAfter;

            return CreditTransaction::create([
                'user_id' => $locked->getKey(),
                'generation_id' => $generation?->getKey(),
                'type' => $type,
                'amount' => $amount,
                'balance_after' => $balanceAfter,
                'description' => $description,
            ]);
        });
    }
}
