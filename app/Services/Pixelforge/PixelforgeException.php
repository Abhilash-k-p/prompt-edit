<?php

namespace App\Services\Pixelforge;

use RuntimeException;

/**
 * Thrown when Pixelforge returns a non-2xx response. Carries the structured error so callers
 * (notably SubmitGenerationJob) can decide whether to retry, back off, or fail the generation.
 */
class PixelforgeException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $type,
        public readonly ?string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
        public readonly ?string $param = null,
    ) {
        parent::__construct($message);
    }

    /** Transient errors worth retrying with backoff (rate/concurrency/daily limits, overload). */
    public function isRetryable(): bool
    {
        return in_array($this->status, [429, 500, 502, 503, 504], true);
    }

    /** The request was rejected outright and nothing was created or billed. */
    public function isPermanentRejection(): bool
    {
        return in_array($this->errorCode, [
            'validation_failed',
            'content_policy_violation',
            'idempotency_key_reused',
            'invalid_api_key',
            'not_found',
        ], true);
    }
}
