<?php

namespace App\Ai\Tools;

use App\Auth\Permissions;
use App\Databases\DatabaseBackups;
use App\Models\DatabaseServer;
use App\Models\ManagedDatabase;
use App\Models\User;
use Laravel\Ai\Tools\Request;

class ListDatabases extends PanelTool
{
    public function __construct(User $user, private readonly DatabaseBackups $backups)
    {
        parent::__construct($user);
    }

    public static function permission(): string
    {
        return Permissions::DATABASES_VIEW;
    }

    public function name(): string
    {
        return 'list_databases';
    }

    public function description(): string
    {
        return 'The database servers with their state, the databases on each, which apps use them, when each was last backed up, and whether a server is open to the internet. No passwords and nothing from inside the databases.';
    }

    protected function read(Request $request): array
    {
        return ['servers' => DatabaseServer::query()->with('databases.links.app')->orderBy('name')->get()->map(fn (DatabaseServer $server) => [
            'slug' => $server->slug,
            'name' => $server->name,
            'page' => "/databases/{$server->slug}",
            'engine' => $server->engine->label(),
            'version' => $server->version,
            'status' => $server->status->value,
            'error' => $this->short($server->error),
            'memory_limit_mb' => $server->memory_limit_mb,
            'open_to_the_internet' => ! $server->remoteOpen() ? false : [
                'port' => $server->remote_port,
                'until' => $server->remote_forever ? 'no end' : $this->time($server->remote_expires_at),
                'allowed_addresses' => count($server->remote_allow ?? []),
                'error' => $this->short($server->remote_error),
            ],
            'databases' => $this->databases($server),
        ])->all()];
    }

    /** @return list<array<string, mixed>> */
    private function databases(DatabaseServer $server): array
    {
        $dumps = collect($this->backups->all($server))->groupBy('database');

        return array_values($server->databases->sortBy('name')->map(fn (ManagedDatabase $d) => [
            'name' => $d->name,
            'used_by_apps' => $d->links->map(fn ($link) => $link->app->slug)->values()->all(),
            'restore' => $d->restore_status,
            'restore_error' => $this->short($d->restore_error),
            'last_backup_at' => $this->time($dumps->get($d->name)?->max('created')),
            'backups_kept' => $dumps->get($d->name)?->count() ?? 0,
        ])->all());
    }
}
