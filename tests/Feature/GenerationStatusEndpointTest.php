<?php

use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Pixelforge\Pricing;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['*/pricing' => Http::response(Pricing::DEFAULTS, 200)]);
});

function makeGeneration(User $user, array $overrides = []): Generation
{
    return Generation::create(array_merge([
        'id' => (string) Str::orderedUuid(),
        'user_id' => $user->id,
        'status' => Generation::STATUS_PROCESSING,
        'prompt' => 'A neon city at night',
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
        'metadata' => [],
        'estimated_cost_min' => '0.100000000',
        'estimated_cost_max' => '0.200000000',
    ], $overrides));
}

it('returns live status JSON for the owner to poll', function () {
    $user = User::factory()->create();
    $generation = makeGeneration($user, [
        'status' => Generation::STATUS_SUCCEEDED,
        'provider_cost' => '0.219050000',
        'user_charge' => '0.273812500',
        'image_url' => 'https://pixelforge.promptedit.dev/images/gen_x.png?signature=abc',
    ]);

    $this->actingAs($user)
        ->getJson(route('generations.status', $generation))
        ->assertOk()
        ->assertJsonPath('data.id', $generation->id)
        ->assertJsonPath('data.status', 'succeeded')
        ->assertJsonPath('data.user_charge', '0.273812500')
        ->assertJsonPath('data.image_url', 'https://pixelforge.promptedit.dev/images/gen_x.png?signature=abc');
});

it('exposes the error payload when a generation failed', function () {
    $user = User::factory()->create();
    $generation = makeGeneration($user, [
        'status' => Generation::STATUS_FAILED,
        'error' => ['code' => 'processing_failed', 'message' => 'The model could not complete this request.'],
    ]);

    $this->actingAs($user)
        ->getJson(route('generations.status', $generation))
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error.message', 'The model could not complete this request.');
});

it('forbids polling another user\'s generation', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $generation = makeGeneration($owner);

    $this->actingAs($other)
        ->getJson(route('generations.status', $generation))
        ->assertForbidden();
});

it('requires authentication', function () {
    $user = User::factory()->create();
    $generation = makeGeneration($user);

    $this->getJson(route('generations.status', $generation))
        ->assertUnauthorized();
});

it('flashes the new generation id so the page can start polling', function () {
    Queue::fake();
    $user = User::factory()->create();
    app(CreditLedger::class)->grant($user, '5.00');

    $this->actingAs($user->refresh())
        ->post(route('generations.store'), [
            'prompt' => 'A quiet harbor',
            'size' => '1024x1024',
            'quality' => 'medium',
        ])
        ->assertSessionHas('generationId', Generation::first()->id);
});
