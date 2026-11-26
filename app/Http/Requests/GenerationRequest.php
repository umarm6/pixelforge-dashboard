<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Mirrors Pixelforge's own limits so invalid requests are caught before they reach the API. */
class GenerationRequest extends FormRequest
{
    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];

    public const QUALITIES = ['low', 'medium', 'high'];

    public const MAX_PROMPT_CHARACTERS = 4000;

    public const MAX_REFERENCE_IMAGES = 4;

    protected function prepareForValidation(): void
    {
        // The form always posts 4 URL inputs; ignore the empty ones.
        $urls = array_filter(
            (array) $this->input('reference_images', []),
            fn ($url) => is_string($url) && trim($url) !== '',
        );

        $this->merge(['reference_images' => array_values(array_map('trim', $urls))]);
    }

    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:'.self::MAX_PROMPT_CHARACTERS],
            'size' => ['required', Rule::in(self::SIZES)],
            'quality' => ['required', Rule::in(self::QUALITIES)],
            'reference_images' => ['array', 'max:'.self::MAX_REFERENCE_IMAGES],
            'reference_images.*' => ['url:http,https', 'max:2048', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            'reference_images.max' => 'You can add at most 4 reference images.',
            'reference_images.*.url' => 'Each reference image must be an http(s) URL.',
            'reference_images.*.distinct' => 'This reference image is listed twice.',
        ];
    }
}
