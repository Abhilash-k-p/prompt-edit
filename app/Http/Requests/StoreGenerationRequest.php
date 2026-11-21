<?php

namespace App\Http\Requests;

use App\Models\Generation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGenerationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:' . Generation::MAX_PROMPT_LENGTH],
            'size' => ['required', Rule::in(Generation::SIZES)],
            'quality' => ['required', Rule::in(Generation::QUALITIES)],
            'reference_images' => ['array', 'max:' . Generation::MAX_REFERENCE_IMAGES],
            'reference_images.*' => ['url', 'max:2048'],
        ];
    }

    /**
     * Normalise reference images to a clean list of non-empty URLs.
     *
     * @return array<int, string>
     */
    public function referenceImages(): array
    {
        return collect($this->input('reference_images', []))
            ->filter(fn ($url) => is_string($url) && trim($url) !== '')
            ->map(fn (string $url) => trim($url))
            ->values()
            ->all();
    }
}
