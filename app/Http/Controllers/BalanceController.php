<?php

namespace App\Http\Controllers;

use App\Services\CreditLedger;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BalanceController extends Controller
{
    /** Preset top-up amounts for the "Buy credits" buttons (USD). */
    public const PACKS = ['5.00', '10.00', '25.00', '50.00'];

    public function show(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Balances', [
            'balance' => (string) $user->credit_balance,
            'packs' => self::PACKS,
            'transactions' => $user->creditTransactions()
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(fn ($t) => [
                    'id' => $t->id,
                    'type' => $t->type,
                    'amount' => $t->amount,
                    'balance_after' => $t->balance_after,
                    'description' => $t->description,
                    'generation_id' => $t->generation_id,
                    'created_at' => $t->created_at?->toIso8601String(),
                ]),
        ]);
    }

    /** Fake purchase: adds credits to the account. No real payment is taken. */
    public function purchase(Request $request, CreditLedger $ledger): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:1000'],
        ]);

        // Normalise to an exact decimal string before it touches the ledger.
        $amount = Money::round((string) $validated['amount'], 2);

        $ledger->purchase($request->user(), $amount, 'Bought '.Money::format($amount, 2).' credits');

        return back()->with('status', Money::format($amount, 2).' in credits added.');
    }
}
