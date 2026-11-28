<?php

namespace App\Console\Commands;

use App\Jobs\CheckHostUpdatesJob;
use Illuminate\Console\Command;

class CheckHostUpdatesCommand extends Command
{
    protected $signature = 'commypanel:check-host-updates';

    protected $description = 'Look for pending updates of nginx, PHP and Docker, and for services that need a restart (nothing is installed)';

    public function handle(): int
    {
        CheckHostUpdatesJob::dispatch();

        return self::SUCCESS;
    }
}
