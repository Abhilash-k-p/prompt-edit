<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\BalanceController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\PixelforgeWebhookController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

// Pixelforge webhook (unauthenticated; verified by HMAC signature, CSRF-exempt).
Route::post('webhooks/pixelforge', [PixelforgeWebhookController::class, 'handle'])
    ->name('webhooks.pixelforge');

Route::middleware(['auth'])->group(function () {
    // Generating images — the primary landing page.
    Route::get('dashboard', [GenerationController::class, 'create'])->name('dashboard');
    Route::get('generate', [GenerationController::class, 'create'])->name('generate');
    Route::post('generations', [GenerationController::class, 'store'])->name('generations.store');

    // History with live status.
    Route::get('history', [GenerationController::class, 'index'])->name('history');

    // Credit balance + fake purchases.
    Route::get('balances', [BalanceController::class, 'show'])->name('balances');
    Route::post('balances/purchase', [BalanceController::class, 'purchase'])->name('balances.purchase');

    // Operator report (admin only).
    Route::get('admin/report', [AdminReportController::class, 'index'])->name('admin.report');
});

require __DIR__.'/settings.php';
