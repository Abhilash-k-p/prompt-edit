<?php

namespace App\Jobs;

use App\Actions\SettleGeneration;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Submits a queued generation to Pixelforge. Runs on the queue so the create call — with its rate,
 * concurrency and overload limits — never blocks the web request. Retries transient failures with
 * backoff that respects Retry-After; permanent rejections fail the generation and refund the hold.
 *
 * The Idempotency-Key (the generation's own id) makes a retried submit safe: Pixelforge returns the
 * already-created generation instead of making a second one.
 */
class SubmitGenerationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;

    /** Cap how long a single attempt waits so a stuck job surfaces instead of hanging forever. */
    public int $timeout = 60;

    public function __construct(public readonly string $generationId) {}

    public function handle(PixelforgeClient $client, SettleGeneration $settle): void
    {
        $generation = Generation::find($this->generationId);

        if ($generation === null || $generation->isTerminal()) {
            return; // deleted, or already resolved by an early webhook
        }

        $metadata = array_merge($generation->metadata ?? [], ['local_id' => $generation->id]);

        try {
            $response = $client->createGeneration([
                'prompt' => $generation->prompt,
                'size' => $generation->size,
                'quality' => $generation->quality,
                'reference_images' => $generation->reference_images,
                'metadata' => $metadata,
            ], idempotencyKey: $generation->idempotency_key ?? $generation->id);
        } catch (PixelforgeException $e) {
            $this->handleFailure($generation, $settle, $e);

            return;
        }

        // Record Pixelforge's id + rate snapshot, and advance status if the response is already
        // ahead (never backward — an early webhook may have moved us on). No money here: the create
        // response carries no usage.
        $settle->applyFromPayload($generation, $response);
    }

    private function handleFailure(Generation $generation, SettleGeneration $settle, PixelforgeException $e): void
    {
        // Rejected outright — nothing was created or billed. Close the generation and refund.
        if ($e->isPermanentRejection()) {
            Log::warning('Pixelforge rejected generation', [
                'generation_id' => $generation->id,
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
            ]);

            $settle->markFailedLocally($generation, [
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
            ]);

            return;
        }

        // Transient (rate/concurrency/daily limit, overload). Back off and retry while we have
        // attempts left; respect Retry-After when Pixelforge sends it.
        if ($e->isRetryable() && $this->attempts() < $this->tries) {
            $this->release($e->retryAfter ?? $this->backoffSeconds());

            return;
        }

        // Out of retries (or an unexpected error): give up and refund so the user isn't charged.
        $settle->markFailedLocally($generation, [
            'code' => $e->errorCode ?? 'submit_failed',
            'message' => $e->getMessage(),
        ]);
    }

    /** Exponential-ish backoff capped at 30s, with per-minute rate limits in mind. */
    private function backoffSeconds(): int
    {
        return min(30, 2 ** min($this->attempts(), 4) + 1);
    }

    /** Backstop: if the job dies unexpectedly (e.g. MaxAttemptsExceeded), don't strand the hold. */
    public function failed(\Throwable $e): void
    {
        $generation = Generation::find($this->generationId);

        if ($generation !== null && ! $generation->isTerminal()) {
            app(SettleGeneration::class)->markFailedLocally($generation, [
                'code' => 'submit_failed',
                'message' => $e->getMessage(),
            ]);
        }
    }
}
