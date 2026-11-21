<?php

namespace App\Actions;

use App\Models\Generation;
use App\Services\CreditLedger;
use App\Services\Pixelforge\Pricing;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * The single, idempotent place a generation transitions state and money is settled. Shared by the
 * webhook handler, the polling fallback and the submit job.
 *
 * Guarantees, regardless of duplicate / out-of-order delivery:
 *   - a generation never moves backward (terminal states are final; stale events are ignored);
 *   - a generation is charged at most once (the terminal transition sets settled_at under a lock);
 *   - failed generations are free (the hold is released, nothing is charged);
 *   - money is computed from the *triggering payload's* usage + rates, so it never depends on the
 *     submit job having stored rates first (handles the webhook-before-POST-returns race).
 */
class SettleGeneration
{
    public function __construct(
        private readonly Pricing $pricing,
        private readonly CreditLedger $ledger,
    ) {}

    /**
     * Apply a Pixelforge generation object (from a webhook, a poll, or the create response) to our
     * local record.
     *
     * @param  array<string, mixed>  $payload  a full Pixelforge generation object
     */
    public function applyFromPayload(Generation $generation, array $payload): void
    {
        DB::transaction(function () use ($generation, $payload) {
            /** @var Generation $gen */
            $gen = Generation::whereKey($generation->getKey())->lockForUpdate()->first();

            if ($gen === null || $gen->isTerminal()) {
                return; // already settled, or gone — nothing to do (idempotent)
            }

            $incoming = $payload['status'] ?? null;
            if (! array_key_exists($incoming, Generation::STATUS_RANK)) {
                return; // unknown status, ignore
            }

            // Never move backward (e.g. a late 'processing' after we're already processing).
            if (Generation::STATUS_RANK[$incoming] < Generation::STATUS_RANK[$gen->status]) {
                return;
            }

            // Fields that are always safe to backfill from any payload.
            $gen->pixelforge_id ??= $payload['id'] ?? null;
            if (empty($gen->rates) && ! empty($payload['rates'])) {
                $gen->rates = $payload['rates'];
            }
            $gen->started_at ??= $this->time($payload, 'started_at');

            match ($incoming) {
                Generation::STATUS_PROCESSING => $this->applyProcessing($gen),
                Generation::STATUS_SUCCEEDED => $this->applySucceeded($gen, $payload),
                Generation::STATUS_FAILED => $this->applyFailed($gen, $payload['error'] ?? null, $payload),
                default => null, // queued: just the backfill above
            };

            $gen->save();
        });
    }

    /**
     * Finalise a generation that failed before Pixelforge ever created it (content-policy
     * rejection, or retries exhausted). No webhook will arrive, so the job must close it out.
     *
     * @param  array<string, mixed>|null  $error
     */
    public function markFailedLocally(Generation $generation, ?array $error): void
    {
        DB::transaction(function () use ($generation, $error) {
            /** @var Generation $gen */
            $gen = Generation::whereKey($generation->getKey())->lockForUpdate()->first();

            if ($gen === null || $gen->isTerminal()) {
                return;
            }

            $this->applyFailed($gen, $error, null);
            $gen->completed_at ??= now();
            $gen->save();
        });
    }

    private function applyProcessing(Generation $gen): void
    {
        $gen->status = Generation::STATUS_PROCESSING;
        $gen->started_at ??= now();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applySucceeded(Generation $gen, array $payload): void
    {
        $usage = $payload['usage'] ?? [];
        $rates = $payload['rates'] ?? $gen->rates ?? $this->pricing->rates();

        $providerCost = $this->pricing->providerCost($usage, $rates);
        $userCharge = $this->pricing->userCharge($providerCost);

        $gen->status = Generation::STATUS_SUCCEEDED;
        $gen->input_text_tokens = $usage['input_text_tokens'] ?? 0;
        $gen->input_image_tokens = $usage['input_image_tokens'] ?? 0;
        $gen->output_tokens = $usage['output_tokens'] ?? 0;
        $gen->reasoning_tokens = $usage['reasoning_tokens'] ?? 0;
        $gen->total_tokens = $usage['total_tokens'] ?? null;
        $gen->rates = $rates;
        $gen->provider_cost = $providerCost;
        $gen->user_charge = $userCharge;
        $gen->image_url = $payload['image_url'] ?? null;
        $gen->image_url_expires_at = $this->time($payload, 'image_url_expires_at');
        $gen->completed_at = $this->time($payload, 'completed_at') ?? now();
        $gen->settled_at = now();

        // Release the full hold, then charge the exact amount. Net = -userCharge.
        $this->ledger->release($gen->user, $gen, (string) $gen->estimated_cost_max);
        $this->ledger->settle($gen->user, $gen, $userCharge);
    }

    /**
     * @param  array<string, mixed>|null  $error
     * @param  array<string, mixed>|null  $payload
     */
    private function applyFailed(Generation $gen, ?array $error, ?array $payload): void
    {
        $gen->status = Generation::STATUS_FAILED;
        $gen->error = $error;
        $gen->provider_cost = Money::zero();
        $gen->user_charge = Money::zero();
        $gen->completed_at = $payload ? ($this->time($payload, 'completed_at') ?? now()) : $gen->completed_at;
        $gen->settled_at = now();

        // Failed generations are free: hand the hold back, charge nothing.
        $this->ledger->release($gen->user, $gen, (string) $gen->estimated_cost_max);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function time(array $payload, string $key): ?\Illuminate\Support\Carbon
    {
        return isset($payload[$key]) ? \Illuminate\Support\Carbon::parse($payload[$key]) : null;
    }
}
