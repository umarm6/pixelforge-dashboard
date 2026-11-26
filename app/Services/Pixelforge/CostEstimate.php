<?php

namespace App\Services\Pixelforge;

/** What a generation will probably cost, and the most it can possibly cost. All amounts in nanodollars. */
final class CostEstimate
{
    public function __construct(
        public readonly int $textTokensEstimate,
        public readonly int $textTokensMax,
        public readonly int $imageTokens,
        public readonly int $outputTokens,
        public readonly int $reasoningTokensExpected,
        public readonly int $reasoningTokensMax,
        public readonly int $expectedProviderCostNano,
        public readonly int $maxProviderCostNano,
        public readonly int $expectedChargeNano,
        public readonly int $maxChargeNano,
    ) {}
}
