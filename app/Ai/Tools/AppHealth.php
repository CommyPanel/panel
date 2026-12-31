<?php

namespace App\Ai\Tools;

use App\Deploy\ReleaseProcesses;
use App\Host\HostDriver;
use App\Models\App;
use App\Models\User;
use App\Traffic\TrafficMonitor;

class AppHealth extends AppTool
{
    public function __construct(
        User $user,
        private readonly HostDriver $host,
        private readonly ReleaseProcesses $processes,
        private readonly TrafficMonitor $traffic,
    ) {
        parent::__construct($user);
    }

    public function name(): string
    {
        return 'app_health';
    }

    public function description(): string
    {
        return 'How one app is doing right now: the state of its containers, their CPU and memory, and requests, errors (5xx) and response times of the last 30 minutes.';
    }

    protected function readApp(App $app): array
    {
        $live = $this->processes->lookable($app->activeDeployment()->first());

        return [
            'slug' => $app->slug,
            'status' => $app->status()->value,
            'containers' => $live === [] ? 'No version is live.' : $this->part(fn () => $this->containers($live)),
            'traffic_last_30_minutes' => array_map(
                fn (array $r) => ['deployment' => $r['number'], 'live' => $r['live'], 'requests' => $r['requests'], 'errors' => $r['errors'], 'error_percent' => $r['error_percent'], 'slowest_5_percent_above_ms' => $r['p95_ms']],
                $this->traffic->releases($app, (int) now()->timestamp - 1800, (int) now()->timestamp),
            ),
        ];
    }

    /**
     * @param  list<array{container: string, label: string, process: string}>  $live
     * @return list<array<string, mixed>>
     */
    private function containers(array $live): array
    {
        $states = collect($this->host->listContainers())->keyBy('name');
        $usage = collect($this->host->resourceUsage()->containers)->keyBy('name');

        return array_map(function (array $c) use ($states, $usage) {
            $used = $usage->get($c['container']);

            return [
                'process' => $c['label'],
                'state' => $states->get($c['container'])->state ?? 'missing',
                'docker_says' => $states->get($c['container'])?->status,
                ...($used === null ? [] : [
                    'cpu_percent_of_one_core' => $used->cpuPercent,
                    'memory_used' => $this->size($used->memUsed),
                    'memory_limit' => $this->size($used->memLimit),
                ]),
            ];
        }, $live);
    }
}
