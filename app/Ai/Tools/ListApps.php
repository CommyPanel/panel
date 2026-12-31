<?php

namespace App\Ai\Tools;

use App\Auth\Permissions;
use App\Models\App;
use App\Models\Deployment;
use Laravel\Ai\Tools\Request;

class ListApps extends PanelTool
{
    private const MOST = 100;

    public static function permission(): string
    {
        return Permissions::APPS_VIEW;
    }

    public function name(): string
    {
        return 'list_apps';
    }

    public function description(): string
    {
        return 'Every app on this server with its status, stack, domains and newest deployment.';
    }

    protected function read(Request $request): array
    {
        return [
            'total' => App::query()->count(),
            'apps' => App::query()->with(['latestDeployment', 'activeDeployment', 'domains'])->orderBy('name')->limit(self::MOST)->get()
                ->map(fn (App $app) => [
                    'slug' => $app->slug,
                    'name' => $app->name,
                    'page' => "/apps/{$app->slug}",
                    'status' => $app->status()->value,
                    'stack' => $app->stack?->label(),
                    'domains' => $app->domains->pluck('name')->sort()->values()->all(),
                    'live_deployment' => $app->activeDeployment?->number,
                    'newest_deployment' => $this->deployment($app->latestDeployment, $app),
                ])->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function deployment(?Deployment $deployment, App $app): ?array
    {
        return $deployment === null ? null : [
            'number' => $deployment->number,
            'status' => $deployment->status->value,
            'started_at' => $this->time($deployment->created_at),
            'error' => $this->short($deployment->error, 200, $app),
        ];
    }
}
