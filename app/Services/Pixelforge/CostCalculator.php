<?php

namespace App\Services\Pixelforge;

use App\Support\Money;
use InvalidArgumentException;

/**
 * Pure money math. No I/O, no floats, fully unit tested.
 *
 *   provider cost = sum over token types of (tokens * nanodollars per token)
 *   user charge   = Money::applyMarkup(provider cost)
 */
final class CostCalculator
{
    /**
     * Estimate before submitting.
     *  - image and output tokens are exact;
     *  - text tokens: ceil(chars / 4), real value within +-15%  => max = ceil(estimate * 1.15);
     *  - reasoning tokens: somewhere in min..max for the quality => expected = midpoint, max = max.
     */
    public function estimate(
        PricingCatalog $catalog,
        string $prompt,
        string $size,
        string $quality,
        int $referenceImageCount,
    ): CostEstimate {
        $characters = mb_strlen($prompt, 'UTF-8');
        $textEstimate = intdiv($characters + $catalog->charactersPerTextToken - 1, $catalog->charactersPerTextToken);
        $textMax = self::ceilDiv($textEstimate * (10_000 + $catalog->textVarianceBasisPoints), 10_000);

        $imageTokens = $referenceImageCount * $catalog->tokensPerReferenceImage;
        $outputTokens = $catalog->outputTokensFor($quality, $size);
        $reasoning = $catalog->reasoningRangeFor($quality);
        $reasoningExpected = intdiv($reasoning['min'] + $reasoning['max'], 2);

        $expected = $this->providerCostNano([
            'input_text_tokens' => $textEstimate,
            'input_image_tokens' => $imageTokens,
            'output_tokens' => $outputTokens,
            'reasoning_tokens' => $reasoningExpected,
        ], $catalog->rates);

        $max = $this->providerCostNano([
            'input_text_tokens' => $textMax,
            'input_image_tokens' => $imageTokens,
            'output_tokens' => $outputTokens,
            'reasoning_tokens' => $reasoning['max'],
        ], $catalog->rates);

        return new CostEstimate(
            textTokensEstimate: $textEstimate,
            textTokensMax: $textMax,
            imageTokens: $imageTokens,
            outputTokens: $outputTokens,
            reasoningTokensExpected: $reasoningExpected,
            reasoningTokensMax: $reasoning['max'],
            expectedProviderCostNano: $expected,
            maxProviderCostNano: $max,
            expectedChargeNano: Money::applyMarkup($expected),
            maxChargeNano: Money::applyMarkup($max),
        );
    }

    /**
     * Exact provider cost from a generation's usage and its own fixed rates. Never rounds.
     *
     * @param  array<string, int>  $usage  token counts keyed by token type
     * @param  array<string, string>  $rates  dollars per 1M tokens keyed by token type
     */
    public function providerCostNano(array $usage, array $rates): int
    {
        $total = 0;

        foreach (PricingCatalog::TOKEN_TYPES as $type) {
            if (! array_key_exists($type, $usage) || ! array_key_exists($type, $rates)) {
                throw new InvalidArgumentException("Missing {$type} in usage or rates");
            }

            $tokens = $usage[$type];
            if (! is_int($tokens) || $tokens < 0) {
                throw new InvalidArgumentException("Invalid token count for {$type}");
            }

            $total += Money::multiplyOrFail($tokens, Money::nanoPerTokenFromRatePerMillion((string) $rates[$type]));
        }

        return $total;
    }

    private static function ceilDiv(int $numerator, int $denominator): int
    {
        return intdiv($numerator + $denominator - 1, $denominator);
    }
}
