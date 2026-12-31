<?php

namespace App\Jobs;

use App\Alerts\BackupAlerts;
use App\Backups\BackupFailed;
use App\Backups\SourceBackups;
use App\Models\App;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Copies an uploaded project after each upload. The nightly run queues it again for one that was missed. */
class BackupSourceJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1900;

    public int $tries = 1;

    public function __construct(public int $appId) {}

    public function handle(SourceBackups $backups): void
    {
        $app = App::query()->find($this->appId);

        if ($app === null || ! $backups->needed($app)) {
            return;
        }

        try {
            $backups->create($app);
        } catch (BackupFailed $e) {
            // Another upload came while it was read: the job of that one makes the copy.
            if ($app->fresh()?->source_verified_at?->eq($app->source_verified_at) ?? false) {
                BackupAlerts::failed("the uploaded project of {$app->name}", $e->getMessage());
            }
        }
    }
}
