<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function runSubmitJob(Generation $generation): SubmitGenerationToPixelforge
{
    $job = (new SubmitGenerationToPixelforge($generation))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

function pixelforgeError(int $status, string $code, ?int $retryAfter = null): PromiseInterface
{
    return Http::response(
        ['error' => ['type' => 'x', 'code' => $code, 'message' => "Pixelforge says {$code}"]],
        $status,
        $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter],
    );
}

it('submits with the local uuid as Idempotency-Key and metadata.generation_id', function () {
    $generation = createGeneration();
    Http::fake([PF.'generations' => Http::response(remoteGeneration($generation, 'queued', ['id' => 'gen_ABC']), 202)]);

    runSubmitJob($generation)->assertNotReleased();

    Http::assertSent(function (Request $request) use ($generation) {
        return $request->url() === PF.'generations'
            && $request->header('Idempotency-Key') === [$generation->uuid]
            && $request->header('Authorization') === ['Bearer pf_test_key']
            && $request->data() === [
                'prompt' => $generation->prompt,
                'size' => '1536x1024',
                'quality' => 'high',
                'metadata' => ['generation_id' => $generation->uuid],
                'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
            ];
    });

    $generation->refresh();
    expect($generation->pixelforge_id)->toBe('gen_ABC')
        ->and($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->submitted_at)->not->toBeNull();
});

it('omits reference_images when there are none (Pixelforge rejects unknown/odd params)', function () {
    $generation = createGeneration(null, ['reference_images' => []]);

    expect($generation->toPixelforgePayload())->not->toHaveKey('reference_images');
});

it('does not call Pixelforge again once the generation is linked', function () {
    $generation = createGeneration();
    $generation->forceFill(['pixelforge_id' => 'gen_DONE'])->save();
    Http::fake();

    runSubmitJob($generation);

    Http::assertNothingSent();
});

it('retries a network timeout with the same idempotency key and body', function () {
    $generation = createGeneration();
    Http::fake([PF.'generations' => Http::sequence()
        ->pushFailedConnection()
        ->push(remoteGeneration($generation, 'queued', ['id' => 'gen_RETRY']), 202, ['Idempotent-Replayed' => 'true']),
    ]);

    runSubmitJob($generation)->assertReleased(2);
    expect($generation->fresh()->submit_attempts)->toBe(1);

    runSubmitJob($generation)->assertNotReleased();

    $sent = Http::recorded()->map(fn ($pair) => $pair[0]);
    expect($sent)->toHaveCount(2)
        ->and($sent[0]->header('Idempotency-Key'))->toBe($sent[1]->header('Idempotency-Key'))
        ->and($sent[0]->body())->toBe($sent[1]->body())
        ->and($generation->fresh()->pixelforge_id)->toBe('gen_RETRY');
});

it('waits for a free slot on concurrency_limit_exceeded without using up an attempt', function () {
    $generation = createGeneration();
    Http::fake([PF.'generations' => pixelforgeError(429, 'concurrency_limit_exceeded', 5)]);

    runSubmitJob($generation)->assertReleased(5);

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->submit_attempts)->toBe(0);
});

it('respects Retry-After on rate_limit_exceeded', function () {
    $generation = createGeneration();
    Http::fake([PF.'generations' => pixelforgeError(429, 'rate_limit_exceeded', 17)]);

    runSubmitJob($generation)->assertReleased(17);
});

it('backs off on 503 overloaded, at least Retry-After', function () {
    $generation = createGeneration();
    Http::fake([PF.'generations' => pixelforgeError(503, 'overloaded', 2)]);

    runSubmitJob($generation)->assertReleased(2);

    $generation->forceFill(['submit_attempts' => 4])->save();
    runSubmitJob($generation)->assertReleased(32); // 2^5
});

it('caps the backoff and the number of transient retries', function () {
    expect(SubmitGenerationToPixelforge::backoffSeconds(1, null))->toBe(2)
        ->and(SubmitGenerationToPixelforge::backoffSeconds(3, null))->toBe(8)
        ->and(SubmitGenerationToPixelforge::backoffSeconds(10, null))->toBe(60)
        ->and(SubmitGenerationToPixelforge::backoffSeconds(1, 30))->toBe(30);

    $generation = createGeneration();
    $generation->forceFill(['submit_attempts' => SubmitGenerationToPixelforge::MAX_TRANSIENT_ATTEMPTS - 1])->save();
    Http::fake([PF.'generations' => pixelforgeError(503, 'overloaded', 2)]);

    runSubmitJob($generation)->assertNotReleased();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_code)->toBe('overloaded')
        ->and($generation->charge_nano)->toBe(0)
        ->and($generation->user->balanceNano())->toBe(10_000_000_000);
});

it('fails for free on permanent rejections', function (int $status, string $code) {
    $generation = createGeneration();
    Http::fake([PF.'generations' => pixelforgeError($status, $code)]);

    runSubmitJob($generation)->assertNotReleased();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_code)->toBe($code)
        ->and($generation->charge_nano)->toBe(0)
        ->and($generation->provider_cost_nano)->toBe(0)
        ->and($generation->user->balanceNano())->toBe(10_000_000_000); // hold released
})->with([
    'content policy' => [400, 'content_policy_violation'],
    'daily limit' => [429, 'daily_limit_exceeded'],
    'validation' => [422, 'validation_failed'],
    'bad api key' => [401, 'invalid_api_key'],
    'idempotency key reused' => [409, 'idempotency_key_reused'],
]);

it('marks the generation failed (free) when the retry window is exhausted', function () {
    $generation = createGeneration();

    (new SubmitGenerationToPixelforge($generation))->failed(new ConnectionException('timeout'));

    expect($generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->fresh()->error_code)->toBe('submission_failed')
        ->and($generation->user->balanceNano())->toBe(10_000_000_000);
});

it('applies the status from the POST response if it already advanced (idempotent replay)', function () {
    $generation = createGeneration();
    Http::fake([PF.'generations' => Http::response(remoteGeneration($generation, 'succeeded', ['id' => 'gen_FAST']), 202, ['Idempotent-Replayed' => 'true'])]);

    runSubmitJob($generation);

    expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()->charge_nano)->toBe(DOCS_CHARGE_NANO);
});
