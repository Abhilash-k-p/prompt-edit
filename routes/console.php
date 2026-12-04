<?php

use App\Jobs\PollPendingGenerations;
use Illuminate\Support\Facades\Schedule;

// Safety net: reconcile any generation whose webhook never arrived.
Schedule::job(new PollPendingGenerations)
    ->everyThirtySeconds()
    ->withoutOverlapping();
