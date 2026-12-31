<?php

namespace App\Console\Commands;

use App\Ai\AiSettings;
use App\Ai\Conversations;
use Illuminate\Console\Command;

class PruneConversationsCommand extends Command
{
    protected $signature = 'commypanel:prune-conversations';

    protected $description = 'Delete conversations with the assistant that are older than the settings allow';

    public function handle(Conversations $conversations, AiSettings $settings): int
    {
        $deleted = $conversations->deleteOlderThan($settings->toArray()['keep_days']);
        $this->components->info("Deleted {$deleted} old conversations.");

        return self::SUCCESS;
    }
}
