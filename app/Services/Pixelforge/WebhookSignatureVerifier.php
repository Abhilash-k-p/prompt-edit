<?php

namespace App\Services\Pixelforge;

/**
 * Verifies the `Pixelforge-Signature: t=<unix>,v1=<hex>` header.
 *
 * signature = HMAC-SHA256(secret, "<timestamp>.<raw_body>")
 *
 * Uses a constant-time comparison, and rejects timestamps outside the tolerance window as replay
 * protection. Must be given the RAW request body, before any JSON parsing.
 */
class WebhookSignatureVerifier
{
    public function __construct(
        private readonly ?string $secret,
        private readonly int $tolerance = 300,
    ) {}

    public function verify(string $rawBody, ?string $signatureHeader): bool
    {
        if ($this->secret === null || $this->secret === '' || $signatureHeader === null) {
            return false;
        }

        $parts = $this->parse($signatureHeader);
        $timestamp = $parts['t'] ?? null;
        $provided = $parts['v1'] ?? null;

        if ($timestamp === null || $provided === null) {
            return false;
        }

        // Replay guard. event_id de-duplication is the primary defence against duplicates; this
        // only bounds how old a signature we accept.
        if (abs(time() - (int) $timestamp) > $this->tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $this->secret);

        return hash_equals($expected, $provided);
    }

    /**
     * @return array<string, string>
     */
    private function parse(string $header): array
    {
        $parsed = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parsed[trim($key)] = trim($value);
        }

        return $parsed;
    }
}
