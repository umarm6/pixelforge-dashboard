<?php

namespace App\Jobs;

use App\Actions\Generations\ApplyGenerationUpdate;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * Sends a local generation to POST /v1/generations.
 *
 * Every attempt sends the same body with Idempotency-Key = our uuid, so retrying after a timeout
 * or a 503 can never create (or bill) a second generation.
 *
 * Retry policy:
 *  - 429 rate/concurrency limit: wait Retry-After (or 5s) and try again; this is normal back-pressure.
 *  - 503 / 5xx / network error: capped exponential backoff (2, 4, 8 ... 60s, at least Retry-After),
 *    give up after MAX_TRANSIENT_ATTEMPTS.
 *  - 400 content policy, 429 daily limit, 422, 401, 409: definitive, mark failed (free).
 *  - Overall deadline: RETRY_WINDOW_MINUTES after the generation was created.
 */
class SubmitGenerationToPixelforge implements ShouldQueue
{
    use Queueable;

    public const MAX_TRANSIENT_ATTEMPTS = 8;

    public const RETRY_WINDOW_MINUTES = 30;

    public const MAX_BACKOFF_SECONDS = 60;

    public function __construct(public readonly Generation $generation) {}

    public function retryUntil(): DateTimeInterface
    {
        return $this->generation->created_at->copy()->addMinutes(self::RETRY_WINDOW_MINUTES);
    }

    public function handle(PixelforgeClient $client, ApplyGenerationUpdate $apply): void
    {
        $generation = $this->generation->fresh();

        if ($generation->pixelforge_id !== null || $generation->status->isFinal()) {
            return; // already accepted (maybe a webhook got here first) or already finished
        }

        try {
            $remote = $client->createGeneration($generation->toPixelforgePayload(), $generation->uuid);
        } catch (PixelforgeException $e) {
            $this->handleRejection($generation, $e, $apply);

            return;
        } catch (ConnectionException) {
            // We don't know if Pixelforge received it. Retrying with the same idempotency key is safe.
            $this->retryOrGiveUp($generation, $apply, null);

            return;
        }

        $generation->forceFill(['submitted_at' => now()])->save();
        $apply->fromRemote($generation, $remote);
    }

    /** Called by the queue when the retry window is over or the job crashed unexpectedly. */
    public function failed(?Throwable $exception): void
    {
        $generation = $this->generation->fresh();

        if ($generation !== null && $generation->pixelforge_id === null) {
            app(ApplyGenerationUpdate::class)->failBeforeAcceptance(
                $generation,
                'submission_failed',
                'We could not submit this generation to Pixelforge.',
            );
        }
    }

    private function handleRejection(Generation $generation, PixelforgeException $e, ApplyGenerationUpdate $apply): void
    {
        match (true) {
            // Waiting for a free slot is normal back-pressure, not a failure: it doesn't use up an attempt.
            in_array($e->errorCode, ['rate_limit_exceeded', 'concurrency_limit_exceeded'], true) => $this->release(max(1, $e->retryAfterSeconds ?? 5)),
            $e->isRetryable() => $this->retryOrGiveUp($generation, $apply, $e),
            default => $this->rejectPermanently($generation, $e, $apply),
        };
    }

    private function retryOrGiveUp(Generation $generation, ApplyGenerationUpdate $apply, ?PixelforgeException $e): void
    {
        // submit_attempts counts transient failures (503 / 5xx / network) only.
        $generation->increment('submit_attempts');

        if ($generation->submit_attempts >= self::MAX_TRANSIENT_ATTEMPTS) {
            $apply->failBeforeAcceptance(
                $generation,
                $e?->errorCode ?? 'submission_failed',
                $e?->getMessage() ?? 'Pixelforge could not be reached.',
            );

            return;
        }

        $this->release(self::backoffSeconds($generation->submit_attempts, $e?->retryAfterSeconds));
    }

    private function rejectPermanently(Generation $generation, PixelforgeException $e, ApplyGenerationUpdate $apply): void
    {
        if (! in_array($e->errorCode, ['content_policy_violation', 'daily_limit_exceeded'], true)) {
            report($e); // 401/409/422 mean a bug or misconfiguration on our side: make it loud.
        }

        $apply->failBeforeAcceptance($generation, $e->errorCode, $e->getMessage());
    }

    /** Capped exponential backoff: 2, 4, 8, 16, 32, 60, 60 ... seconds (by transient attempt), never less than Retry-After. */
    public static function backoffSeconds(int $attempt, ?int $retryAfter): int
    {
        $exponential = min(self::MAX_BACKOFF_SECONDS, 2 ** max(1, $attempt));

        return max($exponential, $retryAfter ?? 0);
    }
}
