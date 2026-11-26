<?php

namespace App\Actions\Generations;

use App\Enums\GenerationStatus;
use App\Enums\LedgerEntryType;
use App\Jobs\StoreGenerationImage;
use App\Models\CreditLedgerEntry;
use App\Models\Generation;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\PricingCatalog;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * THE single place a generation changes status, used by the submit job, the webhook job and the
 * polling reconciler alike.
 *
 * Rules:
 *  - The row is locked (SELECT ... FOR UPDATE) for the whole transition, so concurrent webhooks /
 *    polls for the same generation are serialised.
 *  - Status only moves forward: queued -> processing -> succeeded|failed. Anything that is not a
 *    step forward (a duplicate, a late "processing" after "succeeded") is ignored. Final states are final.
 *  - Money is written exactly once, in the same transaction as the move to a final state.
 *    The DB backs this up: check constraints on generations, unique (generation_id, type) on the ledger.
 */
class ApplyGenerationUpdate
{
    public function __construct(private readonly CostCalculator $calculator) {}

    /**
     * Apply a Pixelforge generation object (from a POST/GET response or a webhook's data.object).
     * Returns true if the generation changed status.
     */
    public function fromRemote(Generation $generation, array $remote): bool
    {
        $next = GenerationStatus::tryFrom((string) ($remote['status'] ?? ''))
            ?? throw new UnexpectedValueException('Unknown Pixelforge status: '.json_encode($remote['status'] ?? null));

        $changed = DB::transaction(function () use ($generation, $remote, $next) {
            $locked = $this->lock($generation);
            $this->linkPixelforgeId($locked, $remote);

            if (! $locked->status->canMoveTo($next)) {
                $locked->save(); // may still have learned the pixelforge_id

                return false;
            }

            match ($next) {
                GenerationStatus::Processing => $this->markProcessing($locked, $remote),
                GenerationStatus::Succeeded => $this->markSucceeded($locked, $remote),
                GenerationStatus::Failed => $this->markFailed(
                    $locked,
                    (string) ($remote['error']['code'] ?? 'generation_failed'),
                    (string) ($remote['error']['message'] ?? 'The generation failed.'),
                    self::parseTime($remote['completed_at'] ?? null) ?? now(),
                ),
                GenerationStatus::Queued => null, // unreachable: nothing moves *to* queued
            };

            return true;
        });

        $generation->refresh();

        if ($changed && $generation->status === GenerationStatus::Succeeded) {
            StoreGenerationImage::dispatch($generation);
        }

        return $changed;
    }

    /**
     * Fail a generation that Pixelforge never accepted (content policy, daily limit, gave up retrying).
     * Nothing was billed by Pixelforge, so nothing is charged.
     */
    public function failBeforeAcceptance(Generation $generation, string $code, string $message): bool
    {
        $changed = DB::transaction(function () use ($generation, $code, $message) {
            $locked = $this->lock($generation);

            if ($locked->status->isFinal()) {
                return false;
            }

            $this->markFailed($locked, $code, $message, now());

            return true;
        });

        $generation->refresh();

        return $changed;
    }

    private function lock(Generation $generation): Generation
    {
        return Generation::query()->whereKey($generation->getKey())->lockForUpdate()->firstOrFail();
    }

    private function linkPixelforgeId(Generation $generation, array $remote): void
    {
        $remoteId = $remote['id'] ?? null;
        $remoteLocalId = $remote['metadata']['generation_id'] ?? null;

        if ($remoteLocalId !== null && $remoteLocalId !== $generation->uuid) {
            throw new UnexpectedValueException("Pixelforge {$remoteId} belongs to {$remoteLocalId}, not {$generation->uuid}");
        }

        if ($generation->pixelforge_id !== null && $remoteId !== null && $generation->pixelforge_id !== $remoteId) {
            throw new UnexpectedValueException("Generation {$generation->uuid} is {$generation->pixelforge_id}, got {$remoteId}");
        }

        $generation->pixelforge_id ??= $remoteId;
    }

    private function markProcessing(Generation $generation, array $remote): void
    {
        $generation->status = GenerationStatus::Processing;
        $generation->started_at = self::parseTime($remote['started_at'] ?? null) ?? now();
        $generation->save();
    }

    private function markSucceeded(Generation $generation, array $remote): void
    {
        $usage = $remote['usage'] ?? throw new UnexpectedValueException('Succeeded generation has no usage');
        $rates = $remote['rates'] ?? throw new UnexpectedValueException('Succeeded generation has no rates');
        $completedAt = self::parseTime($remote['completed_at'] ?? null)
            ?? throw new UnexpectedValueException('Succeeded generation has no completed_at');

        $usage = array_intersect_key($usage, array_flip(PricingCatalog::TOKEN_TYPES));
        $rates = array_intersect_key($rates, array_flip(PricingCatalog::TOKEN_TYPES));

        $providerCost = $this->calculator->providerCostNano($usage, $rates);
        $charge = Money::applyMarkup($providerCost);

        $generation->fill([
            'status' => GenerationStatus::Succeeded,
            'input_text_tokens' => $usage['input_text_tokens'],
            'input_image_tokens' => $usage['input_image_tokens'],
            'output_tokens' => $usage['output_tokens'],
            'reasoning_tokens' => $usage['reasoning_tokens'],
            'rates' => $rates,
            'provider_cost_nano' => $providerCost,
            'charge_nano' => $charge,
            'image_url' => $remote['image_url'] ?? null,
            'image_url_expires_at' => self::parseTime($remote['image_url_expires_at'] ?? null),
            'started_at' => $generation->started_at ?? self::parseTime($remote['started_at'] ?? null),
            'completed_at' => $completedAt,
        ])->save();

        if ($charge > $generation->max_charge_nano) {
            // Only possible if Pixelforge's rates rose between our estimate and the submission.
            Log::warning('Actual charge exceeded the held maximum', [
                'generation' => $generation->uuid, 'charge_nano' => $charge, 'max_charge_nano' => $generation->max_charge_nano,
            ]);
        }

        $this->releaseHold($generation);
        $this->ledger($generation, LedgerEntryType::Settle, -$charge);
    }

    private function markFailed(Generation $generation, string $code, string $message, Carbon $completedAt): void
    {
        $generation->fill([
            'status' => GenerationStatus::Failed,
            'provider_cost_nano' => 0,
            'charge_nano' => 0,
            'error_code' => $code,
            'error_message' => mb_substr($message, 0, 1000),
            'completed_at' => $completedAt,
        ])->save();

        $this->releaseHold($generation);
    }

    private function releaseHold(Generation $generation): void
    {
        $hold = $generation->ledgerEntries()->where('type', LedgerEntryType::Hold)->first();

        if ($hold !== null) {
            $this->ledger($generation, LedgerEntryType::Release, -$hold->amount_nano);
        }
    }

    private function ledger(Generation $generation, LedgerEntryType $type, int $amountNano): void
    {
        CreditLedgerEntry::create([
            'user_id' => $generation->user_id,
            'generation_id' => $generation->id,
            'type' => $type,
            'amount_nano' => $amountNano,
        ]);
    }

    private static function parseTime(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value)->utc() : null;
    }
}
