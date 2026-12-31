<?php

namespace App\Ai\Tools;

use App\Auth\Permissions;
use App\Enums\SourceType;
use App\Models\App;
use App\Models\AppDatabaseLink;
use App\Models\AppLink;
use App\Models\AppProcess;
use App\Models\AppVolume;
use App\Models\Deployment;
use App\Presenters\AppPresenter;

class ShowApp extends AppTool
{
    private const DEPLOYMENTS = 10;

    public function name(): string
    {
        return 'show_app';
    }

    public function description(): string
    {
        return 'One app in detail: source, port, health check, limits, deploying on push, safe deployments, processes, volumes and their nightly backups, domains with HTTPS, linked databases and its last deployments with their errors. It has no logs and no values of variables.';
    }

    protected function readApp(App $app): array
    {
        $app->load(['activeDeployment', 'latestDeployment', 'domains.app.certificate', 'certificate']);

        return [
            'slug' => $app->slug,
            'name' => $app->name,
            'page' => "/apps/{$app->slug}",
            'status' => $app->status()->value,
            'setup_unfinished_at_step' => $app->setup_step?->value,
            'stack' => $app->stack?->label(),
            'ready_made_app' => AppPresenter::template($app)['name'] ?? null,
            'source' => $app->source_type === SourceType::Git ? ['git' => $app->git_url, 'branch' => $app->git_branch] : $app->source_type->value,
            'deploys_when_the_branch_is_pushed' => match (true) {
                $app->source_type !== SourceType::Git => 'not possible: it does not come from Git',
                $app->github_auto_deploy => 'yes, through GitHub',
                $app->webhook_secret !== null => 'when the repository calls the webhook of this app',
                default => 'no',
            },
            'watches_new_releases_and_rolls_back' => $app->watch_enabled ? "yes, for {$app->watch_minutes} minutes" : 'no',
            'gradual_rollout' => $app->rollout_enabled,
            'sends_alerts' => $app->alerts_enabled,
            'container_port' => $app->container_port,
            'health_check_path' => $app->health_path,
            'health_check_seconds' => $app->health_timeout,
            'deploy_strategy' => $app->strategy()->value,
            'memory_limit_mb' => $app->memory_limit_mb,
            'cpu_limit' => $app->cpu_limit === null ? null : (float) $app->cpu_limit,
            'runs_a_release_command' => $app->release_command !== null || $app->release_script !== null,
            'has_custom_nginx_directives' => $app->nginx_custom !== null,
            'changes_not_applied_yet' => $app->hasPendingChanges(),
            'locked_against_deletion' => $app->isLocked(),
            'processes' => $app->processes()->get()->map(fn (AppProcess $p) => [
                'name' => $p->name, 'kind' => $p->kind->value, 'enabled' => $p->enabled, 'replicas' => $p->replicas, 'memory_limit_mb' => $p->memory_limit_mb,
            ])->all(),
            'volumes' => $app->volumes()->orderBy('id')->get()->map(fn (AppVolume $v) => [
                'name' => $v->name, 'path' => $v->path, 'nightly_backup' => $v->nightly_backup,
            ])->all(),
            'domains' => $app->domains->sortBy('name')->map(fn ($d) => ['name' => $d->name, 'dns' => $d->status->value, 'https' => AppPresenter::domain($d)['tls'], 'redirects_to' => $d->redirect_to])->values()->all(),
            ...$this->links($app),
            'last_deployments' => $app->deployments()->latest('number')->limit(self::DEPLOYMENTS)->get()
                ->map(fn (Deployment $d) => $this->deployment($d, $app))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function links(App $app): array
    {
        if (! $this->user->can(Permissions::APPS_LINKS)) {
            return [];
        }

        return [
            'linked_databases' => $app->databaseLinks()->with('database.server')->get()->map(fn (AppDatabaseLink $l) => [
                'database' => $l->database->name, 'server' => $l->database->server->slug, 'server_status' => $l->database->server->status->value, 'variables_begin_with' => $l->env_prefix,
                ...($this->user->can(Permissions::DATABASES_VIEW) ? ['remote_access_of_the_server' => $this->remoteAccess($l->database->server)] : []),
            ])->all(),
            'linked_apps' => $app->links()->with('target')->get()->map(fn (AppLink $l) => ['app' => $l->target->slug, 'variables_begin_with' => $l->env_prefix])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function deployment(Deployment $deployment, App $app): array
    {
        $d = AppPresenter::deployment($deployment, $app);

        return [
            'number' => $d['number'],
            'live' => $app->active_deployment_id === $deployment->id,
            'page' => "/apps/{$app->slug}/deployments/{$deployment->number}",
            'status' => $d['status'],
            'stopped_at_stage' => $d['finished'] && $deployment->error !== null ? $d['stage'] : null,
            'commit' => $d['commit'],
            'commit_message' => $this->short($d['commit_message'], 120, $app),
            'kind' => match (true) {
                $d['is_rollback'] => 'roll back',
                $d['is_apply'] => 'settings applied',
                default => 'deployment',
            },
            'can_roll_back_to_it' => $d['can_roll_back'],
            'error' => $this->short($d['error'], app: $app),
            'started_at' => $d['created_at'],
            'took_seconds' => $d['duration_seconds'],
        ];
    }
}
