<?php

use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

function succeededOn(string $completedAt, ?User $user = null): Generation
{
    $generation = createGeneration($user);
    postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded', ['completed_at' => $completedAt])));

    return $generation->fresh();
}

it('is only visible to operators', function () {
    $this->actingAs(userWithCredits())->get('/admin/report')->assertForbidden();
    $this->actingAs(userWithCredits(attributes: ['email' => 'admin@example.com']))->get('/admin/report')->assertOk();
});

it('reports spend, provider cost and profit per UTC completion day and per user', function () {
    $this->travelTo('2026-11-05 12:00:00');
    $alice = userWithCredits(attributes: ['name' => 'Alice']);
    succeededOn('2026-11-04T23:59:59Z', $alice);
    succeededOn('2026-11-05T00:00:01Z', $alice);
    $failed = createGeneration($alice);
    postWebhook(webhookEvent(remoteGeneration($failed, 'failed')));

    $admin = userWithCredits(attributes: ['email' => 'admin@example.com']);

    $this->actingAs($admin)->get('/admin/report?start=2026-11-01&end=2026-11-05')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Report')
        ->has('daily', 2)
        ->where('daily.0.date', '2026-11-05')
        ->where('daily.0.generations', 1)
        ->where('daily.0.provider_cost_usd', '0.305510000')
        ->where('daily.1.date', '2026-11-04')
        ->where('totals.generations', 2)
        ->where('totals.charge', '$0.763775')          // 2 * 0.3818875
        ->where('totals.provider_cost', '$0.61102')    // 2 * 0.30551
        ->where('totals.profit', '$0.152755')
        ->has('perUser', 1)
        ->where('perUser.0.name', 'Alice'));
});

it('verifies provider costs against /v1/usage', function () {
    succeededOn('2026-11-04T10:00:00Z');

    Http::fake([PF.'usage*' => Http::response([
        'object' => 'usage', 'start_date' => '2026-11-04', 'end_date' => '2026-11-04',
        'data' => [['date' => '2026-11-04', 'generations' => 1, 'input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3184, 'cost_usd' => '0.305510000']],
        'total' => ['generations' => 1, 'cost_usd' => '0.305510000'],
    ])]);

    $this->artisan('pixelforge:verify-usage --start=2026-11-04 --end=2026-11-04')
        ->expectsOutputToContain('All days match')
        ->assertSuccessful();
});

it('fails loudly when /v1/usage disagrees by even one nanodollar', function () {
    succeededOn('2026-11-04T10:00:00Z');

    Http::fake([PF.'usage*' => Http::response([
        'object' => 'usage', 'start_date' => '2026-11-04', 'end_date' => '2026-11-04',
        'data' => [['date' => '2026-11-04', 'generations' => 1, 'input_text_tokens' => 0, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0, 'cost_usd' => '0.305510001']],
        'total' => ['generations' => 1, 'cost_usd' => '0.305510001'],
    ])]);

    $this->artisan('pixelforge:verify-usage --start=2026-11-04 --end=2026-11-04')
        ->expectsOutputToContain('MISMATCH')
        ->assertFailed();
});
