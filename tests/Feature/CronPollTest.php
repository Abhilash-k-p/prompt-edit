<?php

namespace Tests\Feature;

use App\Jobs\PollPendingGenerations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CronPollTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_runs_the_poll_when_the_token_matches()
    {
        Queue::fake();
        Config::set('services.cron.token', 'secret-token');

        $this->get(route('cron.poll', ['token' => 'secret-token']))
            ->assertNoContent();

        Queue::assertPushed(PollPendingGenerations::class);
    }

    public function test_it_rejects_a_wrong_token()
    {
        Queue::fake();
        Config::set('services.cron.token', 'secret-token');

        $this->get(route('cron.poll', ['token' => 'nope']))
            ->assertForbidden();

        Queue::assertNotPushed(PollPendingGenerations::class);
    }

    public function test_it_is_disabled_when_no_secret_is_configured()
    {
        Queue::fake();
        Config::set('services.cron.token', null);

        // Even a blank token must not match an unconfigured secret.
        $this->get(route('cron.poll', ['token' => '']))
            ->assertNotFound();

        Queue::assertNotPushed(PollPendingGenerations::class);
    }
}
