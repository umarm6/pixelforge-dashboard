<?php

namespace App\Http\Requests;

/** Same rules as submitting, except an empty prompt is allowed (the estimate updates as you type). */
class EstimateGenerationRequest extends GenerationRequest
{
    public function rules(): array
    {
        return ['prompt' => ['nullable', 'string', 'max:'.self::MAX_PROMPT_CHARACTERS]] + parent::rules();
    }
}
