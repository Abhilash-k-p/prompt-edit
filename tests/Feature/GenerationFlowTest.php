<?php

use App\Jobs\SubmitGenerationJob;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Pixelforge\Pricing;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Http::preventStrayRequests();
    // Pricing tables come from the (faked) live endpoint.
    Http::fake(['*/pricing' => Http::response(Pricing::DEFAULTS, 200)]);
});

function funded(string $amount = '5.00'): User
{
    $user = User::factory()->create();
    app(CreditLedger::class)->grant($user, $amount);

    return $user->refresh();
}

it('queues a generation and holds the estimated max against the balance', function () {
    Queue::fake();
    $user = funded();

    $response = $this->actingAs($user)->post(route('generations.store'), [
        'prompt' => 'A neon city at night',
        'size' => '1024x1024',
        'quality' => 'medium',
    ]);

    $response->assertRedirect();
    Queue::assertPushed(SubmitGenerationJob::class);

    $generation = Generation::first();
    expect($generation)->not->toBeNull()
        ->and($generation->status)->toBe('queued')
        ->and($generation->user_id)->toBe($user->id);

    // A hold equal to the estimated max was placed; balance dropped by exactly that.
    $hold = CreditTransaction::where('type', CreditTransaction::TYPE_HOLD)->first();
    expect($hold)->not->toBeNull();
    expect((string) $user->fresh()->credit_balance)
        ->toBe(bcsub('5.000000000', (string) $generation->estimated_cost_max, 9));
});

it('blocks a generation the user cannot afford', function () {
    Queue::fake();
    $user = funded('0.01');

    $this->actingAs($user)->post(route('generations.store'), [
        'prompt' => 'A neon city at night',
        'size' => '1024x1024',
        'quality' => 'high',
    ])->assertSessionHasErrors('prompt');

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
    expect((string) $user->fresh()->credit_balance)->toBe('0.010000000');
});

it('validates size and quality', function () {
    $user = funded();

    $this->actingAs($user)->post(route('generations.store'), [
        'prompt' => 'test',
        'size' => '999x999',
        'quality' => 'ultra',
    ])->assertSessionHasErrors(['size', 'quality']);
});

it('submits to Pixelforge and stores the id + rate snapshot', function () {
    $user = funded();
    $generation = Generation::factory()->queued()->for($user)->create();
    app(CreditLedger::class)->hold($user, $generation, (string) $generation->estimated_cost_max);

    Http::fake([
        '*/generations' => Http::response([
            'id' => 'gen_ABC123',
            'status' => 'queued',
            'metadata' => ['local_id' => $generation->id],
            'rates' => Pricing::DEFAULTS['rates'],
        ], 202),
    ]);

    SubmitGenerationJob::dispatchSync($generation->id);

    $generation->refresh();
    expect($generation->pixelforge_id)->toBe('gen_ABC123')
        ->and($generation->rates)->toBe(Pricing::DEFAULTS['rates'])
        ->and($generation->status)->toBe('queued'); // no usage yet; not charged
    expect($generation->user_charge)->toBeNull();
});

it('fails the generation and refunds the hold on a content-policy rejection', function () {
    $user = funded();
    $generation = Generation::factory()->queued()->for($user)->create();
    app(CreditLedger::class)->hold($user, $generation, (string) $generation->estimated_cost_max);

    Http::fake([
        '*/generations' => Http::response([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'content_policy_violation',
                'message' => 'Prompt rejected.',
            ],
        ], 400),
    ]);

    SubmitGenerationJob::dispatchSync($generation->id);

    $generation->refresh();
    expect($generation->status)->toBe('failed')
        ->and($generation->error['code'])->toBe('content_policy_violation');

    // Nothing charged; hold fully returned.
    expect((string) $user->fresh()->credit_balance)->toBe('5.000000000');
    expect(CreditTransaction::where('generation_id', $generation->id)
        ->where('type', CreditTransaction::TYPE_SETTLE)->count())->toBe(0);
});

it('does not charge or fail on a transient overload (will be retried)', function () {
    $user = funded();
    $generation = Generation::factory()->queued()->for($user)->create();
    app(CreditLedger::class)->hold($user, $generation, (string) $generation->estimated_cost_max);
    $heldBalance = (string) $user->fresh()->credit_balance;

    Http::fake([
        '*/generations' => Http::response(['error' => [
            'type' => 'api_error', 'code' => 'overloaded', 'message' => 'Temporarily overloaded.',
        ]], 503),
    ]);

    SubmitGenerationJob::dispatchSync($generation->id);

    $generation->refresh();
    // Still pending (not prematurely failed), and no money moved beyond the original hold.
    expect($generation->status)->not->toBe('failed');
    expect((string) $user->fresh()->credit_balance)->toBe($heldBalance);
});
