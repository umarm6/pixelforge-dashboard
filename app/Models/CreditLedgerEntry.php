<?php

namespace App\Models;

use App\Enums\LedgerEntryType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only: entries are never updated or deleted. */
class CreditLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => LedgerEntryType::class,
            'amount_nano' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries are append-only'));
        static::deleting(fn () => throw new LogicException('Ledger entries are append-only'));
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
