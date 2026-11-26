<?php

namespace App\Services\Pixelforge;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Current price list for estimates, read from GET /v1/pricing (never hardcoded).
 * Cached for 10 minutes; if Pixelforge is unreachable we fall back to the last price list we saw.
 */
class PricingService
{
    private const FRESH_KEY = 'pixelforge.pricing.fresh';

    private const LAST_KNOWN_KEY = 'pixelforge.pricing.last_known';

    public function __construct(private readonly PixelforgeClient $client) {}

    public function catalog(): PricingCatalog
    {
        $json = Cache::get(self::FRESH_KEY);

        if ($json === null) {
            try {
                $json = $this->client->pricing();
                PricingCatalog::fromApiResponse($json); // validate before caching
                Cache::put(self::FRESH_KEY, $json, now()->addMinutes(10));
                Cache::forever(self::LAST_KNOWN_KEY, $json);
            } catch (Throwable $e) {
                $json = Cache::get(self::LAST_KNOWN_KEY) ?? throw $e;
                report($e);
            }
        }

        return PricingCatalog::fromApiResponse($json);
    }
}
