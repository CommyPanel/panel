<?php

namespace App\Traffic;

use App\Host\Data\TrafficStat;
use App\Host\Exceptions\HostOperationFailed;
use App\Host\HostDriver;
use App\Models\App;
use App\Models\Deployment;

/**
 * Reads how an app's releases are doing from the agent. When the agent has no statistics
 * (an older agent, or turned off) everything reads as "no traffic": nothing is ever judged
 * bad on missing data.
 */
class TrafficMonitor
{
    public function __construct(private readonly HostDriver $host) {}

    /**
     * Every container of the app that served requests in the range, by port.
     *
     * @return array<int, TrafficStat>
     */
    public function ranges(App $app, int $from, int $to, int $step = 0): array
    {
        if ($to <= $from) {
            return [];
        }

        try {
            return $this->host->trafficStats($app->slug, $from, $to, $step);
        } catch (HostOperationFailed) {
            return [];
        }
    }

    /**
     * What one release's container did over a range, or null when it served nothing.
     */
    public function stat(App $app, Deployment $deployment, int $from, int $to): ?TrafficStat
    {
        if ($deployment->host_port === null) {
            return null;
        }

        return $this->ranges($app, $from, $to)[$deployment->host_port] ?? null;
    }

    /**
     * How the app's releases did over a range, the newest first.
     *
     * @return list<array{number: int, live: bool, requests: int, errors: int, error_percent: float, p95_ms: float, series: list<array{t: int, requests: int, errors: int}>}>
     */
    public function releases(App $app, int $from, int $to, int $step = 0): array
    {
        // A port can have been used by several releases over time: the newest one owns it.
        $byPort = $app->deployments()->whereNotNull('host_port')->latest('number')->limit(12)->get()
            ->sortBy('number')->keyBy('host_port');

        $releases = [];

        foreach ($this->ranges($app, $from, $to + 1, $step) as $port => $stat) {
            $deployment = $byPort->get($port);

            if ($deployment === null) {
                continue;
            }

            $releases[] = [
                'number' => $deployment->number,
                'live' => $app->active_deployment_id === $deployment->id,
                'requests' => $stat->requests,
                'errors' => $stat->errors,
                'error_percent' => round($stat->errorRate() * 100, 1),
                'p95_ms' => $stat->p95,
                'series' => $stat->series,
            ];
        }

        usort($releases, fn (array $a, array $b) => $b['number'] <=> $a['number']);

        return $releases;
    }
}
