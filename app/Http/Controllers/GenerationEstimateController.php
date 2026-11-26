<?php

namespace App\Http\Controllers;

use App\Http\Requests\EstimateGenerationRequest;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\PricingService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;

/** Live price preview for the generate form. The math lives in CostCalculator, never in the browser. */
class GenerationEstimateController extends Controller
{
    public function __invoke(EstimateGenerationRequest $request, PricingService $pricing, CostCalculator $calculator): JsonResponse
    {
        $input = $request->validated();

        $estimate = $calculator->estimate(
            $pricing->catalog(),
            (string) ($input['prompt'] ?? ''),
            $input['size'],
            $input['quality'],
            count($input['reference_images'] ?? []),
        );

        $balance = $request->user()->balanceNano();

        return response()->json([
            'expected_charge' => Money::format($estimate->expectedChargeNano),
            'max_charge' => Money::format($estimate->maxChargeNano),
            'can_afford' => $balance >= $estimate->maxChargeNano,
            'tokens' => [
                'input_text' => ['estimate' => $estimate->textTokensEstimate, 'max' => $estimate->textTokensMax],
                'input_image' => $estimate->imageTokens,
                'output' => $estimate->outputTokens,
                'reasoning' => ['expected' => $estimate->reasoningTokensExpected, 'max' => $estimate->reasoningTokensMax],
            ],
        ]);
    }
}
