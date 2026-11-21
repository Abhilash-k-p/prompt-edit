<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin, typed wrapper over the Pixelforge REST API. All outbound calls flow through here so the
 * base URL, auth header and error mapping live in one place. Uses the Http facade, so tests can
 * drive it with Http::fake().
 */
class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly int $timeout = 20,
    ) {}

    /**
     * Create a generation. $idempotencyKey makes retries safe: the same key + params returns the
     * cached generation instead of creating a second one (and double-billing).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function createGeneration(array $params, string $idempotencyKey): array
    {
        $response = $this->request()
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->post('/generations', $params);

        return $this->decode($response);
    }

    /** @return array<string, mixed> */
    public function getGeneration(string $id): array
    {
        return $this->decode($this->request()->get("/generations/{$id}"));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function listGenerations(array $query = []): array
    {
        return $this->decode($this->request()->get('/generations', $query));
    }

    /** @return array<string, mixed> */
    public function pricing(): array
    {
        return $this->decode($this->request()->get('/pricing'));
    }

    /** @return array<string, mixed> */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->decode($this->request()->get('/usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]));
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout)
            ->acceptJson()
            ->asJson()
            ->when($this->apiKey !== null, fn (PendingRequest $r) => $r->withToken($this->apiKey));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $body = $response->json();
        $error = is_array($body) && isset($body['error']) && is_array($body['error'])
            ? $body['error']
            : [];

        $retryAfter = $response->header('Retry-After');

        throw new PixelforgeException(
            status: $response->status(),
            type: $error['type'] ?? 'api_error',
            errorCode: $error['code'] ?? null,
            message: $error['message'] ?? "Pixelforge request failed with status {$response->status()}.",
            retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
            param: $error['param'] ?? null,
        );
    }
}
