<?php

namespace App\Jobs;

use App\Host\HostUpdates;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Asks the agent which updates of nginx, PHP and Docker are waiting, in the background, so no page waits for apt.
 */
class CheckHostUpdatesJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 90;

    public int $tries = 1;

    public function handle(HostUpdates $updates): void
    {
        $updates->check();
    }
}
