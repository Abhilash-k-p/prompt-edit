<?php

use App\Models\Generation;
use App\Services\Pixelforge\Pricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Build a Pixelforge webhook event envelope wrapping a generation object.
 *
 * @param  array<string, mixed>  $object
 * @return array<string, mixed>
 */
function webhookEvent(string $type, array $object, ?string $eventId = null): array
{
    return [
        'id' => $eventId ?? 'evt_'.strtoupper(Str::random(26)),
        'object' => 'event',
        'type' => $type,
        'created_at' => now()->toIso8601String(),
        'data' => ['object' => $object],
    ];
}

/**
 * POST a webhook event to the app with a valid (or deliberately overridden) signature.
 *
 * @param  array<string, mixed>  $event
 * @param  array<string, mixed>  $options
 */
function postWebhook(array $event, array $options = []): TestResponse
{
    $body = json_encode($event);
    $secret = $options['secret'] ?? config('pixelforge.webhook_secret');
    $timestamp = $options['timestamp'] ?? time();

    $signature = $options['signature']
        ?? 't='.$timestamp.',v1='.hash_hmac('sha256', "{$timestamp}.{$body}", $secret);

    return test()->call(
        'POST',
        '/webhooks/pixelforge',
        [], [], [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => $signature,
            'HTTP_PIXELFORGE_EVENT_ID' => $event['id'],
            'HTTP_PIXELFORGE_EVENT_TYPE' => $event['type'],
        ],
        $body,
    );
}

/**
 * A realistic Pixelforge generation object for a given local generation.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pixelforgePayload(Generation $generation, string $status, array $overrides = []): array
{
    $base = [
        'id' => $generation->pixelforge_id ?? 'gen_'.strtoupper(Str::random(26)),
        'object' => 'generation',
        'status' => $status,
        'prompt' => $generation->prompt,
        'size' => $generation->size,
        'quality' => $generation->quality,
        'reference_images' => $generation->reference_images,
        'metadata' => ['local_id' => $generation->id],
        'rates' => Pricing::DEFAULTS['rates'],
        'created_at' => now()->toIso8601String(),
    ];

    if ($status === 'succeeded') {
        $base['usage'] = [
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
            'total_tokens' => 6291,
        ];
        $base['image_url'] = 'https://pixelforge.example/image.png';
        $base['image_url_expires_at'] = now()->addDay()->toIso8601String();
        $base['completed_at'] = now()->toIso8601String();
    }

    if ($status === 'failed') {
        $base['error'] = ['code' => 'generation_failed', 'message' => 'The model could not generate an image.'];
        $base['completed_at'] = now()->toIso8601String();
    }

    return array_replace_recursive($base, $overrides);
}
