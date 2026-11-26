<?php

use App\Actions\Credits\PurchaseCredits;
use App\Actions\Generations\CreateGeneration;
use App\Jobs\StoreGenerationImage;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\PricingCatalog;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/** The real /v1/pricing response, as captured from the API. */
function pricingJson(): array
{
    return json_decode(file_get_contents(__DIR__.'/Fixtures/pricing.json'), true);
}

function pricingCatalog(): PricingCatalog
{
    return PricingCatalog::fromApiResponse(pricingJson());
}

const PF = 'https://pixelforge.test/v1/';

/** Fake only the jobs that talk to the outside world; webhook processing still runs (sync queue). */
function fakeOutboundJobs(): void
{
    Queue::fake([SubmitGenerationToPixelforge::class, StoreGenerationImage::class]);
}

function fakePricing(): void
{
    Http::fake([PF.'pricing' => Http::response(pricingJson())]);
}

function userWithCredits(int $nano = 10_000_000_000, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    app(PurchaseCredits::class)->handle($user, $nano);

    return $user;
}

/**
 * A generation created exactly like the app does it (row + hold), without contacting Pixelforge.
 * Default: the docs' worked example (high, 1536x1024, 400 chars, 2 reference images).
 */
function createGeneration(?User $user = null, array $input = []): Generation
{
    fakeOutboundJobs();
    fakePricing();

    return app(CreateGeneration::class)->handle($user ?? userWithCredits(), $input + [
        'prompt' => str_repeat('a', 400),
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
    ]);
}

/** A Pixelforge generation object, as returned by the API and embedded in webhooks. */
function remoteGeneration(Generation $generation, string $status, array $overrides = []): array
{
    $base = [
        'id' => $generation->pixelforge_id ?? 'gen_'.substr(md5($generation->uuid), 0, 26),
        'object' => 'generation',
        'status' => $status,
        'prompt' => $generation->prompt,
        'size' => $generation->size,
        'quality' => $generation->quality,
        'reference_images' => $generation->reference_images,
        'metadata' => ['generation_id' => $generation->uuid],
        'image_url' => null,
        'image_url_expires_at' => null,
        'usage' => null,
        'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
        'error' => null,
        'created_at' => '2026-11-04T14:03:11Z',
        'started_at' => $status === 'queued' ? null : '2026-11-04T14:03:14Z',
        'completed_at' => null,
    ];

    if ($status === 'succeeded') {
        // The docs' example usage: provider cost $0.305510000, charge $0.3818875.
        $base['usage'] = ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3184, 'total_tokens' => 10411];
        $base['image_url'] = 'https://pixelforge.test/images/'.$base['id'].'.png?expires=1&signature=x';
        $base['image_url_expires_at'] = now()->addDay()->toIso8601ZuluString();
        $base['completed_at'] = '2026-11-04T14:03:29Z';
    }

    if ($status === 'failed') {
        $base['error'] = ['code' => 'generation_failed', 'message' => 'The model could not produce an image.'];
        $base['completed_at'] = '2026-11-04T14:03:29Z';
    }

    return array_replace($base, $overrides);
}

function webhookEvent(array $generationObject, ?string $eventId = null, ?string $type = null): array
{
    return [
        'id' => $eventId ?? 'evt_'.bin2hex(random_bytes(8)),
        'object' => 'event',
        'type' => $type ?? 'generation.'.$generationObject['status'],
        'created_at' => now()->toIso8601ZuluString(),
        'data' => ['object' => $generationObject],
    ];
}

/** POST a webhook with a valid Pixelforge-Signature over the exact raw body. */
function postWebhook(array $event, ?string $signature = null, ?string $rawBody = null): TestResponse
{
    $body = $rawBody ?? json_encode($event);
    $signature ??= WebhookSignature::sign($body, 'whsec_test_secret', now()->getTimestamp());

    return test()->call('POST', '/webhooks/pixelforge', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => $signature,
    ], $body);
}

/** Docs example usage => 305,510,000 nano provider cost => 381,887,500 nano charge. */
const DOCS_PROVIDER_COST_NANO = 305_510_000;
const DOCS_CHARGE_NANO = 381_887_500;
