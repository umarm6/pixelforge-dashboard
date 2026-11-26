<?php

use App\Enums\GenerationStatus;
use App\Jobs\StoreGenerationImage;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

it('polls stuck generations and applies the result through the same action as webhooks', function () {
    $generation = createGeneration();
    $generation->forceFill(['pixelforge_id' => 'gen_STUCK', 'status' => 'processing'])->save();
    Generation::whereKey($generation->id)->update(['updated_at' => now()->subMinutes(5)]);

    Http::fake([PF.'generations/gen_STUCK' => Http::response(remoteGeneration($generation->fresh(), 'succeeded'))]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->charge_nano)->toBe(DOCS_CHARGE_NANO);

    // A webhook arriving afterwards changes nothing.
    postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded')));
    expect($generation->ledgerEntries()->where('type', 'settle')->count())->toBe(1);
});

it('leaves recently updated generations alone (webhooks will handle them)', function () {
    $generation = createGeneration();
    $generation->forceFill(['pixelforge_id' => 'gen_FRESH'])->save();
    Http::fake();

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('re-dispatches submissions whose job was lost, with the same idempotency key', function () {
    $generation = createGeneration();
    Generation::whereKey($generation->id)->update(['updated_at' => now()->subMinutes(10), 'created_at' => now()->subMinutes(10)]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Queue::assertPushed(SubmitGenerationToPixelforge::class, 2); // original + re-dispatch
});

it('gives up (free) on submissions that never got through', function () {
    $generation = createGeneration();
    Generation::whereKey($generation->id)->update(['updated_at' => now()->subHour(), 'created_at' => now()->subHour()]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    expect($generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->user->balanceNano())->toBe(10_000_000_000);
});

it('downloads the finished image to our storage', function () {
    Storage::fake('public');
    $generation = createGeneration();
    postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded')));
    $generation->refresh();

    Http::fake([$generation->image_url => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png'])]);
    (new StoreGenerationImage($generation))->handle();

    expect($generation->fresh()->image_path)->toBe("generations/{$generation->uuid}.png");
    Storage::disk('public')->assertExists("generations/{$generation->uuid}.png");
});

it('explains and verifies a generation\'s cost against Pixelforge', function () {
    $generation = createGeneration();
    postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded', ['id' => 'gen_EXPLAIN'])));
    Http::fake([PF.'generations/gen_EXPLAIN' => Http::response(remoteGeneration($generation->fresh(), 'succeeded'))]);

    $this->artisan('pixelforge:explain-cost gen_EXPLAIN')
        ->expectsOutputToContain('Pixelforge cost   0.305510000')
        ->expectsOutputToContain('Charged (½ up)    0.381887500')
        ->expectsOutputToContain('Tokens match Pixelforge')
        ->assertSuccessful();
});

it('flags a stored charge that does not match the math', function () {
    $generation = createGeneration();
    postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded')));
    Generation::whereKey($generation->id)->update(['charge_nano' => DOCS_CHARGE_NANO + 1]);

    $this->artisan("pixelforge:explain-cost {$generation->uuid} --offline")->assertFailed();
});
