<?php

namespace App\Console\Commands;

use App\Ai\Files\AppCode;
use Illuminate\Console\Command;

class PruneCodeCommand extends Command
{
    protected $signature = 'commypanel:prune-code';

    protected $description = 'Delete the copies of code the assistant fetched and nobody looked at lately';

    public function handle(AppCode $code): int
    {
        $this->components->info("Deleted {$code->prune()} copies.");

        return self::SUCCESS;
    }
}
