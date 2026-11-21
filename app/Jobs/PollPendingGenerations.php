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
 * Safety net for webhooks that never arrive (retries exhausted, tunnel down, etc). Runs on the
 * schedule and reconciles any non-terminal generation by polling GET /v1/generations/{id}. Settling
 * is idempotent, so this is harmless when the webhook already did the work.
 */
class PollPendingGenerations implements ShouldQueue
{
    use Queueable;

    /** Give the webhook a head start before we start polling a generation. */
    private const POLL_AFTER_SECONDS = 20;

    /** A generation never confirmed by Pixelforge after this long is written off as failed/free. */
    private const STALE_AFTER_MINUTES = 15;

    public function handle(PixelforgeClient $client, SettleGeneration $settle): void
    {
        $pending = Generation::query()
            ->whereIn('status', [Generation::STATUS_QUEUED, Generation::STATUS_PROCESSING])
            ->where('created_at', '<=', now()->subSeconds(self::POLL_AFTER_SECONDS))
            ->orderBy('created_at')
            ->limit(50)
            ->get();

        foreach ($pending as $generation) {
            // Submitted to Pixelforge: poll for its real state.
            if ($generation->pixelforge_id !== null) {
                $this->poll($client, $settle, $generation);

                continue;
            }

            // Never got an id and has been stuck too long — the submit job must have died without
            // cleaning up. Refund the hold so the user isn't charged for nothing.
            if ($generation->created_at->lte(now()->subMinutes(self::STALE_AFTER_MINUTES))) {
                $settle->markFailedLocally($generation, [
                    'code' => 'submit_timeout',
                    'message' => 'Generation was never confirmed by Pixelforge.',
                ]);
            }
        }
    }

    private function poll(PixelforgeClient $client, SettleGeneration $settle, Generation $generation): void
    {
        try {
            $payload = $client->getGeneration($generation->pixelforge_id);
            $settle->applyFromPayload($generation, $payload);
        } catch (PixelforgeException $e) {
            Log::warning('Polling a generation failed', [
                'generation_id' => $generation->id,
                'pixelforge_id' => $generation->pixelforge_id,
                'status' => $e->status,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
