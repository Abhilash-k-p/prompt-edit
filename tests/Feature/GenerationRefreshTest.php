<?php

use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Http::preventStrayRequests());

function stuckGeneration(array $attrs = []): Generation
{
    $user = User::factory()->create();
    app(CreditLedger::class)->grant($user, '5.00');
    $generation = Generation::factory()->for($user)->create($attrs);
    app(CreditLedger::class)->hold($user, $generation, (string) $generation->estimated_cost_max);

    return $generation->refresh();
}

it('re-checks a stuck generation by polling Pixelforge and settles it', function () {
    $generation = stuckGeneration();

    Http::fake([
        '*/generations/'.$generation->pixelforge_id => Http::response(
            pixelforgePayload($generation, 'succeeded'), 200
        ),
    ]);

    $this->actingAs($generation->user)
        ->post(route('generations.refresh', $generation))
        ->assertRedirect();

    $generation->refresh();
    expect($generation->status)->toBe('succeeded')
        ->and($generation->user_charge)->not->toBeNull();
});

it('forbids re-checking another user\'s generation', function () {
    $generation = stuckGeneration();

    $this->actingAs(User::factory()->create())
        ->post(route('generations.refresh', $generation))
        ->assertForbidden();
});

it('does not poll a generation that is already terminal', function () {
    // Http::preventStrayRequests() fails the test if any outbound call is made.
    $generation = stuckGeneration(['status' => Generation::STATUS_SUCCEEDED]);

    $this->actingAs($generation->user)
        ->post(route('generations.refresh', $generation))
        ->assertRedirect();
});

it('re-submits when the generation never received a Pixelforge id', function () {
    Queue::fake();
    $generation = stuckGeneration(['status' => Generation::STATUS_QUEUED, 'pixelforge_id' => null]);

    $this->actingAs($generation->user)
        ->post(route('generations.refresh', $generation))
        ->assertRedirect();

    Queue::assertPushed(SubmitGenerationJob::class);
});
