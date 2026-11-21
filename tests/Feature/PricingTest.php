<?php

use App\Services\Pixelforge\Pricing;
use Illuminate\Support\Facades\Http;

/**
 * These fixtures are taken straight from the Pixelforge docs. They are the single most important
 * guard on the app: if provider cost drifts, our numbers stop matching GET /v1/usage.
 */

beforeEach(function () {
    // Pure-maths tests never hit the network; this fails loudly if any accidentally do.
    Http::preventStrayRequests();
});

function pricing(): Pricing
{
    return app(Pricing::class);
}

it('matches the docs daily usage example exactly', function () {
    // From GET /v1/usage: 41 text + 0 image + 3300 output + 2950 reasoning => 0.169080000
    $cost = pricing()->providerCost([
        'input_text_tokens' => 41,
        'input_image_tokens' => 0,
        'output_tokens' => 3300,
        'reasoning_tokens' => 2950,
    ], Pricing::DEFAULTS['rates']);

    expect($cost)->toBe('0.169080000');
});

it('matches the docs maximum-cost example exactly', function () {
    // 115 text + 1530 image (2 refs) + 6450 output (high, 1536x1024) + 8000 reasoning => 0.373875
    $cost = pricing()->providerCost([
        'input_text_tokens' => 115,
        'input_image_tokens' => 1530,
        'output_tokens' => 6450,
        'reasoning_tokens' => 8000,
    ], Pricing::DEFAULTS['rates']);

    expect($cost)->toBe('0.373875000');
});

it('applies the 25% markup to the user charge', function () {
    expect(pricing()->userCharge('0.373875000'))->toBe('0.467343750'); // 0.373875 * 1.25
    expect(pricing()->userCharge('0.169080000'))->toBe('0.211350000'); // 0.169080 * 1.25
});

it('is additive: per-generation costs sum to the daily total (matches usage aggregation)', function () {
    $rates = Pricing::DEFAULTS['rates'];

    // Two generations whose token totals add up to the daily example above.
    $a = pricing()->providerCost([
        'input_text_tokens' => 20, 'input_image_tokens' => 0,
        'output_tokens' => 1500, 'reasoning_tokens' => 1000,
    ], $rates);

    $b = pricing()->providerCost([
        'input_text_tokens' => 21, 'input_image_tokens' => 0,
        'output_tokens' => 1800, 'reasoning_tokens' => 1950,
    ], $rates);

    expect(bcadd($a, $b, 9))->toBe('0.169080000');
});

it('zero tokens cost nothing (failed generations are free)', function () {
    expect(pricing()->providerCost([], Pricing::DEFAULTS['rates']))->toBe('0.000000000');
});

it('estimates a range whose max reproduces the docs maximum provider cost', function () {
    // Live pricing endpoint faked to return the published tables.
    Http::fake([
        '*/pricing' => Http::response(Pricing::DEFAULTS, 200),
    ]);

    // 400-char prompt => nominal 100 text tokens => max 115 with +15% variance.
    $estimate = pricing()->estimate(str_repeat('a', 400), '1536x1024', 'high', 2);

    // Max user charge = userCharge(0.373875) = 0.467343750.
    expect($estimate['max'])->toBe('0.467343750');
    // Min is strictly below max (reasoning range + text variance widen the band).
    expect(bccomp($estimate['min'], $estimate['max'], 9))->toBe(-1);
});
