<?php

use App\Services\Pixelforge\CostCalculator;

it('matches the docs worked example: high, 1536x1024, 400 chars, 2 reference images', function () {
    $estimate = (new CostCalculator)->estimate(pricingCatalog(), str_repeat('a', 400), '1536x1024', 'high', 2);

    expect($estimate->textTokensEstimate)->toBe(100)
        ->and($estimate->textTokensMax)->toBe(115)
        ->and($estimate->imageTokens)->toBe(1_530)
        ->and($estimate->outputTokens)->toBe(6_450)
        ->and($estimate->reasoningTokensMax)->toBe(8_000)
        // 0.000575 + 0.0153 + 0.258 + 0.1 = 0.373875000 USD before markup
        ->and($estimate->maxProviderCostNano)->toBe(373_875_000)
        ->and($estimate->maxChargeNano)->toBe(467_343_750);
});

it('computes the expected cost with the estimated text tokens and the midpoint of reasoning', function () {
    $estimate = (new CostCalculator)->estimate(pricingCatalog(), str_repeat('a', 400), '1536x1024', 'high', 2);

    // text 100*5000 + image 1530*10000 + output 6450*40000 + reasoning 4500*12500
    expect($estimate->reasoningTokensExpected)->toBe(4_500)
        ->and($estimate->expectedProviderCostNano)->toBe(500_000 + 15_300_000 + 258_000_000 + 56_250_000)
        ->and($estimate->expectedChargeNano)->toBe(412_562_500)
        ->and($estimate->expectedChargeNano)->toBeLessThanOrEqual($estimate->maxChargeNano);
});

it('counts unicode characters, not bytes, and rounds text tokens up', function () {
    $calculator = new CostCalculator;

    // 5 characters (but 15 bytes) => ceil(5/4) = 2 tokens, max ceil(2 * 1.15) = 3
    $estimate = $calculator->estimate(pricingCatalog(), '日本語の絵', '1024x1024', 'low', 0);

    expect($estimate->textTokensEstimate)->toBe(2)
        ->and($estimate->textTokensMax)->toBe(3);
});

it('uses exact output tokens for every quality and size', function (string $quality, string $size, int $tokens) {
    $estimate = (new CostCalculator)->estimate(pricingCatalog(), 'x', $size, $quality, 0);

    expect($estimate->outputTokens)->toBe($tokens);
})->with([
    ['low', '1024x1024', 280], ['low', '1536x1024', 420], ['low', '1024x1536', 420],
    ['medium', '1024x1024', 1_100], ['medium', '1536x1024', 1_650], ['medium', '1024x1536', 1_650],
    ['high', '1024x1024', 4_300], ['high', '1536x1024', 6_450], ['high', '1024x1536', 6_450],
]);

it('computes the exact actual cost from usage and the generation\'s own rates', function () {
    // The succeeded generation example from the docs.
    $cost = (new CostCalculator)->providerCostNano(
        ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6_450, 'reasoning_tokens' => 3_184],
        ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'],
    );

    expect($cost)->toBe(305_510_000); // $0.305510000
});

it('uses the rates stored on the generation, not the current price list', function () {
    $usage = ['input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 1];

    $cost = (new CostCalculator)->providerCostNano($usage, [
        'input_text_tokens' => '7.25', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '0.01',
    ]);

    expect($cost)->toBe(7_250 + 10);
});

it('fails loudly on missing or invalid usage', function (array $usage) {
    (new CostCalculator)->providerCostNano($usage, pricingJson()['rates']);
})->with([
    'missing type' => [['input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 0]],
    'negative' => [['input_text_tokens' => -1, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0]],
    'float' => [['input_text_tokens' => 1.5, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0]],
])->throws(InvalidArgumentException::class);
