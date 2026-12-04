<?php

use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\Pixelforge\Pricing;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake([
        '*/pricing' => Http::response(Pricing::DEFAULTS, 200),
        '*/usage*' => Http::response(['object' => 'usage', 'data' => [], 'total' => []], 200),
    ]);
});

it('renders the generate page with pricing and balance', function () {
    $user = User::factory()->create();
    app(CreditLedger::class)->grant($user, '5.00');

    $this->actingAs($user)->get('/generate')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Generate')
            ->has('pricing.rates')
            ->where('markup', '0.25')
            ->where('balance', '5.000000000'));
});

it('renders the history page', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user)->create();

    $this->actingAs($user)->get('/history')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('History')->has('generations.data', 1));
});

it('renders the balances page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/balances')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Balances')->has('packs'));
});

it('forbids the admin report for non-admins', function () {
    $this->actingAs(User::factory()->create())->get('/admin/report')->assertForbidden();
});

it('renders the admin report for admins', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin/report')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('AdminReport')->has('totals'));
});
