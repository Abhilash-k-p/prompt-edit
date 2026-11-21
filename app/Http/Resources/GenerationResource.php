<?php

namespace App\Http\Resources;

use App\Models\Generation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Generation
 */
class GenerationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'reference_images' => $this->reference_images,

            // Money as exact decimal strings; the frontend formats for display.
            'estimated_cost_min' => $this->estimated_cost_min,
            'estimated_cost_max' => $this->estimated_cost_max,
            'provider_cost' => $this->provider_cost,
            'user_charge' => $this->user_charge,

            'tokens' => $this->when($this->status === Generation::STATUS_SUCCEEDED, fn () => [
                'input_text' => $this->input_text_tokens,
                'input_image' => $this->input_image_tokens,
                'output' => $this->output_tokens,
                'reasoning' => $this->reasoning_tokens,
                'total' => $this->total_tokens,
            ]),

            'image_url' => $this->image_url,
            'image_expired' => $this->imageExpired(),
            'error' => $this->error,

            'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
