<?php

namespace App\Http\Controllers;

use App\Jobs\PollPendingGenerations;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Drives the polling safety-net on hosts that have no built-in scheduler (e.g. Render's free tier).
 * An external cron pinger (cron-job.org, etc.) hits this endpoint on an interval with the shared
 * secret; it reconciles any generation whose webhook never arrived. Webhooks remain the primary
 * path — this is only the backstop. Guarded by a constant-time token check.
 */
class CronController extends Controller
{
    public function poll(Request $request): Response
    {
        $expected = (string) config('services.cron.token');

        // No secret configured → endpoint is effectively disabled (never match an empty token).
        abort_if($expected === '', 404);
        abort_unless(hash_equals($expected, (string) $request->query('token')), 403);

        // Queue is sync in this deployment, so this runs inline and returns once reconciled.
        PollPendingGenerations::dispatch();

        return response()->noContent();
    }
}
