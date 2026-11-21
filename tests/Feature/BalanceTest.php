<?php

use App\Models\CreditTransaction;
use App\Models\User;
use App\Services\CreditLedger;

it('adds credits on a fake purchase', function () {
    $user = User::factory()->create();
    app(CreditLedger::class)->grant($user, '5.00');

    $this->actingAs($user)->post(route('balances.purchase'), ['amount' => 10])
        ->assertRedirect();

    expect((string) $user->fresh()->credit_balance)->toBe('15.000000000');
    expect(CreditTransaction::where('type', CreditTransaction::TYPE_PURCHASE)->count())->toBe(1);
});

it('rejects an invalid purchase amount', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('balances.purchase'), ['amount' => -5])
        ->assertSessionHasErrors('amount');

    expect((string) $user->fresh()->credit_balance)->toBe('0.000000000');
});
