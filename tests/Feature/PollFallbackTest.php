<?php

use App\Jobs\PollPendingGenerations;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Http::preventStrayRequests());

function pendingGeneration(array $attrs = []): Generation
{
    $user = User::factory()->create();
    app(CreditLedger::class)->grant($user, '5.00');

    $generation = Generation::factory()->for($user)->create($attrs);
    app(CreditLedger::class)->hold($user, $generation, (string) $generation->estimated_cost_max);

    // Backdate so the poller considers it due.
    $generation->forceFill(['created_at' => now()->subMinutes(2)])->save();

    return $generation->refresh();
}

it('settles a generation by polling when no webhook arrived', function () {
    $generation = pendingGeneration();

    Http::fake([
        '*/generations/'.$generation->pixelforge_id => Http::response(
            pixelforgePayload($generation, 'succeeded'), 200
        ),
    ]);

    (new PollPendingGenerations)->handle(app(App\Services\Pixelforge\PixelforgeClient::class), app(App\Actions\SettleGeneration::class));

    $generation->refresh();
    expect($generation->status)->toBe('succeeded')
        ->and($generation->user_charge)->toBe('0.211350000');
    expect((string) $generation->user->fresh()->credit_balance)->toBe('4.788650000');
});

it('is idempotent with the webhook: polling after a webhook settled does not double-charge', function () {
    $generation = pendingGeneration();

    // Webhook settles first.
    postWebhook(webhookEvent('generation.succeeded', pixelforgePayload($generation, 'succeeded')))->assertOk();
    $balance = (string) $generation->user->fresh()->credit_balance;

    // Then the poller runs and sees the same succeeded state.
    Http::fake([
        '*/generations/'.$generation->pixelforge_id => Http::response(
            pixelforgePayload($generation, 'succeeded'), 200
        ),
    ]);
    (new PollPendingGenerations)->handle(app(App\Services\Pixelforge\PixelforgeClient::class), app(App\Actions\SettleGeneration::class));

    expect((string) $generation->user->fresh()->credit_balance)->toBe($balance);
});

it('writes off a generation that was never confirmed by Pixelforge', function () {
    // Queued, never got a pixelforge id, stuck for a long time.
    $generation = pendingGeneration(['status' => Generation::STATUS_QUEUED, 'pixelforge_id' => null]);
    $generation->forceFill(['created_at' => now()->subMinutes(20)])->save();

    (new PollPendingGenerations)->handle(app(App\Services\Pixelforge\PixelforgeClient::class), app(App\Actions\SettleGeneration::class));

    $generation->refresh();
    expect($generation->status)->toBe('failed');
    // Hold refunded — the user is not charged for a generation that never ran.
    expect((string) $generation->user->fresh()->credit_balance)->toBe('5.000000000');
});
