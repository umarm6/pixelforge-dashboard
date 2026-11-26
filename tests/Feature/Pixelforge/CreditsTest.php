<?php

use App\Enums\LedgerEntryType;
use App\Models\CreditLedgerEntry;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\QueryException;

it('adds $5 of credits with the fake buy button', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post('/credits')->assertRedirect();

    expect($user->balanceNano())->toBe(5_000_000_000)
        ->and($user->ledgerEntries()->sole()->type)->toBe(LedgerEntryType::Purchase);
});

it('keeps the ledger append-only', function () {
    $user = userWithCredits();
    $entry = $user->ledgerEntries()->first();

    expect(fn () => $entry->update(['amount_nano' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class);
});

it('nets to exactly the actual charge after success', function () {
    $generation = createGeneration();
    postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded')));

    $entries = $generation->ledgerEntries()->orderBy('id')->pluck('amount_nano', 'type')->all();

    expect($entries)->toBe([
        'hold' => -467_343_750,
        'release' => 467_343_750,
        'settle' => -DOCS_CHARGE_NANO,
    ])->and(array_sum($entries))->toBe(-DOCS_CHARGE_NANO);
});

describe('database guards (a bug elsewhere fails loudly instead of recording wrong money)', function () {
    it('refuses a second settle for the same generation', function () {
        $generation = createGeneration();
        postWebhook(webhookEvent(remoteGeneration($generation, 'succeeded')));

        CreditLedgerEntry::create([
            'user_id' => $generation->user_id, 'generation_id' => $generation->id,
            'type' => LedgerEntryType::Settle, 'amount_nano' => -1,
        ]);
    })->throws(QueryException::class);

    it('refuses a charge on a failed generation', function () {
        $generation = createGeneration();

        $generation->forceFill(['status' => 'failed', 'charge_nano' => 1, 'provider_cost_nano' => 0])->save();
    })->throws(QueryException::class);

    it('refuses a charge below the provider cost', function () {
        $generation = createGeneration();

        Generation::whereKey($generation->id)->update([
            'status' => 'succeeded', 'charge_nano' => 1, 'provider_cost_nano' => 2,
            'output_tokens' => 1, 'rates' => '{}', 'completed_at' => now(),
        ]);
    })->throws(QueryException::class);

    it('refuses a negative purchase', function () {
        CreditLedgerEntry::create(['user_id' => User::factory()->create()->id, 'type' => LedgerEntryType::Purchase, 'amount_nano' => -5]);
    })->throws(QueryException::class);

    it('refuses costs on a generation that is not final', function () {
        $generation = createGeneration();

        $generation->forceFill(['charge_nano' => 5, 'provider_cost_nano' => 4])->save();
    })->throws(QueryException::class);
});
