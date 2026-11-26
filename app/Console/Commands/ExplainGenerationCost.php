<?php

namespace App\Console\Commands;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PricingCatalog;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * Shows, line by line, how a generation's charge was calculated, and re-checks it against what
 * Pixelforge itself reports for that generation (GET /v1/generations/{id}).
 */
class ExplainGenerationCost extends Command
{
    protected $signature = 'pixelforge:explain-cost
        {generation? : Our uuid or the Pixelforge gen_ id (default: the latest finished generation)}
        {--offline : Do not call Pixelforge, only show what we stored}';

    protected $description = 'Show the estimate, the exact cost math and the markup for one generation, and verify it against Pixelforge';

    public function handle(CostCalculator $calculator, PixelforgeClient $client): int
    {
        $generation = $this->findGeneration();
        if ($generation === null) {
            $this->error('Generation not found.');

            return self::FAILURE;
        }

        $this->info("Generation {$generation->uuid} ({$generation->pixelforge_id}) · {$generation->quality} {$generation->size} · ".count($generation->reference_images).' reference image(s) · '.mb_strlen($generation->prompt).' prompt characters');
        $this->line("Status: {$generation->status->value}");
        $this->newLine();
        $this->line('Shown before submitting (estimate, incl. 25% markup):');
        $this->line('  expected  '.Money::format($generation->estimated_charge_nano));
        $this->line('  maximum   '.Money::format($generation->max_charge_nano).'   (held from the balance while running)');
        $this->newLine();

        if ($generation->status === GenerationStatus::Failed) {
            $this->line("Failed ({$generation->error_code}): provider cost ".Money::format($generation->provider_cost_nano).', charged '.Money::format($generation->charge_nano));

            return $generation->charge_nano === 0 && $generation->provider_cost_nano === 0 ? self::SUCCESS : self::FAILURE;
        }

        if ($generation->status !== GenerationStatus::Succeeded) {
            $this->warn('Not finished yet: there is no actual cost to explain.');

            return self::SUCCESS;
        }

        $usage = [
            'input_text_tokens' => $generation->input_text_tokens,
            'input_image_tokens' => $generation->input_image_tokens,
            'output_tokens' => $generation->output_tokens,
            'reasoning_tokens' => $generation->reasoning_tokens,
        ];

        $rows = [];
        foreach (PricingCatalog::TOKEN_TYPES as $type) {
            $nanoPerToken = Money::nanoPerTokenFromRatePerMillion($generation->rates[$type]);
            $rows[] = [$type, number_format($usage[$type]), '$'.$generation->rates[$type].' / 1M', number_format($nanoPerToken).' nano', Money::toDollarString($usage[$type] * $nanoPerToken)];
        }
        $this->table(['Token type', 'Tokens (actual)', 'Rate (this generation)', 'Per token', 'Cost USD'], $rows);

        $recomputedCost = $calculator->providerCostNano($usage, $generation->rates);
        $recomputedCharge = Money::applyMarkup($recomputedCost);
        $exactTimes125 = $recomputedCost * 125;

        $this->line('Pixelforge cost   '.Money::toDollarString($recomputedCost));
        $this->line('× 1.25            '.intdiv($exactTimes125, 100).'.'.str_pad((string) ($exactTimes125 % 100), 2, '0', STR_PAD_LEFT).' nano (exact)');
        $this->line('Charged (½ up)    '.Money::toDollarString($recomputedCharge).'  = '.Money::format($recomputedCharge));
        $this->line('Profit            '.Money::toDollarString($recomputedCharge - $recomputedCost));
        $this->newLine();

        $ok = $this->check('Stored provider cost equals the recomputed cost', $generation->provider_cost_nano === $recomputedCost);
        $ok = $this->check('Stored charge equals cost + 25% (rounded half up)', $generation->charge_nano === $recomputedCharge) && $ok;
        $ok = $this->check('Ledger: charged exactly once', $generation->ledgerEntries()->where('type', 'settle')->sum('amount_nano') == -$recomputedCharge
            && $generation->ledgerEntries()->where('type', 'settle')->count() === 1) && $ok;
        $this->line('  (actual charge '.($recomputedCharge <= $generation->max_charge_nano ? 'is within' : 'EXCEEDS').' the maximum shown up front)');

        if (! $this->option('offline')) {
            $remote = $client->getGeneration($generation->pixelforge_id);
            $remoteUsage = array_intersect_key($remote['usage'] ?? [], $usage);
            $ok = $this->check('Tokens match Pixelforge', $remoteUsage == $usage) && $ok;
            $ok = $this->check('Rates match Pixelforge', array_intersect_key($remote['rates'] ?? [], $usage) == $generation->rates) && $ok;
            $ok = $this->check('Pixelforge total_tokens = sum of our token columns', ($remote['usage']['total_tokens'] ?? null) === array_sum($usage)) && $ok;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function findGeneration(): ?Generation
    {
        $id = $this->argument('generation');

        if ($id === null) {
            return Generation::whereIn('status', ['succeeded', 'failed'])->latest('completed_at')->first();
        }

        return Generation::where('pixelforge_id', $id)
            ->when(preg_match('/^[0-9a-f-]{36}$/i', $id), fn ($q) => $q->orWhere('uuid', $id))
            ->first();
    }

    private function check(string $label, bool $passed): bool
    {
        $passed ? $this->line("  <info>✓</info> {$label}") : $this->line("  <error>✗ {$label}</error>");

        return $passed;
    }
}
