<?php

use App\Support\Money;

it('parses Pixelforge rates into exact nanodollars per token', function (string $rate, int $nanoPerToken) {
    expect(Money::nanoPerTokenFromRatePerMillion($rate))->toBe($nanoPerToken);
})->with([
    'one dollar per 1M is 1000 nano per token' => ['1.00', 1_000],
    'text' => ['5.00', 5_000],
    'image' => ['10.00', 10_000],
    'output' => ['40.00', 40_000],
    'reasoning (fractional dollars)' => ['12.50', 12_500],
    'no decimals' => ['3', 3_000],
    'three decimals still exact' => ['0.125', 125],
    'zero' => ['0.00', 0],
]);

it('refuses rates it cannot represent exactly instead of rounding them', function (string $rate) {
    Money::nanoPerTokenFromRatePerMillion($rate);
})->with(['0.0001', '-1.00', '1e3', 'abc', '', '1.2.3'])->throws(InvalidArgumentException::class);

it('parses 9-decimal dollar strings from /v1/usage exactly', function () {
    expect(Money::nanoFromDollars('0.169080000'))->toBe(169_080_000)
        ->and(Money::nanoFromDollars('0.000000000'))->toBe(0)
        ->and(Money::nanoFromDollars('12.000000001'))->toBe(12_000_000_001);
});

it('applies the 25% markup', function () {
    expect(Money::applyMarkup(373_875_000))->toBe(467_343_750)
        ->and(Money::applyMarkup(0))->toBe(0)
        ->and(Money::applyMarkup(1_000))->toBe(1_250);
});

it('rounds fractions of a nanodollar half up, in one place', function (int $cost, int $charge) {
    expect(Money::applyMarkup($cost))->toBe($charge);
})->with([
    '1 * 1.25 = 1.25 rounds down' => [1, 1],
    '2 * 1.25 = 2.50 rounds up' => [2, 3],
    '3 * 1.25 = 3.75 rounds up' => [3, 4],
    '4 * 1.25 = 5.00 exact' => [4, 5],
    '6 * 1.25 = 7.50 rounds up' => [6, 8],
]);

it('never charges less than the provider cost', function () {
    foreach (range(0, 2000) as $cost) {
        expect(Money::applyMarkup($cost))->toBeGreaterThanOrEqual($cost);
    }
});

it('rejects a negative provider cost', function () {
    Money::applyMarkup(-1);
})->throws(InvalidArgumentException::class);

it('fails loudly on overflow', function () {
    Money::applyMarkup(PHP_INT_MAX);
})->throws(InvalidArgumentException::class);

it('formats nanodollars as exact dollars', function (int $nano, string $text) {
    expect(Money::format($nano))->toBe($text);
})->with([
    [0, '$0.00'],
    [373_875_000, '$0.373875'],
    [467_343_750, '$0.46734375'],
    [5_000_000_000, '$5.00'],
    [1, '$0.000000001'],
    [-1_250_000_000, '-$1.25'],
    [1_234_500_000_000, '$1,234.50'],
]);

it('formats nanodollars like Pixelforge cost_usd', function () {
    expect(Money::toDollarString(169_080_000))->toBe('0.169080000')
        ->and(Money::toDollarString(0))->toBe('0.000000000');
});
