<?php

namespace App\Http\Controllers;

use App\Actions\SettleGeneration;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\WebhookSignatureVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * Receives Pixelforge webhooks. Correctness contract:
 *   - verify the HMAC signature on the RAW body before trusting anything;
 *   - de-duplicate by event id so a redelivered event is never processed twice;
 *   - stay safe under out-of-order and duplicate delivery (the real guarantees live in
 *     SettleGeneration, which is idempotent and never moves a generation backward);
 *   - respond 2xx quickly so Pixelforge stops retrying.
 */
class PixelforgeWebhookController extends Controller
{
    public function handle(Request $request, SettleGeneration $settle): JsonResponse
    {
        $rawBody = $request->getContent();

        $verifier = new WebhookSignatureVerifier(
            secret: config('pixelforge.webhook_secret'),
            tolerance: (int) config('pixelforge.webhook_tolerance', 300),
        );

        if (! $verifier->verify($rawBody, $request->header('Pixelforge-Signature'))) {
            return response()->json(['error' => 'invalid signature'], 400);
        }

        $event = json_decode($rawBody, true);
        if (! is_array($event) || ! isset($event['id'], $event['type'])) {
            return response()->json(['error' => 'malformed event'], 400);
        }

        // Test/ping events have no generation payload.
        if ($event['type'] === 'ping') {
            return response()->json(['received' => true]);
        }

        $object = Arr::get($event, 'data.object', []);
        $generation = $this->correlate($object);

        // De-dup ledger: a redelivered event id hits the unique primary key and inserts 0 rows.
        $inserted = WebhookEvent::query()->insertOrIgnore([
            'event_id' => $event['id'],
            'type' => $event['type'],
            'generation_id' => $generation?->id,
            'delivery_attempt' => (int) $request->header('Pixelforge-Delivery-Attempt', 1),
            'payload' => json_encode($event),
            'received_at' => now(),
        ]);

        if ($inserted === 0) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        if ($generation === null) {
            // No local match (e.g. belongs to another environment's key). Acknowledge so Pixelforge
            // stops retrying; the stored event remains for debugging.
            Log::warning('Pixelforge webhook with no matching generation', [
                'event_id' => $event['id'],
                'pixelforge_id' => Arr::get($object, 'id'),
            ]);

            return response()->json(['received' => true]);
        }

        $settle->applyFromPayload($generation, $object);

        return response()->json(['received' => true]);
    }

    /**
     * Find the local generation for a webhook payload. Prefer our own id (passed through
     * metadata.local_id) so correlation works even if the webhook beats the create response;
     * fall back to Pixelforge's id.
     *
     * @param  array<string, mixed>  $object
     */
    private function correlate(array $object): ?Generation
    {
        $localId = Arr::get($object, 'metadata.local_id');
        if (is_string($localId) && $localId !== '') {
            $generation = Generation::find($localId);
            if ($generation !== null) {
                return $generation;
            }
        }

        $pixelforgeId = Arr::get($object, 'id');
        if (is_string($pixelforgeId) && $pixelforgeId !== '') {
            return Generation::where('pixelforge_id', $pixelforgeId)->first();
        }

        return null;
    }
}
