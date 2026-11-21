<?php

use App\Jobs\PollPendingGenerations;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Safety net: reconcile any generation whose webhook never arrived.
Schedule::job(new PollPendingGenerations)
    ->everyThirtySeconds()
    ->withoutOverlapping();

