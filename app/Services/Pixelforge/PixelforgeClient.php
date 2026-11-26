<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP wrapper around the Pixelforge API. It does not retry: retry policy lives in the queued
 * jobs, where it can respect Retry-After without blocking a worker.
 *
 * Throws PixelforgeException for API error responses and Illuminate\Http\Client\ConnectionException
 * for timeouts / network errors (where we do NOT know whether the request was received).
 */
class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly int $timeoutSeconds = 15,
    ) {}

    /** POST /v1/generations. Same idempotency key + same payload => same generation, never billed twice. */
    public function createGeneration(array $payload, string $idempotencyKey): array
    {
        return $this->send(fn () => $this->request()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('generations', $payload));
    }

    public function getGeneration(string $pixelforgeId): array
    {
        return $this->send(fn () => $this->request()->get('generations/'.rawurlencode($pixelforgeId)));
    }

    /** GET /v1/pricing (public, no auth). */
    public function pricing(): array
    {
        return $this->send(fn () => Http::baseUrl($this->baseUrl)->acceptJson()->timeout($this->timeoutSeconds)->get('pricing'));
    }

    /** GET /v1/usage for the API key we use, dates are UTC YYYY-MM-DD, inclusive. */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->send(fn () => $this->request()->get('usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]));
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken((string) $this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout($this->timeoutSeconds);
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call): array
    {
        $response = $call();

        if ($response->successful()) {
            return $response->json();
        }

        $error = $response->json('error') ?? [];
        $retryAfter = $response->header('Retry-After');

        throw new PixelforgeException(
            status: $response->status(),
            errorCode: (string) ($error['code'] ?? 'http_'.$response->status()),
            message: (string) ($error['message'] ?? 'Pixelforge returned HTTP '.$response->status()),
            retryAfterSeconds: is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }
}
