<?php

namespace App\Http\Presenters;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Support\Money;
use Illuminate\Support\Facades\Storage;

/** Shapes a generation for the Vue pages. Money leaves the server already formatted, never as a float. */
class GenerationPresenter
{
    public static function toArray(Generation $generation): array
    {
        $status = $generation->status;

        return [
            'id' => $generation->uuid,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_image_count' => count($generation->reference_images),
            'status' => $status->value,
            'is_final' => $status->isFinal(),
            'estimated_charge' => Money::format($generation->estimated_charge_nano),
            'max_charge' => Money::format($generation->max_charge_nano),
            'charge' => $generation->charge_nano === null ? null : Money::format($generation->charge_nano),
            'tokens' => $status === GenerationStatus::Succeeded ? [
                'input_text' => $generation->input_text_tokens,
                'input_image' => $generation->input_image_tokens,
                'output' => $generation->output_tokens,
                'reasoning' => $generation->reasoning_tokens,
                'total' => $generation->input_text_tokens + $generation->input_image_tokens
                    + $generation->output_tokens + $generation->reasoning_tokens,
            ] : null,
            'failure_reason' => $status === GenerationStatus::Failed ? self::failureReason($generation) : null,
            'image_src' => self::imageSrc($generation),
            'image_expired' => $generation->image_path === null && $generation->image_url_expires_at?->isPast(),
            'created_at' => $generation->created_at->toIso8601String(),
            'completed_at' => $generation->completed_at?->toIso8601String(),
        ];
    }

    public static function failureReason(Generation $generation): string
    {
        return match ($generation->error_code) {
            'content_policy_violation' => 'Your prompt was blocked by the content policy. Try rewording it.',
            'generation_failed' => 'The model could not produce an image for this prompt.',
            'internal_error' => 'Pixelforge had an internal error. Trying again usually works.',
            'daily_limit_exceeded' => 'The daily generation limit was reached. Try again after midnight UTC.',
            'overloaded', 'submission_failed' => 'The image service was too busy to accept this request. Please try again.',
            default => 'The generation failed'.($generation->error_message ? ': '.$generation->error_message : '.'),
        };
    }

    private static function imageSrc(Generation $generation): ?string
    {
        if ($generation->image_path !== null) {
            return Storage::disk(config('services.pixelforge.images_disk'))->url($generation->image_path);
        }

        if ($generation->image_url !== null && ! $generation->image_url_expires_at?->isPast()) {
            return $generation->image_url;
        }

        return null;
    }
}
