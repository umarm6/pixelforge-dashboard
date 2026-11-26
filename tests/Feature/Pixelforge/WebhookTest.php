<?php

use App\Actions\Generations\ApplyGenerationUpdate;
use App\Enums\GenerationStatus;
use App\Enums\LedgerEntryType;
use App\Jobs\StoreGenerationImage;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

function settleCount(Generation $generation): int
{
    return $generation->ledgerEntries()->where('type', LedgerEntryType::Settle)->count();
}

describe('signature verification', function () {
    it('rejects an invalid signature and stores nothing', function () {
        $generation = createGeneration();
        $event = webhookEvent(remoteGeneration($generation, 'succeeded'));

        postWebhook($event, WebhookSignature::sign(json_encode($event), 'whsec_wrong', now()->getTimestamp()))
            ->assertStatus(400);

        expect(WebhookEvent::count())->toBe(0)
            ->and($generation->fresh()->status)->toBe(GenerationStatus::Queued);
    });

    it('rejects a missing signature header', function () {
        $event = webhookEvent(remoteGeneration(createGeneration(), 'processing'));

        postWebhook($event, '')->assertStatus(400);
        expect(WebhookEvent::count())->toBe(0);
    });

    it('rejects a body that was changed after signing', function () {
        $generation = createGeneration();
        $event = webhookEvent(remoteGeneration($generation, 'succeeded'));
        $signature = WebhookSignature::sign(json_encode($event), 'whsec_test_secret', now()->getTimestamp());

        $event['data']['object']['usage']['output_tokens'] = 1;
        postWebhook($event, $signature)->assertStatus(400);
    });

    it('rejects a stale timestamp (replay) older than 5 minutes', function () {
        $event = webhookEvent(remoteGeneration(createGeneration(), 'processing'));
        $old = now()->subSeconds(301)->getTimestamp();

        postWebhook($event, WebhookSignature::sign(json_encode($event), 'whsec_test_secret', $old))->assertStatus(400);
    });

    it('accepts a timestamp within the tolerance', function () {
        $event = webhookEvent(remoteGeneration(createGeneration(), 'processing'));
        $recent = now()->subSeconds(299)->getTimestamp();

        postWebhook($event, WebhookSignature::sign(json_encode($event), 'whsec_test_secret', $recent))->assertNoContent();
    });

    it('verifies against the raw body bytes, not re-encoded JSON', function () {
        $generation = createGeneration();
        // Unusual but valid formatting: whitespace and escaped slashes would not survive a decode/encode.
        $raw = str_replace('"type":', "\"type\" :\n ", json_encode(webhookEvent(remoteGeneration($generation, 'processing'))));

        postWebhook([], null, $raw)->assertNoContent();
        expect($generation->fresh()->status)->toBe(GenerationStatus::Processing);
    });

    it('answers ping test events', function () {
        postWebhook(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'data' => []])->assertNoContent();
    });

    it('is registered outside the web middleware group (no CSRF/session)', function () {
        $middleware = Route::getRoutes()->getByName('webhooks.pixelforge')->gatherMiddleware();

        expect($middleware)->not->toContain('web');
    });
});

describe('processing events', function () {
    it('records the exact cost once when the generation succeeds', function () {
        $generation = createGeneration();
        $balanceBefore = $generation->user->balanceNano(); // already minus the hold

        postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded')))->assertNoContent();

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->provider_cost_nano)->toBe(DOCS_PROVIDER_COST_NANO)
            ->and($generation->charge_nano)->toBe(DOCS_CHARGE_NANO)
            ->and($generation->output_tokens)->toBe(6450)
            ->and($generation->reasoning_tokens)->toBe(3184)
            ->and($generation->completed_at->toIso8601ZuluString())->toBe('2026-11-04T14:03:29Z')
            ->and($generation->pixelforge_id)->not->toBeNull()
            ->and(settleCount($generation))->toBe(1)
            // hold released, actual charge settled
            ->and($generation->user->balanceNano())->toBe($balanceBefore + $generation->max_charge_nano - DOCS_CHARGE_NANO)
            ->and($generation->user->balanceNano())->toBe(10_000_000_000 - DOCS_CHARGE_NANO);

        Queue::assertPushed(StoreGenerationImage::class);
    });

    it('makes failed generations free and releases the hold', function () {
        $generation = createGeneration();

        postWebhook(webhookEvent(remoteGeneration($generation, 'failed')))->assertNoContent();

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Failed)
            ->and($generation->charge_nano)->toBe(0)
            ->and($generation->provider_cost_nano)->toBe(0)
            ->and($generation->error_code)->toBe('generation_failed')
            ->and(settleCount($generation))->toBe(0)
            ->and($generation->user->balanceNano())->toBe(10_000_000_000);
    });

    it('stores and processes a duplicated event (same id) only once', function () {
        $generation = createGeneration();
        $event = webhookEvent(remoteGeneration($generation, 'succeeded'), 'evt_dup_1');

        postWebhook($event)->assertNoContent();
        postWebhook($event)->assertNoContent(); // still 2xx, so Pixelforge stops retrying

        expect(WebhookEvent::where('event_id', 'evt_dup_1')->count())->toBe(1)
            ->and(settleCount($generation))->toBe(1)
            ->and($generation->user->balanceNano())->toBe(10_000_000_000 - DOCS_CHARGE_NANO);
    });

    it('never charges twice even for two different succeeded events', function () {
        $generation = createGeneration();

        postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded'), 'evt_a'))->assertNoContent();
        postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded'), 'evt_b'))->assertNoContent();

        expect(WebhookEvent::count())->toBe(2)
            ->and(settleCount($generation))->toBe(1)
            ->and($generation->fresh()->charge_nano)->toBe(DOCS_CHARGE_NANO);
    });

    it('ignores a late processing event after succeeded (out of order)', function () {
        $generation = createGeneration();

        postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded')));
        postWebhook(webhookEvent(remoteGeneration($generation, 'processing')));

        expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->fresh()->charge_nano)->toBe(DOCS_CHARGE_NANO);
    });

    it('never leaves a final state', function (string $first, string $second) {
        $generation = createGeneration();

        postWebhook(webhookEvent(remoteGeneration($generation, $first)));
        postWebhook(webhookEvent(remoteGeneration($generation, $second)));

        expect($generation->fresh()->status->value)->toBe($first);
    })->with([
        ['succeeded', 'failed'],
        ['failed', 'succeeded'],
        ['failed', 'processing'],
    ]);

    it('moves queued -> processing -> succeeded in order', function () {
        $generation = createGeneration();

        postWebhook(webhookEvent(remoteGeneration($generation, 'processing')));
        expect($generation->fresh()->status)->toBe(GenerationStatus::Processing)
            ->and($generation->fresh()->charge_nano)->toBeNull();

        postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded')));
        expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded);
    });

    it('handles a webhook that arrives before the POST response saved the pixelforge id', function () {
        $generation = createGeneration();
        expect($generation->pixelforge_id)->toBeNull();

        // Webhook first: found via metadata.generation_id, and links the Pixelforge id.
        $remote = remoteGeneration($generation, 'succeeded', ['id' => 'gen_EARLY']);
        postWebhook(webhookEvent($remote))->assertNoContent();

        $generation->refresh();
        expect($generation->pixelforge_id)->toBe('gen_EARLY')
            ->and($generation->status)->toBe(GenerationStatus::Succeeded);

        // Then the (older) POST response arrives: harmless.
        app(ApplyGenerationUpdate::class)
            ->fromRemote($generation, remoteGeneration($generation, 'queued', ['id' => 'gen_EARLY']));

        expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
            ->and(settleCount($generation))->toBe(1);
    });

    it('does not apply an event whose metadata points at another generation', function () {
        $generation = createGeneration();
        $other = createGeneration($generation->user);
        $generation->forceFill(['pixelforge_id' => 'gen_MINE'])->save();

        $remote = remoteGeneration($generation, 'succeeded', ['metadata' => ['generation_id' => $other->uuid]]);

        expect(fn () => app(ApplyGenerationUpdate::class)->fromRemote($generation, $remote))
            ->toThrow(UnexpectedValueException::class);
        expect($generation->fresh()->status)->toBe(GenerationStatus::Queued);
    });

    it('acknowledges events for unknown generations without failing', function () {
        $event = webhookEvent([
            'id' => 'gen_UNKNOWN', 'status' => 'succeeded', 'metadata' => [],
        ]);

        postWebhook($event)->assertNoContent();
        expect(WebhookEvent::first()->processed_at)->not->toBeNull();
    });
});
