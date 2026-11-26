<?php

use App\Enums\GenerationStatus;
use App\Enums\LedgerEntryType;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

function validInput(array $overrides = []): array
{
    return array_replace([
        'prompt' => str_repeat('a', 400),
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png', '', ''],
    ], $overrides);
}

beforeEach(function () {
    fakeOutboundJobs();
    fakePricing();
});

it('requires login', function () {
    $this->get('/generate')->assertRedirect('/login');
    $this->post('/generations', validInput())->assertRedirect('/login');
});

it('shows the generate form', function () {
    $this->actingAs(userWithCredits())->get('/generate')
        ->assertInertia(fn (Assert $page) => $page->component('Generations/Create')->where('maxReferenceImages', 4));
});

it('estimates the docs worked example, including markup', function () {
    $this->actingAs(userWithCredits())
        ->postJson('/generations/estimate', validInput())
        ->assertOk()
        ->assertJson([
            'max_charge' => '$0.46734375',       // 0.373875 * 1.25
            'expected_charge' => '$0.4125625',
            'can_afford' => true,
            'tokens' => ['input_text' => ['estimate' => 100, 'max' => 115], 'input_image' => 1530, 'output' => 6450, 'reasoning' => ['max' => 8000]],
        ]);
});

it('says when the user cannot afford the maximum charge', function () {
    $this->actingAs(User::factory()->create())
        ->postJson('/generations/estimate', validInput())
        ->assertJson(['can_afford' => false]);
});

it('creates a queued generation, holds the maximum charge and queues the submission', function () {
    $user = userWithCredits();

    $this->actingAs($user)->post('/generations', validInput())->assertRedirect('/history');

    $generation = Generation::sole();
    expect($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->reference_images)->toBe(['https://example.com/a.png', 'https://example.com/b.png'])
        ->and($generation->max_charge_nano)->toBe(467_343_750)
        ->and($generation->estimated_charge_nano)->toBe(412_562_500)
        ->and($generation->ledgerEntries()->where('type', LedgerEntryType::Hold)->value('amount_nano'))->toBe(-467_343_750)
        ->and($user->balanceNano())->toBe(10_000_000_000 - 467_343_750);

    Queue::assertPushed(SubmitGenerationToPixelforge::class, fn ($job) => $job->generation->is($generation));
});

it('blocks the generation when the user cannot afford the maximum charge', function () {
    $user = userWithCredits(467_343_749); // one nanodollar short

    $this->actingAs($user)->post('/generations', validInput())->assertSessionHasErrors('credits');

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('allows a generation when the balance exactly covers the maximum', function () {
    $this->actingAs(userWithCredits(467_343_750))->post('/generations', validInput())->assertRedirect('/history');

    expect(Generation::count())->toBe(1);
});

it('validates input like Pixelforge does', function (array $input, string $errorKey) {
    $this->actingAs(userWithCredits())->post('/generations', validInput($input))->assertSessionHasErrors($errorKey);

    expect(Generation::count())->toBe(0);
})->with([
    'missing prompt' => [['prompt' => ''], 'prompt'],
    'prompt too long' => [['prompt' => str_repeat('a', 4001)], 'prompt'],
    'unknown size' => [['size' => '512x512'], 'size'],
    'unknown quality' => [['quality' => 'ultra'], 'quality'],
    'too many references' => [['reference_images' => array_fill(0, 5, 'https://example.com/x.png')], 'reference_images'],
    'not a url' => [['reference_images' => ['not a url']], 'reference_images.0'],
    'not http(s)' => [['reference_images' => ['ftp://example.com/a.png']], 'reference_images.0'],
]);

it('accepts a 4000 character prompt (counted in characters, not bytes)', function () {
    $this->actingAs(userWithCredits())
        ->post('/generations', validInput(['prompt' => str_repeat('é', 4000)]))
        ->assertSessionHasNoErrors();
});

it('lists only the user\'s own generations with costs', function () {
    $mine = createGeneration($user = userWithCredits());
    createGeneration(userWithCredits());
    postWebhook(webhookEvent(remoteGeneration($mine, 'succeeded')));

    $this->actingAs($user)->get('/history')->assertInertia(fn (Assert $page) => $page
        ->component('Generations/Index')
        ->has('generations.data', 1)
        ->where('generations.data.0.id', $mine->uuid)
        ->where('generations.data.0.status', 'succeeded')
        ->where('generations.data.0.charge', '$0.3818875')
        ->where('generations.data.0.estimated_charge', '$0.4125625')
        ->where('generations.data.0.max_charge', '$0.46734375'));
});

it('shows failures in plain language with a $0.00 charge', function () {
    $generation = createGeneration($user = userWithCredits());
    postWebhook(webhookEvent(remoteGeneration($generation, 'failed')));

    $this->actingAs($user)->get('/history')->assertInertia(fn (Assert $page) => $page
        ->where('generations.data.0.status', 'failed')
        ->where('generations.data.0.charge', '$0.00')
        ->where('generations.data.0.failure_reason', 'The model could not produce an image for this prompt.'));
});

it('summarises the user\'s spend by UTC completion day', function () {
    $this->travelTo('2026-11-26 10:00:00');
    $user = userWithCredits();

    $today = createGeneration($user);
    postWebhook(webhookEvent(remoteGeneration($today, 'succeeded', ['completed_at' => '2026-11-26T00:00:05Z'])));
    $yesterday = createGeneration($user);
    postWebhook(webhookEvent(remoteGeneration($yesterday, 'succeeded', ['completed_at' => '2026-11-25T23:59:59Z'])));
    $tooOld = createGeneration($user);
    postWebhook(webhookEvent(remoteGeneration($tooOld, 'succeeded', ['completed_at' => '2026-10-27T23:59:59Z'])));
    $failed = createGeneration($user);
    postWebhook(webhookEvent(remoteGeneration($failed, 'failed', ['completed_at' => '2026-11-26T09:00:00Z'])));
    createGeneration($user); // still queued
    createGeneration(userWithCredits()); // someone else's

    $this->actingAs($user)->get('/history')->assertInertia(fn (Assert $page) => $page
        ->where('summary.charged_today', '$0.3818875')
        ->where('summary.charged_30_days', '$0.763775')
        ->where('summary.succeeded_30_days', 2)
        ->where('summary.failed_30_days', 1)
        ->where('summary.running', 1)
        ->where('summary.reserved', '$0.46734375')
        // 2 succeeded in range x docs usage (12 + 765 + 6450 + 3184 = 10411); failed ones have no tokens
        ->where('summary.tokens_30_days', [
            'total' => 20_822, 'input_text' => 24, 'input_image' => 1_530, 'output' => 12_900, 'reasoning' => 6_368,
        ])
        ->where('generations.data.0.tokens', null) // newest is still queued
        ->where('generations.data.4.tokens.total', 10_411)); // matches Pixelforge's usage.total_tokens
});

it('shows zeroed widgets for a new user', function () {
    $this->actingAs(User::factory()->create())->get('/history')->assertInertia(fn (Assert $page) => $page
        ->where('summary.charged_today', '$0.00')
        ->where('summary.charged_30_days', '$0.00')
        ->where('summary.tokens_30_days.total', 0)
        ->where('summary.running', 0));
});

it('filters history by status', function () {
    $user = userWithCredits();
    $succeeded = createGeneration($user);
    postWebhook(webhookEvent(remoteGeneration($succeeded, 'succeeded')));
    $failed = createGeneration($user);
    postWebhook(webhookEvent(remoteGeneration($failed, 'failed')));
    $running = createGeneration($user);

    foreach (['succeeded' => $succeeded, 'failed' => $failed, 'running' => $running] as $status => $expected) {
        $this->actingAs($user)->get("/history?status={$status}")->assertInertia(fn (Assert $page) => $page
            ->where('filter', $status)
            ->has('generations.data', 1)
            ->where('generations.data.0.id', $expected->uuid));
    }

    $this->actingAs($user)->get('/history')->assertInertia(fn (Assert $page) => $page->has('generations.data', 3));
    $this->actingAs($user)->get('/history?status=bogus')->assertSessionHasErrors('status');
});
