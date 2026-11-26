<?php

namespace App\Services\Pixelforge;

use App\Support\Money;
use InvalidArgumentException;

/**
 * The public price list from GET /v1/pricing, parsed into integers once.
 * Rates are only used for *estimates*: actual costs always use the rates stored on each generation.
 */
final class PricingCatalog
{
    public const TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    /**
     * @param  array<string, string>  $rates  dollars per 1M tokens, keyed by token type
     * @param  array<string, array<string, int>>  $outputTokens  [quality][size] => tokens
     * @param  array<string, array{min: int, max: int}>  $reasoningTokens  [quality] => range
     */
    public function __construct(
        public readonly array $rates,
        public readonly int $charactersPerTextToken,
        public readonly int $textVarianceBasisPoints,
        public readonly int $tokensPerReferenceImage,
        public readonly array $outputTokens,
        public readonly array $reasoningTokens,
    ) {}

    public static function fromApiResponse(array $json): self
    {
        if (($json['unit'] ?? null) !== 'per_1m_tokens' || ($json['currency'] ?? null) !== 'usd') {
            throw new InvalidArgumentException('Unexpected pricing unit or currency');
        }

        foreach (self::TOKEN_TYPES as $type) {
            if (! is_string($json['rates'][$type] ?? null)) {
                throw new InvalidArgumentException("Pricing is missing the rate for {$type}");
            }
        }

        $tokens = $json['tokens'];

        return new self(
            rates: array_intersect_key($json['rates'], array_flip(self::TOKEN_TYPES)),
            charactersPerTextToken: (int) $tokens['characters_per_text_token'],
            // 0.15 => 1500 basis points, parsed from its decimal text so no float math is involved.
            textVarianceBasisPoints: Money::parseDecimal((string) $tokens['text_token_variance'], 4),
            tokensPerReferenceImage: (int) $tokens['per_reference_image'],
            outputTokens: $tokens['output'],
            reasoningTokens: $tokens['reasoning'],
        );
    }

    public function outputTokensFor(string $quality, string $size): int
    {
        return (int) ($this->outputTokens[$quality][$size]
            ?? throw new InvalidArgumentException("No output token price for {$quality} {$size}"));
    }

    /** @return array{min: int, max: int} */
    public function reasoningRangeFor(string $quality): array
    {
        $range = $this->reasoningTokens[$quality]
            ?? throw new InvalidArgumentException("No reasoning token range for {$quality}");

        return ['min' => (int) $range['min'], 'max' => (int) $range['max']];
    }
}
