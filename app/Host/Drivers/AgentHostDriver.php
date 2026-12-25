<?php

namespace App\Host\Drivers;

use App\Host\Data\CertificateInfo;
use App\Host\Data\CertificateRequest;
use App\Host\Data\ContainerInfo;
use App\Host\Data\ContainerSpec;
use App\Host\Data\ContainerUsage;
use App\Host\Data\DatabaseTarget;
use App\Host\Data\DatabaseTls;
use App\Host\Data\DatabaseToolSession;
use App\Host\Data\DnsChallenge;
use App\Host\Data\DockerDiagnosis;
use App\Host\Data\DockerInfo;
use App\Host\Data\HostInfo;
use App\Host\Data\ImageBuildSpec;
use App\Host\Data\ImageInfo;
use App\Host\Data\NetworkAttachment;
use App\Host\Data\NetworkInfo;
use App\Host\Data\NginxSite;
use App\Host\Data\NginxStatus;
use App\Host\Data\NginxTestResult;
use App\Host\Data\PublicAddresses;
use App\Host\Data\RemoteListener;
use App\Host\Data\ResourceName;
use App\Host\Data\ResourceUsage;
use App\Host\Data\SecurityUpdates;
use App\Host\Data\SystemStatus;
use App\Host\Data\TaskSpec;
use App\Host\Data\TrafficStat;
use App\Host\Data\VolumeEntry;
use App\Host\Data\VolumeFilePreview;
use App\Host\Data\VolumeListing;
use App\Host\Data\VolumeUsage;
use App\Host\Exceptions\DockerUnavailable;
use App\Host\Exceptions\HostOperationFailed;
use App\Host\Exceptions\RemotePortInUse;
use App\Host\HostDriver;
use DateTimeImmutable;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Performs host operations through commypanel-agent over its Unix socket.
 */
class AgentHostDriver implements HostDriver
{
    public function __construct(private readonly string $socketPath) {}

    public function systemStatus(): SystemStatus
    {
        // Every page asks for this (see HostHealth), so a hung agent must not stall them.
        $data = $this->handle($this->request(fn () => $this->client(timeout: 6)->get('/v1/status')));

        return new SystemStatus(
            dockerAvailable: (bool) ($data['docker_available'] ?? false),
            nginxAvailable: (bool) ($data['nginx_available'] ?? false),
            diskFreeBytes: (int) ($data['disk_free_bytes'] ?? 0),
            diskTotalBytes: (int) ($data['disk_total_bytes'] ?? 0),
        );
    }

    public function publicAddresses(): PublicAddresses
    {
        $data = $this->send('get', '/v1/system/addresses');
        $clean = fn ($list) => array_values(array_filter(array_map('strval', (array) $list), fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false));
        $one = fn ($ip) => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;

        return new PublicAddresses($clean($data['ipv4'] ?? []), $clean($data['ipv6'] ?? []), $one($data['primary_ipv4'] ?? null), $one($data['primary_ipv6'] ?? null));
    }

    public function securityUpdates(): SecurityUpdates
    {
        $data = $this->send('get', '/v1/system/updates');
        $text = fn ($value, string $pattern, int $max = 100) => is_string($value) && strlen($value) <= $max && preg_match($pattern, $value) === 1;

        $packages = [];

        foreach ((array) ($data['packages'] ?? []) as $package) {
            $package = (array) $package;

            // The agent is trusted, but these end up in a page and in chat messages: only plain package facts pass.
            if (! $text($package['name'] ?? null, '/^[a-z0-9][a-z0-9.+-]*$/')
                || ! $text($package['installed'] ?? null, '/^[A-Za-z0-9.+~:-]+$/')
                || ! $text($package['candidate'] ?? null, '/^[A-Za-z0-9.+~:-]+$/')
                || ! in_array($package['component'] ?? null, ['nginx', 'php', 'docker'], true)
                || ! in_array($package['kind'] ?? null, ['security', 'vendor', 'update'], true)) {
                continue;
            }

            $packages[] = [
                'name' => $package['name'], 'installed' => $package['installed'], 'candidate' => $package['candidate'],
                'component' => $package['component'], 'kind' => $package['kind'],
            ];
        }

        $restarts = [];

        foreach ((array) ($data['restarts'] ?? []) as $restart) {
            $service = ((array) $restart)['service'] ?? null;

            if ($text($service, '/^[a-z0-9][a-z0-9@._-]*$/', 60)) {
                $restarts[] = $service;
            }
        }

        $refreshed = (int) ($data['lists_refreshed_at'] ?? 0);

        return new SecurityUpdates(
            supported: (bool) ($data['supported'] ?? false),
            listsRefreshedAt: $refreshed > 0 ? $refreshed : null,
            packages: $packages,
            restarts: array_values(array_unique($restarts)),
            error: is_string($data['error'] ?? null) ? mb_substr($data['error'], 0, 200) : null,
        );
    }

    public function systemInfo(): HostInfo
    {
        $data = $this->send('get', '/v1/system/info');
        $info = $data['info'] ?? [];
        $load = array_values($info['load'] ?? []);

        return new HostInfo(
            hostname: (string) ($info['hostname'] ?? ''),
            os: (string) ($info['os'] ?? ''),
            kernel: (string) ($info['kernel'] ?? ''),
            arch: (string) ($info['arch'] ?? ''),
            cpus: (int) ($info['cpus'] ?? 0),
            uptimeSeconds: (int) ($info['uptime_seconds'] ?? 0),
            load: [(float) ($load[0] ?? 0), (float) ($load[1] ?? 0), (float) ($load[2] ?? 0)],
            memTotalBytes: (int) ($info['mem_total_bytes'] ?? 0),
            memAvailableBytes: (int) ($info['mem_available_bytes'] ?? 0),
            diskTotalBytes: (int) ($info['disk_total_bytes'] ?? 0),
            diskFreeBytes: (int) ($info['disk_free_bytes'] ?? 0),
            services: array_values(array_map(
                fn (array $s) => ['name' => (string) ($s['name'] ?? ''), 'state' => (string) ($s['state'] ?? 'unknown')],
                $info['services'] ?? [],
            )),
            agentVersion: (string) ($data['version'] ?? ''),
        );
    }

    public function resourceUsage(bool $history = false): ResourceUsage
    {
        $d = $this->send('get', '/v1/system/usage'.($history ? '?history=1' : ''));
        $h = $d['host'] ?? [];

        return new ResourceUsage(
            intervalMs: (int) ($d['interval_ms'] ?? 2000),
            now: (int) ($d['now'] ?? 0),
            host: [
                'ready' => (bool) ($h['ready'] ?? false),
                'cpu_percent' => (float) ($h['cpu_percent'] ?? 0),
                'cpus' => (int) ($h['cpus'] ?? 0),
                'mem_total' => (int) ($h['mem_total'] ?? 0),
                'mem_used' => (int) ($h['mem_used'] ?? 0),
                'disk_total' => (int) ($h['disk_total'] ?? 0),
                'disk_used' => (int) ($h['disk_used'] ?? 0),
                'net_rx_bps' => (float) ($h['net_rx_bps'] ?? 0),
                'net_tx_bps' => (float) ($h['net_tx_bps'] ?? 0),
            ],
            hostHistory: $this->samples($d['host_history'] ?? []),
            containers: array_values(array_map(fn (array $c) => new ContainerUsage(
                name: (string) ($c['name'] ?? ''),
                t: (int) ($c['t'] ?? 0),
                cpuPercent: (float) ($c['cpu_percent'] ?? 0),
                memUsed: (int) ($c['mem_used'] ?? 0),
                memLimit: (int) ($c['mem_limit'] ?? 0),
                netRxBps: (float) ($c['net_rx_bps'] ?? 0),
                netTxBps: (float) ($c['net_tx_bps'] ?? 0),
                history: $this->samples($c['history'] ?? []),
            ), $d['containers'] ?? [])),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $samples
     * @return list<array{t: int, cpu: float, mem: int, rx: float, tx: float}>
     */
    private function samples(array $samples): array
    {
        return array_values(array_map(fn (array $s) => [
            't' => (int) ($s['t'] ?? 0),
            'cpu' => (float) ($s['cpu'] ?? 0),
            'mem' => (int) ($s['mem'] ?? 0),
            'rx' => (float) ($s['rx'] ?? 0),
            'tx' => (float) ($s['tx'] ?? 0),
        ], $samples));
    }

    public function dockerInfo(): DockerInfo
    {
        $d = $this->send('get', '/v1/docker/info');

        return new DockerInfo(
            available: (bool) ($d['available'] ?? false),
            error: isset($d['error']) ? (string) $d['error'] : null,
            serverVersion: (string) ($d['server_version'] ?? ''),
            apiVersion: (string) ($d['api_version'] ?? ''),
            os: (string) ($d['os'] ?? ''),
            arch: (string) ($d['arch'] ?? ''),
            kernelVersion: (string) ($d['kernel_version'] ?? ''),
            storageDriver: (string) ($d['storage_driver'] ?? ''),
            cgroupDriver: (string) ($d['cgroup_driver'] ?? ''),
            containers: (int) ($d['containers'] ?? 0),
            running: (int) ($d['running'] ?? 0),
            paused: (int) ($d['paused'] ?? 0),
            stopped: (int) ($d['stopped'] ?? 0),
            images: (int) ($d['images'] ?? 0),
            cpus: (int) ($d['cpus'] ?? 0),
            memTotalBytes: (int) ($d['mem_total_bytes'] ?? 0),
        );
    }

    public function dockerDiagnosis(): DockerDiagnosis
    {
        $d = $this->send('get', '/v1/docker/diagnose');

        return new DockerDiagnosis(
            available: (bool) ($d['available'] ?? false),
            error: isset($d['error']) ? (string) $d['error'] : null,
            service: (string) ($d['service'] ?? 'unknown'),
            socket: (string) ($d['socket'] ?? 'unknown'),
            journal: (string) ($d['journal'] ?? ''),
        );
    }

    public function restartDocker(): void
    {
        $this->handle($this->request(fn () => $this->client(timeout: 150)->post('/v1/docker/restart')));
    }

    public function listImages(): array
    {
        $data = $this->send('get', '/v1/docker/images');

        return array_values(array_map(fn (array $i) => new ImageInfo(
            tags: array_values(array_map('strval', $i['tags'] ?? [])),
            sizeBytes: (int) ($i['size_bytes'] ?? 0),
            created: (int) ($i['created'] ?? 0),
        ), $data['images'] ?? []));
    }

    public function nginxStatus(): NginxStatus
    {
        $d = $this->send('get', '/v1/nginx/status');

        return new NginxStatus(
            available: (bool) ($d['available'] ?? false),
            running: (bool) ($d['running'] ?? false),
            version: (string) ($d['version'] ?? ''),
            configOk: (bool) ($d['config_ok'] ?? false),
            configOutput: (string) ($d['config_output'] ?? ''),
            sites: array_values(array_map(fn (array $s) => [
                'name' => (string) ($s['name'] ?? ''),
                'domains' => array_values(array_map('strval', $s['domains'] ?? [])),
                'https' => (bool) ($s['https'] ?? false),
                'modified' => (int) ($s['modified'] ?? 0),
            ], $d['sites'] ?? [])),
        );
    }

    public function testNginx(): NginxTestResult
    {
        $d = $this->send('post', '/v1/nginx/test');

        return new NginxTestResult((bool) ($d['ok'] ?? false), (string) ($d['output'] ?? ''));
    }

    public function reloadNginx(): void
    {
        $this->send('post', '/v1/nginx/reload');
    }

    public function applyNginxSite(NginxSite $site): void
    {
        $this->send('put', '/v1/nginx/sites', $this->siteBody($site));
    }

    public function renderNginxSite(NginxSite $site): string
    {
        return (string) ($this->send('post', '/v1/nginx/render', $this->siteBody($site))['config'] ?? '');
    }

    public function checkNginxCustom(string $custom): void
    {
        $this->send('post', '/v1/nginx/custom/check', ['custom' => $custom]);
    }

    /**
     * @return array<string, mixed>
     */
    private function siteBody(NginxSite $site): array
    {
        return array_filter([
            'name' => $site->name,
            'domains' => $site->domains,
            'upstream_port' => $site->upstreamPort,
            'certificate' => $site->certificate,
            'redirects' => $site->redirects === [] ? null : array_map(
                fn (string $from, string $to) => ['from' => $from, 'to' => $to],
                array_keys($site->redirects),
                array_values($site->redirects),
            ),
            'custom' => $site->custom === '' ? null : $site->custom,
            'rollout' => $site->rollout === null ? null : ['port' => $site->rollout->port, 'percent' => $site->rollout->percent],
            'access' => $site->access === null ? null : array_filter([
                'allow' => $site->access->allow,
                'auth' => $site->access->user === null ? null : ['user' => $site->access->user, 'hash' => $site->access->hash],
            ]),
        ], fn ($value) => $value !== null);
    }

    public function removeNginxSite(string $name): void
    {
        ResourceName::assertValid($name);

        $this->send('delete', '/v1/nginx/sites/'.$name);
    }

    public function trafficStats(string $site, int $from, int $to, int $step = 0): array
    {
        ResourceName::assertValid($site);

        $answer = $this->send('get', '/v1/traffic/'.$site.'?'.http_build_query(array_filter(['from' => $from, 'to' => $to, 'step' => $step ?: null])));
        $out = [];

        foreach ((array) ($answer['ports'] ?? []) as $port => $stat) {
            $out[(int) $port] = new TrafficStat(
                requests: (int) ($stat['requests'] ?? 0),
                errors: (int) ($stat['errors'] ?? 0),
                p50: (float) ($stat['p50_ms'] ?? 0),
                p95: (float) ($stat['p95_ms'] ?? 0),
                p99: (float) ($stat['p99_ms'] ?? 0),
                series: array_values(array_map(fn (array $p) => ['t' => (int) $p['t'], 'requests' => (int) ($p['requests'] ?? 0), 'errors' => (int) ($p['errors'] ?? 0)], (array) ($stat['series'] ?? []))),
            );
        }

        return $out;
    }

    public function buildImage(ImageBuildSpec $spec, ?callable $onOutput = null): void
    {
        $this->stream('/v1/docker/images/build', array_filter([
            'tag' => $spec->tag,
            'context_path' => $spec->contextPath,
            'dockerfile' => $spec->dockerfile,
            'no_cache' => $spec->fresh,
        ], fn ($value) => $value !== false), 3600, $onOutput, 'The build output ended unexpectedly.');
    }

    public function runTask(TaskSpec $spec, ?callable $onOutput = null): int
    {
        $stream = $this->stream('/v1/docker/tasks', array_filter([
            'name' => $spec->name,
            'image' => $spec->image,
            'command' => $spec->command,
            'env' => $spec->env,
            'volumes' => array_map(fn ($volume) => [
                'source' => $volume->source,
                'target' => $volume->target,
                'read_only' => $volume->readOnly,
            ], $spec->volumes),
            'memory_mb' => $spec->memoryLimitMb,
            'cpus' => $spec->cpuLimit,
            'network' => $spec->network,
            'networks' => array_map(fn (NetworkAttachment $n) => array_filter(['name' => $n->name, 'aliases' => $n->aliases], fn ($v) => $v !== []), $spec->networks),
            'timeout_seconds' => $spec->timeoutSeconds,
        ], fn ($value) => $value !== null && $value !== []), $spec->timeoutSeconds + 60, $onOutput, 'The command output ended unexpectedly.');

        return (int) $stream->exitCode;
    }

    /**
     * POST to an endpoint that answers with newline-delimited JSON, passing
     * log lines on as they arrive.
     *
     * @param  array<string, mixed>  $body
     * @param  (callable(string): void)|null  $onOutput
     */
    private function stream(string $path, array $body, int $timeout, ?callable $onOutput, string $cutOff): BuildStream
    {
        $stream = new BuildStream($onOutput);

        // Guzzle's `stream` option would switch to a handler that ignores the
        // Unix socket, so the response is written into a sink that feeds the parser.
        $sink = FnStream::decorate(Utils::streamFor(''), [
            'write' => function (string $chunk) use ($stream): int {
                $stream->write($chunk);

                return strlen($chunk);
            },
        ]);

        $response = $this->request(fn () => $this->client(timeout: $timeout)
            ->withOptions(['sink' => $sink])
            ->post($path, $body));

        if (! $stream->received) {
            $stream->write($response->body());
        }

        $stream->finish();

        if ($response->failed()) {
            $this->throwFor($response->status(), $stream->error);
        }

        if ($stream->error !== null) {
            throw new HostOperationFailed($stream->error);
        }

        if (! $stream->finished) {
            throw new HostOperationFailed($cutOff);
        }

        return $stream;
    }

    public function runContainer(ContainerSpec $spec): void
    {
        $this->send('post', '/v1/docker/containers', array_filter([
            'name' => $spec->name,
            'image' => $spec->image,
            'host_port' => $spec->hostPort,
            'container_port' => $spec->containerPort,
            'env' => $spec->env,
            'volumes' => array_map(fn ($volume) => [
                'source' => $volume->source,
                'target' => $volume->target,
                'read_only' => $volume->readOnly,
            ], $spec->volumes),
            'memory_mb' => $spec->memoryLimitMb,
            'cpus' => $spec->cpuLimit,
            'network' => $spec->network,
            'aliases' => $spec->aliases,
            'database_tls' => $spec->databaseTls ?: null,
            'command' => $spec->command,
            'stop_timeout' => $spec->stopTimeout ?: null,
            'restart' => $spec->restart,
            'process' => $spec->process,
            'networks' => array_map(fn (NetworkAttachment $n) => array_filter(['name' => $n->name, 'aliases' => $n->aliases], fn ($v) => $v !== []), $spec->networks),
        ], fn ($value) => $value !== null && $value !== []));
    }

    public function stopContainer(string $name): void
    {
        ResourceName::assertValid($name);

        $this->send('post', "/v1/docker/containers/{$name}/stop");
    }

    public function startContainer(string $name): void
    {
        ResourceName::assertValid($name);

        $this->send('post', "/v1/docker/containers/{$name}/start");
    }

    public function restartContainer(string $name): void
    {
        ResourceName::assertValid($name);

        $this->send('post', "/v1/docker/containers/{$name}/restart");
    }

    public function removeContainer(string $name): void
    {
        ResourceName::assertValid($name);

        $this->send('delete', "/v1/docker/containers/{$name}");
    }

    public function issueCertificate(CertificateRequest $request): CertificateInfo
    {
        // Issuing waits for Let's Encrypt to validate every domain.
        $response = $this->request(fn () => $this->client(timeout: 400)->post('/v1/certificates/issue', array_filter([
            'name' => $request->name,
            'domains' => $request->domains,
            'email' => $request->email,
            'staging' => $request->staging,
            'agree_tos' => true,
            'dns' => $request->dns === null ? null : ['provider' => $request->dns->provider, 'token' => $request->dns->token],
        ], fn ($value) => $value !== null)));

        return $this->certificateFrom($this->handle($response));
    }

    public function prepareDnsCertificate(CertificateRequest $request): DnsChallenge
    {
        $response = $this->request(fn () => $this->client(timeout: 120)->post('/v1/certificates/dns/prepare', array_filter([
            'name' => $request->name,
            'domains' => $request->domains,
            'email' => $request->email,
            'staging' => $request->staging,
            'agree_tos' => true,
        ], fn ($value) => $value !== null)));
        $data = $this->handle($response);

        return new DnsChallenge(
            array_values(array_map(fn (array $r) => ['name' => (string) $r['name'], 'value' => (string) $r['value']], $data['records'] ?? [])),
            isset($data['expires_at']) ? new DateTimeImmutable((string) $data['expires_at']) : null,
        );
    }

    public function completeDnsCertificate(string $name): CertificateInfo
    {
        ResourceName::assertValid($name);

        // Waits for Let's Encrypt to look at the records.
        $response = $this->request(fn () => $this->client(timeout: 400)->post('/v1/certificates/dns/complete', ['name' => $name]));

        return $this->certificateFrom($this->handle($response));
    }

    public function cancelDnsCertificate(string $name): void
    {
        ResourceName::assertValid($name);

        $this->handle($this->request(fn () => $this->client()->delete("/v1/certificates/dns/{$name}")));
    }

    public function checkCloudflare(#[\SensitiveParameter] string $token, string $domain): string
    {
        $data = $this->handle($this->request(fn () => $this->client(timeout: 60)->post('/v1/dns/cloudflare/check', ['token' => $token, 'domain' => $domain])));

        return (string) ($data['zone'] ?? '');
    }

    public function certificateInfo(string $name): ?CertificateInfo
    {
        ResourceName::assertValid($name);

        $response = $this->request(fn () => $this->client()->get("/v1/certificates/{$name}"));

        if ($response->status() === 404) {
            return null;
        }

        return $this->certificateFrom($this->handle($response));
    }

    public function removeCertificate(string $name): void
    {
        ResourceName::assertValid($name);

        $this->send('delete', "/v1/certificates/{$name}");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function certificateFrom(array $data): CertificateInfo
    {
        return new CertificateInfo(
            name: (string) ($data['name'] ?? ''),
            domains: array_values(array_map('strval', $data['domains'] ?? [])),
            notBefore: new DateTimeImmutable((string) ($data['not_before'] ?? 'now')),
            notAfter: new DateTimeImmutable((string) ($data['not_after'] ?? 'now')),
            issuer: (string) ($data['issuer'] ?? ''),
        );
    }

    public function removeImage(string $tag): void
    {
        $this->send('post', '/v1/docker/images/remove', ['tag' => $tag]);
    }

    public function listContainers(): array
    {
        $data = $this->send('get', '/v1/docker/containers');

        return array_values(array_map(fn (array $c) => new ContainerInfo(
            name: (string) ($c['name'] ?? ''),
            image: (string) ($c['image'] ?? ''),
            state: (string) ($c['state'] ?? ''),
            status: (string) ($c['status'] ?? ''),
            created: (int) ($c['created'] ?? 0),
            networks: array_values(array_map(fn (array $n) => ['name' => (string) ($n['name'] ?? ''), 'ip' => (string) ($n['ip'] ?? '')], $c['networks'] ?? [])),
            ports: array_values(array_map(fn (array $p) => [
                'container' => (int) ($p['container'] ?? 0),
                'host' => (int) ($p['host'] ?? 0),
                'host_ip' => (string) ($p['host_ip'] ?? ''),
                'protocol' => (string) ($p['protocol'] ?? 'tcp'),
            ], $c['ports'] ?? [])),
            mounts: array_values(array_map(fn (array $m) => [
                'source' => (string) ($m['source'] ?? ''),
                'destination' => (string) ($m['destination'] ?? ''),
                'read_only' => (bool) ($m['read_only'] ?? false),
            ], $c['mounts'] ?? [])),
        ), $data['containers'] ?? []));
    }

    public function removeNetwork(string $name): void
    {
        ResourceName::assertValid($name);

        $this->send('post', '/v1/docker/networks/remove', ['name' => $name]);
    }

    public function pullImage(string $image): void
    {
        // A first download can take minutes.
        $this->handle($this->request(fn () => $this->client(timeout: 900)->post('/v1/images/pull', ['image' => $image])));
    }

    public function ensureDatabaseTls(string $server, string $engine, array $hosts): DatabaseTls
    {
        ResourceName::assertValid($server);
        $data = $this->send('post', '/v1/databases/tls', ['server' => $server, 'engine' => $engine, 'hosts' => $hosts]);
        $pem = $data['ca_pem'] ?? null;

        if (! is_string($pem) || ! str_contains($pem, 'BEGIN CERTIFICATE')) {
            throw new HostOperationFailed('The agent did not return a certificate.');
        }

        return new DatabaseTls($pem, (bool) ($data['changed'] ?? false));
    }

    public function openDatabaseRemote(string $server, string $engine, int $port, array $allow, int $expiresAt): void
    {
        ResourceName::assertValid($server);
        $response = $this->request(fn () => $this->client()->post('/v1/databases/remote/open', [
            'server' => $server, 'engine' => $engine, 'port' => $port, 'allow' => $allow, 'expires_at' => $expiresAt,
        ]));

        if ($response->status() === 409) {
            throw new RemotePortInUse('Agent error: '.($response->json('error') ?? 'port in use'));
        }

        $this->handle($response);
    }

    public function closeDatabaseRemote(string $server): void
    {
        ResourceName::assertValid($server);
        $this->send('post', '/v1/databases/remote/close', ['server' => $server]);
    }

    public function databaseRemoteListeners(): array
    {
        $out = [];

        foreach ((array) ($this->send('get', '/v1/databases/remote')['listeners'] ?? []) as $row) {
            if (is_array($row) && is_string($row['server'] ?? null)) {
                $out[] = new RemoteListener($row['server'], (int) ($row['port'] ?? 0), array_values(array_map('strval', (array) ($row['allow'] ?? []))), (int) ($row['expires_at'] ?? 0), (int) ($row['connections'] ?? 0), (int) ($row['total'] ?? 0));
            }
        }

        return $out;
    }

    public function databaseReady(DatabaseTarget $server): bool
    {
        $data = $this->send('post', '/v1/databases/ready', $this->target($server));

        return (bool) ($data['ready'] ?? false);
    }

    public function createDatabase(DatabaseTarget $server, string $database, string $user, #[\SensitiveParameter] string $password, bool $admin = false): void
    {
        // `admin` gives the user full rights on the whole server: only a server made for one app.
        $this->send('post', '/v1/databases/create', [...$this->target($server), 'database' => $database, 'user' => $user, 'password' => $password, ...($admin ? ['admin' => true] : [])]);
    }

    public function dropDatabase(DatabaseTarget $server, string $database, string $user): void
    {
        $this->send('post', '/v1/databases/drop', [...$this->target($server), 'database' => $database, 'user' => $user]);
    }

    public function setDatabasePassword(DatabaseTarget $server, string $user, #[\SensitiveParameter] string $password): void
    {
        $this->send('post', '/v1/databases/password', [...$this->target($server), 'user' => $user, 'password' => $password]);
    }

    public function setDatabasePrivileges(DatabaseTarget $server, string $database, string $user, string $scope, array $privileges, bool $grantOption = false): void
    {
        $this->send('post', '/v1/databases/privileges', [...$this->target($server), 'database' => $database, 'user' => $user, 'scope' => $scope, 'privileges' => $privileges, 'grant_option' => $grantOption]);
    }

    public function dumpDatabase(DatabaseTarget $server, string $database, string $toPath): void
    {
        $partial = $toPath.'.part';

        try {
            $response = $this->request(fn () => $this->client(timeout: 1900)->sink($partial)
                ->post('/v1/databases/dump', [...$this->target($server), 'database' => $database]));

            if ($response->failed()) {
                // The agent answered with a JSON error, which went into the file.
                $error = json_decode((string) @file_get_contents($partial), true);
                $this->throwFor($response->status(), is_array($error) ? ($error['error'] ?? null) : null);
            }

            // A real dump is gzip; anything else is not one, whatever the status said.
            $head = (string) @file_get_contents($partial, false, null, 0, 2);

            if ($head !== "\x1f\x8b") {
                throw new HostOperationFailed('The agent did not send a dump.');
            }

            if (! @rename($partial, $toPath)) {
                throw new HostOperationFailed('The dump could not be saved.');
            }
        } finally {
            if (file_exists($partial)) {
                @unlink($partial);
            }
        }
    }

    public function backupVolume(string $app, string $name, string $toPath): void
    {
        ResourceName::assertValid($app);
        ResourceName::assertValid($name);
        $partial = $toPath.'.part';

        try {
            $response = $this->request(fn () => $this->client(timeout: 3700)->sink($partial)
                ->post('/v1/volumes/backup', ['app' => $app, 'name' => $name]));

            if ($response->failed()) {
                // The agent answered with a JSON error, which went into the file.
                $error = json_decode((string) @file_get_contents($partial), true);
                $this->throwFor($response->status(), is_array($error) ? ($error['error'] ?? null) : null);
            }

            if ((string) @file_get_contents($partial, false, null, 0, 2) !== "\x1f\x8b") {
                throw new HostOperationFailed('The agent did not send an archive.');
            }

            if (! @rename($partial, $toPath)) {
                throw new HostOperationFailed('The archive could not be saved.');
            }
        } finally {
            if (file_exists($partial)) {
                @unlink($partial);
            }
        }
    }

    public function startDatabaseTool(string $engine, string $server, string $database, string $user, #[\SensitiveParameter] string $password, string $publicBase): DatabaseToolSession
    {
        ResourceName::assertValid($server);

        $data = $this->send('post', '/v1/dbtools/start', [
            'engine' => $engine, 'server' => $server, 'database' => $database,
            'user' => $user, 'password' => $password, 'public_base' => $publicBase,
        ]);

        return $this->toolSession($data);
    }

    public function databaseToolStatus(string $session): ?DatabaseToolSession
    {
        $this->assertSession($session);

        $response = $this->request(fn () => $this->client(timeout: 8)->get('/v1/dbtools/'.$session));

        if ($response->status() === 404) {
            return null;
        }

        return $this->toolSession($this->handle($response));
    }

    public function databaseToolTicket(string $session): string
    {
        $this->assertSession($session);
        $ticket = $this->send('post', '/v1/dbtools/'.$session.'/ticket')['ticket'] ?? null;

        if (! is_string($ticket) || $ticket === '') {
            throw new HostOperationFailed('The agent did not give a ticket.');
        }

        return $ticket;
    }

    public function stopDatabaseTool(string $session): void
    {
        $this->assertSession($session);
        $this->send('post', '/v1/dbtools/'.$session.'/stop');
    }

    private function assertSession(string $session): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $session) !== 1) {
            throw new InvalidArgumentException('Invalid tool session.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toolSession(array $data): DatabaseToolSession
    {
        return new DatabaseToolSession(
            id: (string) ($data['id'] ?? ''),
            stage: (string) ($data['stage'] ?? ''),
            tool: (string) ($data['tool'] ?? ''),
            server: (string) ($data['server'] ?? ''),
            database: (string) ($data['database'] ?? ''),
            error: isset($data['error']) ? (string) $data['error'] : null,
        );
    }

    public function restoreDatabase(DatabaseTarget $server, string $database, string $user, string $serverSlug, string $file, string $mode = 'new'): void
    {
        ResourceName::assertValid($serverSlug);

        // Loading a large dump takes as long as making it did (the agent stops at 30 minutes).
        $response = $this->request(fn () => $this->client(timeout: 1900)
            ->post('/v1/databases/restore', [...$this->target($server), 'database' => $database, 'user' => $user, 'server' => $serverSlug, 'file' => $file] + ($mode === 'replace' ? ['mode' => 'replace'] : [])));

        $this->handle($response);
    }

    public function restoreVolume(string $app, string $name, string $archive): array
    {
        ResourceName::assertValid($app);
        ResourceName::assertValid($name);

        // Unpacking is as slow as the archive was to make (the agent stops at an hour).
        $response = $this->request(fn () => $this->client(timeout: 3700)
            ->post('/v1/volumes/restore', ['app' => $app, 'volume' => $name, 'archive' => $archive]));
        $d = $this->handle($response);

        return ['files' => (int) ($d['files'] ?? 0), 'bytes' => (int) ($d['bytes'] ?? 0)];
    }

    public function removeDatabaseData(string $server): void
    {
        ResourceName::assertValid($server);

        $this->send('post', '/v1/databases/remove-data', ['server' => $server]);
    }

    public function connectNetwork(string $container, string $network, array $aliases = []): void
    {
        ResourceName::assertValid($container);
        ResourceName::assertValid($network);

        $this->send('post', '/v1/docker/networks/connect', array_filter(['container' => $container, 'network' => $network, 'aliases' => $aliases], fn ($v) => $v !== []));
    }

    public function disconnectNetwork(string $container, string $network): void
    {
        ResourceName::assertValid($container);
        ResourceName::assertValid($network);

        $this->send('post', '/v1/docker/networks/disconnect', ['container' => $container, 'network' => $network]);
    }

    public function pruneLinkNetworks(): array
    {
        $data = $this->send('post', '/v1/docker/networks/prune');

        return array_values(array_map('strval', $data['removed'] ?? []));
    }

    /**
     * @return array{container: string, engine: string, root_password: string}
     */
    private function target(DatabaseTarget $server): array
    {
        return ['container' => $server->container, 'engine' => $server->engine, 'root_password' => $server->rootPassword];
    }

    public function createTerminalTicket(string $container, string $origin): string
    {
        ResourceName::assertValid($container);

        $data = $this->send('post', '/v1/terminal/tickets', ['container' => $container, 'origin' => $origin]);
        $ticket = $data['ticket'] ?? null;

        if (! is_string($ticket) || $ticket === '') {
            throw new HostOperationFailed('The agent did not return a terminal ticket.');
        }

        return $ticket;
    }

    public function listNetworks(): array
    {
        $data = $this->send('get', '/v1/docker/networks');

        return array_values(array_map(fn (array $n) => new NetworkInfo(
            name: (string) ($n['name'] ?? ''),
            driver: (string) ($n['driver'] ?? ''),
            subnet: (string) ($n['subnet'] ?? ''),
            gateway: (string) ($n['gateway'] ?? ''),
            internal: (bool) ($n['internal'] ?? false),
            containers: array_values(array_map(fn (array $c) => ['name' => (string) ($c['name'] ?? ''), 'ip' => (string) ($c['ip'] ?? '')], $n['containers'] ?? [])),
        ), $data['networks'] ?? []));
    }

    public function containerLogs(string $name, int $tail = 200): string
    {
        ResourceName::assertValid($name);

        $data = $this->send('get', "/v1/docker/containers/{$name}/logs?tail={$tail}");

        return (string) ($data['logs'] ?? '');
    }

    public function removeVolumes(string $app, ?string $name = null): void
    {
        ResourceName::assertValid($app);

        $this->send('post', '/v1/volumes/remove', ['app' => $app, 'name' => $name ?? '']);
    }

    public function listVolumes(string $app): array
    {
        ResourceName::assertValid($app);

        $data = $this->send('get', "/v1/volumes/{$app}");

        return array_values(array_map(fn (array $v) => new VolumeUsage(
            name: (string) ($v['name'] ?? ''),
            bytes: (int) ($v['bytes'] ?? 0),
            files: (int) ($v['files'] ?? 0),
            partial: (bool) ($v['partial'] ?? false),
        ), $data['volumes'] ?? []));
    }

    public function browseVolume(string $app, string $name, string $path = ''): VolumeListing
    {
        $data = $this->send('get', $this->volumeUrl($app, $name, 'dir'), $path === '' ? [] : ['path' => $path]);

        return new VolumeListing(
            array_values(array_map(fn (array $e) => new VolumeEntry(
                name: (string) ($e['name'] ?? ''),
                kind: (string) ($e['kind'] ?? 'other'),
                size: (int) ($e['size'] ?? 0),
                modified: (int) ($e['modified'] ?? 0),
            ), $data['entries'] ?? [])),
            (bool) ($data['truncated'] ?? false),
        );
    }

    public function previewVolumeFile(string $app, string $name, string $path): VolumeFilePreview
    {
        $data = $this->send('get', $this->volumeUrl($app, $name, 'file'), ['path' => $path]);

        return new VolumeFilePreview(
            size: (int) ($data['size'] ?? 0),
            content: (string) ($data['content'] ?? ''),
            binary: (bool) ($data['binary'] ?? false),
            truncated: (bool) ($data['truncated'] ?? false),
        );
    }

    public function readVolumeFile(string $app, string $name, string $path): string
    {
        $response = $this->request(fn () => $this->client(120)->get($this->volumeUrl($app, $name, 'download'), ['path' => $path]));

        if ($response->failed()) {
            $this->throwFor($response->status(), $response->json('error'));
        }

        return $response->body();
    }

    private function volumeUrl(string $app, string $name, string $action): string
    {
        ResourceName::assertValid($app);

        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid volume name [{$name}].");
        }

        return "/v1/volumes/{$app}/{$name}/{$action}";
    }

    public function pruneDanglingImages(): int
    {
        $data = $this->send('post', '/v1/docker/images/prune');

        return (int) ($data['space_reclaimed'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $body = []): array
    {
        $response = $this->request(fn () => $this->client()->{$method}($path, $body === [] ? null : $body));

        return $this->handle($response);
    }

    private function request(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException $e) {
            throw new HostOperationFailed("The CommyPanel agent is not reachable at {$this->socketPath}.", 0, $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function handle(Response $response): array
    {
        if ($response->failed()) {
            $this->throwFor($response->status(), $response->json('error'));
        }

        return $response->json() ?? [];
    }

    private function throwFor(int $status, ?string $error): never
    {
        $message = 'Agent error: '.($error ?? "HTTP {$status}");

        throw $status === 503 ? new DockerUnavailable($message) : new HostOperationFailed($message);
    }

    private function client(int $timeout = 60): PendingRequest
    {
        return Http::baseUrl('http://agent')
            ->withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => $this->socketPath]])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(3)
            ->timeout($timeout);
    }
}
