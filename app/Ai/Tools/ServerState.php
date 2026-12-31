<?php

namespace App\Ai\Tools;

use App\Auth\Permissions;
use App\Deploy\ContainerOwners;
use App\Host\Data\ContainerUsage;
use App\Host\DiskWarning;
use App\Host\HostDriver;
use App\Host\HostUpdates;
use App\Models\User;
use App\Updates\UpdateChecker;
use Laravel\Ai\Tools\Request;

class ServerState extends PanelTool
{
    private const CONTAINERS = 10;

    public function __construct(
        User $user,
        private readonly HostDriver $host,
        private readonly HostUpdates $updates,
        private readonly UpdateChecker $panel,
    ) {
        parent::__construct($user);
    }

    public static function permission(): string
    {
        return Permissions::SERVER_VIEW;
    }

    public function name(): string
    {
        return 'server_state';
    }

    public function description(): string
    {
        return 'The server itself: load, memory, disk, the state of nginx, Docker and the services, which containers use the most memory, waiting updates and the version of CommyPanel.';
    }

    protected function read(Request $request): array
    {
        $panel = $this->panel->status();

        return [
            'page' => '/server',
            'host' => $this->part(fn () => $this->host()),
            'docker' => $this->part(fn () => $this->docker()),
            'nginx' => $this->part(fn () => $this->nginx()),
            'containers_using_most_memory' => $this->part(fn () => $this->containers()),
            'updates' => $this->updates(),
            'commypanel' => ['version' => $panel->current, 'newer_version' => $panel->available ? $panel->latest : null],
        ];
    }

    /** @return array<string, mixed> */
    private function host(): array
    {
        $info = $this->host->systemInfo();
        $disk = DiskWarning::of($info->diskTotalBytes, $info->diskFreeBytes);

        return [
            'os' => $info->os,
            'cpus' => $info->cpus,
            'load_1_5_15_minutes' => $info->load,
            'up_since' => $this->time((int) now()->timestamp - $info->uptimeSeconds),
            'memory_total' => $this->size($info->memTotalBytes),
            'memory_available' => $this->size($info->memAvailableBytes),
            'disk_total' => $this->size($info->diskTotalBytes),
            'disk_free' => $this->size($info->diskFreeBytes),
            'disk_used_percent' => $disk?->usedPercent,
            'disk_level' => $disk?->level,
            'services' => array_column($info->services, 'state', 'name'),
        ];
    }

    /** @return array<string, mixed> */
    private function docker(): array
    {
        $docker = $this->host->dockerInfo();

        return ['running' => $docker->available, 'error' => $this->short($docker->error), 'version' => $docker->serverVersion, 'containers_running' => $docker->running, 'containers_stopped' => $docker->stopped];
    }

    /** @return array<string, mixed> */
    private function nginx(): array
    {
        $nginx = $this->host->nginxStatus();

        return ['running' => $nginx->running, 'version' => $nginx->version, 'configuration_ok' => $nginx->configOk, 'configuration_error' => $nginx->configOk ? null : $this->short($nginx->configOutput, 1000)];
    }

    /** @return list<array<string, mixed>> */
    private function containers(): array
    {
        $top = collect($this->host->resourceUsage()->containers)->sortByDesc('memUsed')->take(self::CONTAINERS);
        $owners = ContainerOwners::for(array_values($top->map(fn (ContainerUsage $c) => $c->name)->all()));

        return array_values($top->map(fn (ContainerUsage $c) => [
            'container' => $c->name,
            'app' => $owners->get($c->name)?->app->slug,
            'memory_used' => $this->size($c->memUsed),
            'memory_limit' => $this->size($c->memLimit),
            'cpu_percent_of_one_core' => $c->cpuPercent,
        ])->all());
    }

    /** What the last hourly look found. An unfinished look must not read as "nothing waiting". */
    private function updates(): mixed
    {
        $found = $this->updates->snapshot();

        if ($found === null || ! $found['supported']) {
            return 'Not known.';
        }

        return [
            'checked_at' => $this->time($found['checked_at']),
            'problem' => $found['unreachable'] ? 'The last check failed, so this may be out of date.' : $this->short($found['error']),
            'waiting' => array_map(fn (array $p) => "{$p['name']} {$p['installed']} -> {$p['candidate']} ({$p['kind']})", array_slice($found['packages'], 0, 30)),
            'services_to_restart' => $found['restarts'],
        ];
    }
}
