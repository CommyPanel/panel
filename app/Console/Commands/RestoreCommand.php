<?php

namespace App\Console\Commands;

use App\Ai\Conversations;
use App\Backups\BackupFailed;
use App\Backups\PanelBackups;
use Illuminate\Console\Command;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class RestoreCommand extends Command
{
    protected $signature = 'commypanel:restore {file : A backup file, or the name of one in the backup folder} {--force : Confirm that the panel\'s services are stopped}';

    protected $description = "Replace the panel's database with a backup (run it through `commypanel restore`, which stops the services first)";

    public function handle(PanelBackups $backups, Conversations $conversations): int
    {
        if (! $this->option('force')) {
            $this->components->error('Restoring overwrites the panel database and needs the panel\'s services stopped. Use: sudo commypanel restore FILE');

            return self::FAILURE;
        }

        $file = (string) $this->argument('file');

        // A bare name means a backup in the backup folder.
        if (! str_contains($file, '/')) {
            try {
                $file = $backups->path($file);
            } catch (BackupFailed $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }
        }

        try {
            $before = $backups->restore($file);
        } catch (BackupFailed $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        // A backup from an earlier release has the schema of that release.
        try {
            $migrated = $this->call('commypanel:migrate', ['--force' => true]) === self::SUCCESS;
        } catch (Throwable $e) {
            report($e);
            $this->components->error($e->getMessage());
            $migrated = false;
        }

        if (! $migrated) {
            try {
                $backups->putBack($before);
            } catch (BackupFailed $e) {
                $this->components->error("The previous database could not be put back: {$e->getMessage()} It is kept as {$before}.");

                return self::FAILURE;
            }

            $this->components->error('The backup could not be brought up to this version, so the previous database was put back.');

            return self::FAILURE;
        }

        // Conversations name their owner by number, and in another database that can be someone else.
        $conversations->deleteAll();

        // Cached roles belong to the database that was replaced.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->components->info('The database was restored. The database as it was before is kept as a backup ending in -before.');

        return self::SUCCESS;
    }
}
