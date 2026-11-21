<?php

namespace App\Services\Pixelforge;

use App\Support\Money;
use Illuminate\Support\Facades\Cache;

/**
 * Pricing maths. Two jobs:
 *   1. Up-front estimate range shown before the user submits (and held against their balance).
 *   2. The exact provider cost + user charge recorded once a generation settles.
 *
 * Correctness note: provider cost is computed as sum(tokens * rate) / 1_000_000 with no rounding
 * before the final divide, so summing per-generation costs over a day equals Pixelforge's
 * GET /v1/usage figure (which sums the day's tokens then multiplies).
 */
class Pricing
{
    private const TOKEN_TYPES = [
        'input_text_tokens',
        'input_image_tokens',
        'output_tokens',
        'reasoning_tokens',
    ];

    /**
     * Bundled copy of GET /v1/pricing. Used as a fallback when the live endpoint is unreachable so
     * estimates never break; the live response (when available) is cached and preferred.
     */
    public const DEFAULTS = [
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'tokens' => [
            'characters_per_text_token' => 4,
            'text_token_variance' => 0.15,
            'per_reference_image' => 765,
            'output' => [
                'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
            ],
            'reasoning' => [
                'low' => ['min' => 0, 'max' => 500],
                'medium' => ['min' => 200, 'max' => 2000],
                'high' => ['min' => 1000, 'max' => 8000],
            ],
        ],
    ];

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly string $markup,
    ) {}

    /**
     * Rates + token tables, preferring a cached live copy of GET /v1/pricing.
     *
     * @return array<string, mixed>
     */
    public function tables(): array
    {
        return Cache::remember('pixelforge.pricing', now()->addHour(), function () {
            try {
                $live = $this->client->pricing();

                // Keep rates as strings (the API returns decimal strings) and only trust a
                // well-formed payload; otherwise fall back to the bundled defaults.
                if (isset($live['rates'], $live['tokens'])) {
                    return ['rates' => $live['rates'], 'tokens' => $live['tokens']];
                }
            } catch (\Throwable) {
                // fall through to defaults
            }

            return self::DEFAULTS;
        });
    }

    /**
     * @return array<string, string> rates keyed by token type (USD per 1M tokens)
     */
    public function rates(): array
    {
        return $this->tables()['rates'];
    }

    /**
     * Estimate the user-facing cost range for a prospective generation. The only large unknown is
     * reasoning tokens (a quality-based range); text tokens carry a ±variance.
     *
     * @return array{min: string, max: string} user charges (what the user will pay)
     */
    public function estimate(string $prompt, string $size, string $quality, int $referenceImageCount): array
    {
        $tables = $this->tables();
        $rates = $tables['rates'];
        $t = $tables['tokens'];

        $nominalText = (int) ceil(mb_strlen($prompt) / $t['characters_per_text_token']);
        $variance = (float) $t['text_token_variance'];
        $textMin = (int) floor($nominalText * (1 - $variance));
        $textMax = (int) ceil($nominalText * (1 + $variance));

        $image = $referenceImageCount * (int) $t['per_reference_image'];
        $output = (int) $t['output'][$quality][$size];
        $reasoning = $t['reasoning'][$quality];

        $min = $this->userCharge($this->providerCost([
            'input_text_tokens' => $textMin,
            'input_image_tokens' => $image,
            'output_tokens' => $output,
            'reasoning_tokens' => (int) $reasoning['min'],
        ], $rates));

        $max = $this->userCharge($this->providerCost([
            'input_text_tokens' => $textMax,
            'input_image_tokens' => $image,
            'output_tokens' => $output,
            'reasoning_tokens' => (int) $reasoning['max'],
        ], $rates));

        return ['min' => $min, 'max' => $max];
    }

    /**
     * Exact provider cost for a completed generation: sum(tokens * rate) / 1_000_000.
     *
     * @param  array<string, int|string>  $usage  token counts keyed by type
     * @param  array<string, string>  $rates  USD per 1M tokens keyed by type
     */
    public function providerCost(array $usage, array $rates): string
    {
        $sum = '0';

        foreach (self::TOKEN_TYPES as $type) {
            $tokens = (string) (int) ($usage[$type] ?? 0);
            $rate = (string) ($rates[$type] ?? '0');
            $sum = Money::add($sum, Money::mul($tokens, $rate));
        }

        return Money::div($sum, '1000000');
    }

    /** Apply the markup: user pays provider cost * (1 + markup). */
    public function userCharge(string $providerCost): string
    {
        return Money::mul($providerCost, Money::add('1', $this->markup));
    }
}
