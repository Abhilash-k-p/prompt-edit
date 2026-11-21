<?php

namespace Database\Factories;

use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    protected $model = Generation::class;

    public function definition(): array
    {
        $id = (string) Str::orderedUuid();

        return [
            'id' => $id,
            'idempotency_key' => $id,
            'user_id' => User::factory(),
            'pixelforge_id' => 'gen_'.strtoupper(Str::random(26)),
            'status' => Generation::STATUS_PROCESSING,
            'prompt' => 'A lighthouse on a cliff at dawn',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'metadata' => ['local_id' => $id],
            'estimated_cost_min' => '0.050000000',
            'estimated_cost_max' => '0.150000000',
            'queued_at' => now(),
        ];
    }

    public function queued(): static
    {
        return $this->state(fn () => ['status' => Generation::STATUS_QUEUED, 'pixelforge_id' => null]);
    }
}
