<?php

namespace App\Actions\Generations;

use App\Enums\GenerationStatus;
use App\Enums\LedgerEntryType;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\PricingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Record the generation locally FIRST (status queued, max possible charge held from the balance),
 * then hand it to a queued job that talks to Pixelforge. The local row always exists before any
 * webhook can arrive, and its uuid is the Idempotency-Key, so retries can never create a second one.
 */
class CreateGeneration
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly CostCalculator $calculator,
    ) {}

    /**
     * @param  array{prompt: string, size: string, quality: string, reference_images?: list<string>}  $input
     *
     * @throws InsufficientCredits
     */
    public function handle(User $user, array $input): Generation
    {
        $referenceImages = array_values($input['reference_images'] ?? []);

        $estimate = $this->calculator->estimate(
            $this->pricing->catalog(),
            $input['prompt'],
            $input['size'],
            $input['quality'],
            count($referenceImages),
        );

        $generation = DB::transaction(function () use ($user, $input, $referenceImages, $estimate) {
            // Serialise all balance changes for this user so two tabs can't both spend the same credits.
            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();

            $balance = $user->balanceNano();
            if ($balance < $estimate->maxChargeNano) {
                throw new InsufficientCredits($balance, $estimate->maxChargeNano);
            }

            $generation = $user->generations()->create([
                'uuid' => (string) Str::uuid(),
                'prompt' => $input['prompt'],
                'size' => $input['size'],
                'quality' => $input['quality'],
                'reference_images' => $referenceImages,
                'status' => GenerationStatus::Queued,
                'estimated_charge_nano' => $estimate->expectedChargeNano,
                'max_charge_nano' => $estimate->maxChargeNano,
            ]);

            $generation->ledgerEntries()->create([
                'user_id' => $user->id,
                'type' => LedgerEntryType::Hold,
                'amount_nano' => -$estimate->maxChargeNano,
            ]);

            return $generation;
        });

        SubmitGenerationToPixelforge::dispatch($generation);

        return $generation;
    }
}
