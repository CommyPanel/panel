<?php

namespace App\Ai\Tools;

use App\Auth\Permissions;
use App\Backups\PanelBackups;
use App\Backups\Remote\RemoteSettings;
use App\Backups\SourceBackups;
use App\Backups\VolumeBackups;
use App\Enums\SourceType;
use App\Models\App;
use App\Models\AppVolume;
use App\Models\User;
use Laravel\Ai\Tools\Request;

class ListBackups extends PanelTool
{
    public function __construct(
        User $user,
        private readonly PanelBackups $panel,
        private readonly VolumeBackups $volumes,
        private readonly RemoteSettings $remote,
        private readonly SourceBackups $sources,
    ) {
        parent::__construct($user);
    }

    public static function permission(): string
    {
        return Permissions::BACKUPS_VIEW;
    }

    public function name(): string
    {
        return 'list_backups';
    }

    public function description(): string
    {
        return 'The panel\'s own backups, whether copies go to a storage elsewhere and whether that works, and which app volumes and uploaded projects are backed up. Backups of databases are in list_databases.';
    }

    protected function read(Request $request): array
    {
        $remote = $this->remote->toArray();

        return [
            'page' => '/settings/backups',
            'panel_backups' => array_map(
                fn (array $b) => ['name' => $b['name'], 'made_at' => $this->time($b['created']), 'size' => $this->size($b['size'])],
                array_slice($this->panel->all(), 0, 10),
            ),
            'panel_backups_to_keep' => (int) config('commypanel.backups.keep'),
            'copies_elsewhere' => ! $remote['enabled'] ? false : [
                'last_success_at' => $remote['last_ok_at'],
                'last_error' => $this->short($remote['last_error']),
            ],
            ...($this->user->can(Permissions::APPS_SOURCE) ? ['uploaded_projects' => $this->uploads()] : []),
            ...($this->user->can(Permissions::APPS_VOLUMES) ? ['volumes' => $this->volumes()] : []),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function uploads(): array
    {
        return array_values(App::query()->where('source_type', SourceType::Upload)->orderBy('name')->limit(100)->get()->map(fn (App $app) => [
            'app' => $app->slug,
            'last_backup_at' => $this->time($this->sources->all($app)[0]['created'] ?? null),
        ])->all());
    }

    /** @return list<array<string, mixed>> */
    private function volumes(): array
    {
        $archives = [];

        return array_values(AppVolume::query()->with('app')->orderBy('app_id')->orderBy('name')->limit(100)->get()->map(function (AppVolume $volume) use (&$archives) {
            $archives[$volume->app_id] ??= collect($this->volumes->all($volume->app));

            return [
                'app' => $volume->app->slug,
                'volume' => $volume->name,
                'nightly_backup' => $volume->nightly_backup,
                'last_backup_at' => $this->time($archives[$volume->app_id]->where('volume', $volume->name)->max('created')),
            ];
        })->all());
    }
}
