<?php

use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;

/**
 * The graded core: money is recorded at exactly the right cost, exactly once, and failed
 * generations are free — even under duplicate and out-of-order webhook delivery.
 *
 * The succeeded payload uses the docs' token example (41/0/3300/2950) => provider cost
 * 0.169080000 and, with the 25% markup, a user charge of 0.211350000.
 */

/**
 * Create a generation in the "submitted" state (processing, hold placed), as it would be just
 * after SubmitGenerationJob ran.
 */
function submittedGeneration(?User $user = null, array $attrs = []): Generation
{
    $user ??= User::factory()->create();
    app(CreditLedger::class)->grant($user, '5.00');

    $generation = Generation::factory()->for($user)->create(array_merge([
        'estimated_cost_max' => '0.150000000',
    ], $attrs));

    app(CreditLedger::class)->hold($user, $generation, (string) $generation->estimated_cost_max);

    return $generation->refresh();
}

it('settles a succeeded generation at exactly the right cost', function () {
    $generation = submittedGeneration();
    $user = $generation->user;

    expect((string) $user->fresh()->credit_balance)->toBe('4.850000000'); // 5.00 - 0.15 hold

    postWebhook(webhookEvent('generation.succeeded', pixelforgePayload($generation, 'succeeded')))
        ->assertOk();

    $generation->refresh();
    expect($generation->status)->toBe('succeeded')
        ->and($generation->provider_cost)->toBe('0.169080000')
        ->and($generation->user_charge)->toBe('0.211350000');

    // Balance = 5.00 grant - 0.211350 charge (hold released then exact charge applied).
    expect((string) $user->fresh()->credit_balance)->toBe('4.788650000');
});

it('never records a duplicate event twice', function () {
    $generation = submittedGeneration();
    $event = webhookEvent('generation.succeeded', pixelforgePayload($generation, 'succeeded'));

    postWebhook($event)->assertOk();
    $balanceAfterFirst = (string) $generation->user->fresh()->credit_balance;

    // Same event id delivered again.
    postWebhook($event)->assertOk()->assertJson(['duplicate' => true]);

    expect((string) $generation->user->fresh()->credit_balance)->toBe($balanceAfterFirst);

    // Exactly one settle charge was recorded.
    expect(CreditTransaction::where('generation_id', $generation->id)
        ->where('type', CreditTransaction::TYPE_SETTLE)->count())->toBe(1);
});

it('ignores an out-of-order event after reaching a terminal state', function () {
    $generation = submittedGeneration();

    postWebhook(webhookEvent('generation.succeeded', pixelforgePayload($generation, 'succeeded')))->assertOk();
    $balance = (string) $generation->user->fresh()->credit_balance;

    // A late "processing" event (distinct id) arrives after success — must not move backward.
    postWebhook(webhookEvent('generation.processing', pixelforgePayload($generation, 'processing')))->assertOk();

    $generation->refresh();
    expect($generation->status)->toBe('succeeded');
    expect((string) $generation->user->fresh()->credit_balance)->toBe($balance);
});

it('charges nothing for a failed generation and refunds the hold', function () {
    $generation = submittedGeneration();
    $user = $generation->user;

    postWebhook(webhookEvent('generation.failed', pixelforgePayload($generation, 'failed')))->assertOk();

    $generation->refresh();
    expect($generation->status)->toBe('failed')
        ->and($generation->provider_cost)->toBe('0.000000000')
        ->and($generation->user_charge)->toBe('0.000000000');

    // Full grant restored: hold released, nothing charged.
    expect((string) $user->fresh()->credit_balance)->toBe('5.000000000');

    expect(CreditTransaction::where('generation_id', $generation->id)
        ->where('type', CreditTransaction::TYPE_SETTLE)->count())->toBe(0);
});

it('reaches the right state when the processing event precedes success', function () {
    $generation = submittedGeneration();

    postWebhook(webhookEvent('generation.processing', pixelforgePayload($generation, 'processing')))->assertOk();
    expect($generation->fresh()->status)->toBe('processing');

    postWebhook(webhookEvent('generation.succeeded', pixelforgePayload($generation, 'succeeded')))->assertOk();
    expect($generation->fresh()->status)->toBe('succeeded');
    expect((string) $generation->user->fresh()->credit_balance)->toBe('4.788650000');
});

it('rejects a webhook with an invalid signature', function () {
    $generation = submittedGeneration();
    $event = webhookEvent('generation.succeeded', pixelforgePayload($generation, 'succeeded'));

    postWebhook($event, ['signature' => 't='.time().',v1=deadbeef'])->assertStatus(400);

    expect($generation->fresh()->status)->toBe('processing'); // untouched
});

it('rejects a webhook whose timestamp is outside the tolerance window', function () {
    $generation = submittedGeneration();
    $event = webhookEvent('generation.succeeded', pixelforgePayload($generation, 'succeeded'));

    postWebhook($event, ['timestamp' => time() - 400])->assertStatus(400);

    expect($generation->fresh()->status)->toBe('processing');
});

it('acknowledges a ping event', function () {
    postWebhook(webhookEvent('ping', []))->assertOk();
});
