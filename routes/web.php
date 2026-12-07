<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\BalanceController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\PixelforgeWebhookController;
use Illuminate\Support\Facades\Route;

// Root sends people to the app when signed in, otherwise to login.
Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'))->name('home');

// Pixelforge webhook (unauthenticated; verified by HMAC signature, CSRF-exempt).
Route::post('webhooks/pixelforge', [PixelforgeWebhookController::class, 'handle'])
    ->name('webhooks.pixelforge');

// Polling fallback trigger for hosts without a scheduler (token-guarded; hit by an external cron).
Route::get('cron/poll', [CronController::class, 'poll'])->name('cron.poll');

Route::middleware(['auth'])->group(function () {
    // Generating images — the primary landing page.
    Route::get('dashboard', [GenerationController::class, 'create'])->name('dashboard');
    Route::get('generate', [GenerationController::class, 'create'])->name('generate');
    Route::post('generations', [GenerationController::class, 'store'])->name('generations.store');
    // Polled by the Generate page to show a live loader → image / error.
    Route::get('generations/{generation}/status', [GenerationController::class, 'status'])->name('generations.status');
    // Manual "re-check" for a generation stuck pending (e.g. a missed webhook): polls Pixelforge now.
    Route::post('generations/{generation}/refresh', [GenerationController::class, 'refresh'])
        ->middleware('throttle:30,1')
        ->name('generations.refresh');

    // History with live status.
    Route::get('history', [GenerationController::class, 'index'])->name('history');

    // Credit balance + fake purchases.
    Route::get('balances', [BalanceController::class, 'show'])->name('balances');
    Route::post('balances/purchase', [BalanceController::class, 'purchase'])->name('balances.purchase');

    // Operator report (admin only).
    Route::get('admin/report', [AdminReportController::class, 'index'])->name('admin.report');
});

require __DIR__.'/settings.php';
