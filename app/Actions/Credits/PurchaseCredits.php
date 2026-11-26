<?php

namespace App\Actions\Credits;

use App\Enums\LedgerEntryType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Fake checkout: appends a purchase to the ledger. A real one would do this from a payment webhook. */
class PurchaseCredits
{
    public const PACKAGE_NANO = 5_000_000_000; // $5.00

    public function handle(User $user, int $amountNano = self::PACKAGE_NANO): void
    {
        if ($amountNano <= 0) {
            throw new InvalidArgumentException('Purchase amount must be positive');
        }

        DB::transaction(function () use ($user, $amountNano) {
            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();

            $user->ledgerEntries()->create([
                'type' => LedgerEntryType::Purchase,
                'amount_nano' => $amountNano,
            ]);
        });
    }
}
