<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * All money in this app is an integer number of nanodollars (1 nano = $0.000000001).
 *
 * Why nanodollars: Pixelforge rates are "$X.XX per 1M tokens", so the cost of one token is
 * X.XX / 1,000,000 dollars = X.XX * 1000 nanodollars, which is always a whole number. Provider
 * costs are therefore exact integers and never need rounding. /v1/usage reports cost_usd with
 * exactly 9 decimals, i.e. nanodollars, so our numbers can be compared to it exactly.
 */
final class Money
{
    public const NANOS_PER_DOLLAR = 1_000_000_000;

    /** Our markup on top of Pixelforge's cost: 25%. */
    public const MARKUP_PERCENT = 25;

    /**
     * Parse a non-negative decimal string ("12.50", "0.373875000") into an integer scaled by 10^$scale.
     * Throws if the value has more decimals than $scale can represent exactly: we prefer a loud
     * failure over silently rounding a price.
     */
    public static function parseDecimal(string $value, int $scale): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', $value, $m)) {
            throw new InvalidArgumentException("Not a non-negative decimal: '{$value}'");
        }

        $fraction = rtrim($m[2] ?? '', '0');
        if (strlen($fraction) > $scale) {
            throw new InvalidArgumentException("'{$value}' has more than {$scale} decimal places");
        }

        $digits = ltrim($m[1].str_pad($fraction, $scale, '0'), '0');

        return $digits === '' ? 0 : self::toIntOrFail($digits);
    }

    /**
     * Nanodollars per token for a rate given in dollars per 1,000,000 tokens.
     * "12.50" per 1M => 0.0000125 dollars per token => 12,500 nanodollars per token.
     */
    public static function nanoPerTokenFromRatePerMillion(string $ratePerMillion): int
    {
        // dollars/1M tokens * 1e9 nano/dollar / 1e6 = rate * 1000 nano per token => scale 3.
        return self::parseDecimal($ratePerMillion, 3);
    }

    /** Parse a dollar amount such as "0.169080000" into nanodollars. */
    public static function nanoFromDollars(string $dollars): int
    {
        return self::parseDecimal($dollars, 9);
    }

    /**
     * Price we charge the user for a given provider cost: cost + 25%.
     *
     * THE rounding rule of this app (the only place money is rounded): the markup is applied once,
     * to the total provider cost of a generation, and any fraction of a nanodollar is rounded
     * half up. Since cost * 125 / 100 = cost * 5 / 4, the fraction can only be .00, .25, .50 or .75 nano.
     */
    public static function applyMarkup(int $providerCostNano): int
    {
        if ($providerCostNano < 0) {
            throw new InvalidArgumentException('Provider cost cannot be negative');
        }

        $numerator = self::multiplyOrFail($providerCostNano, 100 + self::MARKUP_PERCENT);

        // Integer round-half-up division by 100.
        return intdiv($numerator + 50, 100);
    }

    public static function multiplyOrFail(int $a, int $b): int
    {
        $result = $a * $b;
        if (! is_int($result)) {
            throw new InvalidArgumentException('Money overflow');
        }

        return $result;
    }

    /**
     * Human-readable dollars, exact (no rounding): trailing zeros are trimmed, but at least 2 decimals are kept.
     * 373875000 => "$0.373875", 0 => "$0.00", 5000000000 => "$5.00".
     */
    public static function format(int $nano): string
    {
        $sign = $nano < 0 ? '-' : '';
        $abs = abs($nano);
        $dollars = intdiv($abs, self::NANOS_PER_DOLLAR);
        $fraction = rtrim(str_pad((string) ($abs % self::NANOS_PER_DOLLAR), 9, '0', STR_PAD_LEFT), '0');
        $fraction = str_pad($fraction, 2, '0');

        return $sign.'$'.number_format($dollars).'.'.$fraction;
    }

    /** Exact 9-decimal dollar string, the same format as Pixelforge's cost_usd. */
    public static function toDollarString(int $nano): string
    {
        $sign = $nano < 0 ? '-' : '';
        $abs = abs($nano);

        return $sign.intdiv($abs, self::NANOS_PER_DOLLAR).'.'.str_pad((string) ($abs % self::NANOS_PER_DOLLAR), 9, '0', STR_PAD_LEFT);
    }

    private static function toIntOrFail(string $digits): int
    {
        if (strlen($digits) > 18) {
            throw new InvalidArgumentException('Money overflow');
        }

        return (int) $digits;
    }
}
