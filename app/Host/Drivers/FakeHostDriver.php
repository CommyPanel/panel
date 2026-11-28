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
use App\Host\Data\Volume;
use App\Host\Data\VolumeEntry;
use App\Host\Data\VolumeFilePreview;
use App\Host\Data\VolumeListing;
use App\Host\Data\VolumeUsage;
use App\Host\Exceptions\DockerUnavailable;
use App\Host\Exceptions\HostOperationFailed;
use App\Host\Exceptions\RemotePortInUse;
use App\Host\HostDriver;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Records host operations instead of performing them.
 */
class FakeHostDriver implements HostDriver
{
    /** @var list<array{action: string, args: array<string, mixed>}> */
    private array $actions = [];

    private ?string $failOn = null;

    /** @var array<string, NginxSite> */
    private array $sites = [];

    /** @var list<string> */
    private array $images = [];

    /** @var array<string, ContainerSpec> */
    private array $containers = [];

    /** @var array<string, CertificateInfo> */
    private array $certificates = [];

    /** @var array<string, CertificateRequest> orders waiting for the person's TXT records, by certificate name */
    private array $dnsOrders = [];

    private ?string $dnsCompleteFails = null;

    private ?string $exitsOnStart = null;

    private ?string $cloudflareFails = null;

    /** @var array<string, true> names of containers that are stopped */
    private array $stopped = [];

    private int $taskExitCode = 0;

    private bool $dockerDown = false;

    private int $diskFreeBytes = 50 * 1024 ** 3;

    private ?string $restoreFails = null;

    private ?string $volumeRestoreFails = null;

    private ?PublicAddresses $publicAddresses = null;

    private SecurityUpdates|HostOperationFailed|null $securityUpdates = null;

    /** @var array{0: string, 1: string|null} */
    private array $toolStage = ['ready', null];

    /** @var array<string, array{tool: string, server: string, database: string}> */
    private array $toolSessions = [];

    /** @var list<string> images that were pulled */
    private array $pulledImages = [];

    /** @var array<string, array<string, array{user: string, password: string}>> container => database => its user */
    private array $databases = [];

    /** @var array<string, array<string, list<string>>> network => container => aliases (links made while running) */
    private array $connections = [];

    /** @var array<string, string> server => the hosts its certificate was made for */
    private array $tlsHosts = [];

    /** @var array<string, RemoteListener> */
    private array $remote = [];

    /** @var list<int> public ports something else holds (tests) */
    private array $busyRemotePorts = [];

    /** @var list<string> database server containers that do not answer yet */
    private array $notReady = [];

    /** @var array<string, array<string, string>> "app/volume" => relative path => content */
    private array $volumeFiles = [];

    /** Actions that need the Docker daemon; they fail while it is down. */
    private const DOCKER_ACTIONS = [
        'buildImage', 'runContainer', 'runTask', 'stopContainer', 'startContainer', 'restartContainer',
        'removeContainer', 'containerLogs', 'pruneDanglingImages', 'removeImage', 'removeNetwork',
        'pullImage', 'databaseReady', 'dumpDatabase', 'restoreDatabase', 'backupVolume', 'restoreVolume', 'startDatabaseTool', 'databaseToolStatus', 'databaseToolTicket', 'stopDatabaseTool', 'createDatabase', 'dropDatabase', 'setDatabasePassword', 'setDatabasePrivileges', 'connectNetwork', 'disconnectNetwork', 'pruneLinkNetworks',
    ];

    /**
     * How much of the (100 GB) fake disk is free, for tests of the disk warning.
     */
    public function setDiskFree(int $bytes): void
    {
        $this->diskFreeBytes = $bytes;
    }

    public function systemStatus(): SystemStatus
    {
        return new SystemStatus(dockerAvailable: ! $this->dockerDown, nginxAvailable: true, diskFreeBytes: $this->diskFreeBytes, diskTotalBytes: 100 * 1024 ** 3);
    }

    /**
     * What the fake server's interfaces carry (tests); by default a public IPv4 address.
     */
    public function setPublicAddresses(PublicAddresses $addresses): void
    {
        $this->publicAddresses = $addresses;
    }

    /**
     * What the fake server says about pending updates (tests); by default nothing is pending.
     */
    public function setSecurityUpdates(SecurityUpdates|HostOperationFailed $updates): void
    {
        $this->securityUpdates = $updates;
    }

    public function securityUpdates(): SecurityUpdates
    {
        if ($this->securityUpdates instanceof HostOperationFailed) {
            throw $this->securityUpdates;
        }

        return $this->securityUpdates ?? new SecurityUpdates(listsRefreshedAt: now()->subHours(3)->getTimestamp());
    }

    public function publicAddresses(): PublicAddresses
    {
        // None by default, so a fake server needs its address set by hand unless a test says otherwise.
        return $this->publicAddresses ?? new PublicAddresses;
    }

    public function systemInfo(): HostInfo
    {
        return new HostInfo(
            hostname: 'fake-host', os: 'Fake Linux 1.0', kernel: '6.8.0-fake', arch: 'amd64', cpus: 4,
            uptimeSeconds: 3 * 86400, load: [0.4, 0.3, 0.2],
            memTotalBytes: 4 * 1024 ** 3, memAvailableBytes: 3 * 1024 ** 3,
            diskTotalBytes: 100 * 1024 ** 3, diskFreeBytes: 50 * 1024 ** 3,
            services: array_map(fn (string $name) => ['name' => $name, 'state' => 'active'], [
                'nginx', 'docker', 'commypanel-agent', 'commypanel-queue@1', 'commypanel-queue@2', 'commypanel-scheduler', 'php8.4-fpm',
            ]),
            agentVersion: 'fake',
        );
    }

    public function dockerInfo(): DockerInfo
    {
        if ($this->dockerDown) {
            return new DockerInfo(available: false, error: 'docker is not available');
        }

        $running = count($this->containers);

        return new DockerInfo(
            available: true, serverVersion: '27.0.0-fake', apiVersion: '1.46', os: 'linux', arch: 'amd64',
            kernelVersion: '6.8.0-fake', storageDriver: 'overlay2', cgroupDriver: 'systemd',
            containers: $running, running: $running, images: count($this->images), cpus: 4, memTotalBytes: 4 * 1024 ** 3,
        );
    }

    /**
     * Smoothly moving made-up readings, so the charts have something to show
     * during development. Containers are the ones this fake was told to run.
     */
    public function resourceUsage(bool $history = false): ResourceUsage
    {
        $interval = 2000;
        $now = time() * 1000;
        $wave = fn (int $t, float $period, float $phase = 0.0): float => (sin($t / 1000 / $period + $phase) + 1) / 2;
        $hostAt = fn (int $t) => [
            't' => $t,
            'cpu' => round(8 + 40 * $wave($t, 40) + 6 * $wave($t, 7, 2), 1),
            'mem' => (int) (1.1 * 1024 ** 3 + 0.3 * 1024 ** 3 * $wave($t, 90, 1)),
            'rx' => round(40_000 + 300_000 * $wave($t, 25, 3), 0),
            'tx' => round(15_000 + 120_000 * $wave($t, 31, 5), 0),
        ];
        $containerAt = fn (int $t, int $seed) => [
            't' => $t,
            'cpu' => round(2 + 30 * $wave($t, 20 + $seed * 3, $seed), 1),
            'mem' => (int) ((90 + 40 * $wave($t, 60, $seed)) * 1024 ** 2),
            'rx' => round(2_000 + 40_000 * $wave($t, 17, $seed), 0),
            'tx' => round(1_000 + 25_000 * $wave($t, 23, $seed + 1), 0),
        ];
        $series = fn (callable $at) => array_map($at, array_map(fn (int $i) => $now - (149 - $i) * $interval, range(0, 149)));

        $containers = [];
        $seed = 0;

        foreach ($this->containers as $name => $spec) {
            if (isset($this->stopped[$name])) {
                continue;
            }

            $seed++;
            $point = $containerAt($now, $seed);
            $containers[] = new ContainerUsage(
                name: $name, t: $now, cpuPercent: $point['cpu'], memUsed: $point['mem'],
                memLimit: ($spec->memoryLimitMb ?? 512) * 1024 ** 2, netRxBps: $point['rx'], netTxBps: $point['tx'],
                history: $history ? $series(fn (int $t) => $containerAt($t, $seed)) : [],
            );
        }

        $point = $hostAt($now);

        return new ResourceUsage(
            intervalMs: $interval,
            now: $now,
            host: [
                'ready' => true, 'cpu_percent' => $point['cpu'], 'cpus' => 4,
                'mem_total' => 4 * 1024 ** 3, 'mem_used' => $point['mem'],
                'disk_total' => 100 * 1024 ** 3, 'disk_used' => 50 * 1024 ** 3,
                'net_rx_bps' => $point['rx'], 'net_tx_bps' => $point['tx'],
            ],
            hostHistory: $history ? $series($hostAt) : [],
            containers: $containers,
        );
    }

    public function dockerDiagnosis(): DockerDiagnosis
    {
        return $this->dockerDown
            ? new DockerDiagnosis(false, 'docker is not available', 'failed', 'active', "[fake] dockerd: failed to start daemon\n[fake] docker.service: Failed with result 'exit-code'.")
            : new DockerDiagnosis(true, null, 'active', 'active', '[fake] dockerd: API listen on /run/docker.sock');
    }

    public function restartDocker(): void
    {
        $this->record('restartDocker', []);
        $this->dockerDown = false;
    }

    /**
     * Simulate a stopped or broken Docker daemon until restartDocker().
     */
    public function dockerGoesDown(): static
    {
        $this->dockerDown = true;

        return $this;
    }

    public function listImages(): array
    {
        return array_map(fn (string $tag) => new ImageInfo([$tag], 120 * 1024 ** 2, time() - 3600), $this->images);
    }

    public function nginxStatus(): NginxStatus
    {
        return new NginxStatus(
            available: true, running: true, version: '1.26.0-fake', configOk: true, configOutput: 'syntax is ok',
            sites: array_values(array_map(fn (NginxSite $site) => [
                'name' => $site->name, 'domains' => $site->domains, 'https' => $site->certificate !== null, 'modified' => time(),
            ], $this->sites)),
        );
    }

    public function testNginx(): NginxTestResult
    {
        $this->record('testNginx', []);

        return new NginxTestResult(true, 'syntax is ok');
    }

    public function reloadNginx(): void
    {
        $this->record('reloadNginx', []);
    }

    public function applyNginxSite(NginxSite $site): void
    {
        $this->record('applyNginxSite', ['site' => $site]);
        $this->sites[$site->name] = $site;
    }

    public function renderNginxSite(NginxSite $site): string
    {
        $this->record('renderNginxSite', ['site' => $site]);

        return "# [fake] nginx site {$site->name} for ".implode(' ', $site->domains)." -> 127.0.0.1:{$site->upstreamPort}\n"
            .($site->custom === null ? '' : "# [fake] custom directives:\n{$site->custom}\n");
    }

    public function checkNginxCustom(string $custom): void
    {
        $this->record('checkNginxCustom', ['custom' => $custom]);
    }

    public function removeNginxSite(string $name): void
    {
        ResourceName::assertValid($name);
        $this->record('removeNginxSite', ['name' => $name]);
        unset($this->sites[$name]);
    }

    /** @var (Closure(string, int, int, int): array<int, TrafficStat>)|null */
    private ?Closure $traffic = null;

    /**
     * Tests decide what the requests looked like: the closure gets the site and the range and
     * returns the stats per container port. Without one there is no traffic.
     *
     * @param  (Closure(string, int, int, int): array<int, TrafficStat>)|null  $traffic
     */
    public function useTraffic(?Closure $traffic): void
    {
        $this->traffic = $traffic;
    }

    public function trafficStats(string $site, int $from, int $to, int $step = 0): array
    {
        $this->record('trafficStats', ['site' => $site, 'from' => $from, 'to' => $to]);

        return $this->traffic === null ? [] : ($this->traffic)($site, $from, $to, $step);
    }

    public function buildImage(ImageBuildSpec $spec, ?callable $onOutput = null): void
    {
        $this->record('buildImage', ['spec' => $spec]);
        $this->images[] = $spec->tag;

        if ($onOutput !== null) {
            $onOutput("[fake] building {$spec->tag}");
        }
    }

    public function runContainer(ContainerSpec $spec): void
    {
        $this->record('runContainer', ['spec' => $spec]);
        $this->containers[$spec->name] = $spec;

        // A container that dies right after it starts (tests).
        if ($this->exitsOnStart !== null && str_ends_with($spec->name, $this->exitsOnStart)) {
            $this->stopped[$spec->name] = true;
        }
    }

    /**
     * Make every container whose name ends with this exit as soon as it is started (tests).
     */
    public function exitContainersEndingWith(?string $suffix): static
    {
        $this->exitsOnStart = $suffix;

        return $this;
    }

    public function stopContainer(string $name): void
    {
        ResourceName::assertValid($name);
        $this->record('stopContainer', ['name' => $name]);
        $this->stopped[$name] = true;
    }

    public function startContainer(string $name): void
    {
        ResourceName::assertValid($name);
        $this->record('startContainer', ['name' => $name]);

        if (! isset($this->containers[$name])) {
            throw new HostOperationFailed("Agent error: container \"{$name}\" does not exist");
        }

        unset($this->stopped[$name]);
    }

    public function restartContainer(string $name): void
    {
        ResourceName::assertValid($name);
        $this->record('restartContainer', ['name' => $name]);

        if (! isset($this->containers[$name])) {
            throw new HostOperationFailed("Agent error: container \"{$name}\" does not exist");
        }

        unset($this->stopped[$name]);
    }

    public function runTask(TaskSpec $spec, ?callable $onOutput = null): int
    {
        $this->record('runTask', ['spec' => $spec]);

        if ($onOutput !== null) {
            $onOutput('[fake] running '.implode(' ', $spec->command));
        }

        return $this->taskExitCode;
    }

    public function removeContainer(string $name): void
    {
        ResourceName::assertValid($name);
        $this->record('removeContainer', ['name' => $name]);
        unset($this->containers[$name], $this->stopped[$name]);
    }

    public function issueCertificate(CertificateRequest $request): CertificateInfo
    {
        $this->record('issueCertificate', ['request' => $request]);

        return $this->certificates[$request->name] = new CertificateInfo(
            $request->name,
            $request->domains,
            new DateTimeImmutable('-1 minute'),
            new DateTimeImmutable('+90 days'),
            $request->staging ? '(STAGING) Fake CA' : 'Fake CA',
        );
    }

    public function prepareDnsCertificate(CertificateRequest $request): DnsChallenge
    {
        $this->record('prepareDnsCertificate', ['request' => $request]);

        $this->dnsOrders[$request->name] = $request;
        $records = [];

        foreach ($request->domains as $domain) {
            if (str_starts_with($domain, '*.')) {
                $records[] = ['name' => '_acme-challenge.'.substr($domain, 2), 'value' => 'fake-txt-'.substr(md5($request->name.$domain), 0, 16)];
            }
        }

        return new DnsChallenge($records, new DateTimeImmutable('+6 days'));
    }

    public function completeDnsCertificate(string $name): CertificateInfo
    {
        $this->record('completeDnsCertificate', ['name' => $name]);

        $order = $this->dnsOrders[$name] ?? throw new HostOperationFailed('Agent error: there is no waiting order for this certificate');
        unset($this->dnsOrders[$name]);

        if ($this->dnsCompleteFails !== null) {
            throw new HostOperationFailed($this->dnsCompleteFails);
        }

        return $this->issueCertificate(new CertificateRequest($order->name, $order->domains, $order->email, $order->staging));
    }

    public function cancelDnsCertificate(string $name): void
    {
        $this->record('cancelDnsCertificate', ['name' => $name]);
        unset($this->dnsOrders[$name]);
    }

    public function checkCloudflare(#[\SensitiveParameter] string $token, string $domain): string
    {
        $this->record('checkCloudflare', ['domain' => $domain]);

        if ($this->cloudflareFails !== null) {
            throw new HostOperationFailed($this->cloudflareFails);
        }

        return implode('.', array_slice(explode('.', ltrim($domain, '*.')), -2));
    }

    /**
     * Make the next completions of a waiting order fail with this message (tests).
     */
    public function failDnsCompleteWith(?string $message): void
    {
        $this->dnsCompleteFails = $message;
    }

    /**
     * Make Cloudflare checks fail with this message (tests).
     */
    public function failCloudflareWith(?string $message): void
    {
        $this->cloudflareFails = $message;
    }

    /**
     * @return array<string, CertificateRequest>
     */
    public function dnsOrders(): array
    {
        return $this->dnsOrders;
    }

    public function certificateInfo(string $name): ?CertificateInfo
    {
        return $this->certificates[$name] ?? null;
    }

    public function removeCertificate(string $name): void
    {
        ResourceName::assertValid($name);
        $this->record('removeCertificate', ['name' => $name]);
        unset($this->certificates[$name]);
    }

    /**
     * @return array<string, CertificateInfo>
     */
    public function certificates(): array
    {
        return $this->certificates;
    }

    public function removeImage(string $tag): void
    {
        $this->record('removeImage', ['tag' => $tag]);
        $this->images = array_values(array_filter($this->images, fn (string $t) => $t !== $tag));
    }

    public function listContainers(): array
    {
        $index = 1;

        return array_values(array_map(function (ContainerSpec $spec) use (&$index) {
            $stopped = isset($this->stopped[$spec->name]);
            $index++;

            return new ContainerInfo(
                $spec->name,
                $spec->image,
                $stopped ? 'exited' : 'running',
                $stopped ? 'Exited (0) (fake)' : 'Up (fake)',
                networks: [['name' => $spec->network ?? 'commypanel', 'ip' => "172.20.0.{$index}"]],
                ports: $stopped ? [] : [['container' => $spec->containerPort, 'host' => $spec->hostPort, 'host_ip' => '127.0.0.1', 'protocol' => 'tcp']],
                mounts: array_map(fn (Volume $v) => [
                    'source' => preg_replace('#^.*/volumes/#', '', $v->source) ?? $v->source,
                    'destination' => $v->target,
                    'read_only' => $v->readOnly,
                ], $spec->volumes),
            );
        }, $this->containers));
    }

    public function removeNetwork(string $name): void
    {
        ResourceName::assertValid($name);
        $this->record('removeNetwork', ['name' => $name]);
    }

    public function pullImage(string $image): void
    {
        $this->record('pullImage', ['image' => $image]);
        $this->pulledImages[] = $image;
    }

    /**
     * Make a database server answer only after it was asked this many times (tests).
     */
    public function startSlowly(string $container): static
    {
        $this->notReady[] = $container;

        return $this;
    }

    public function databaseReady(DatabaseTarget $server): bool
    {
        $this->record('databaseReady', ['container' => $server->container]);

        $index = array_search($server->container, $this->notReady, true);

        if ($index !== false) {
            $this->notReady = array_values(array_filter($this->notReady, fn (string $c) => $c !== $server->container));

            return false;
        }

        return isset($this->containers[$server->container]) && ! isset($this->stopped[$server->container]);
    }

    public function createDatabase(DatabaseTarget $server, string $database, string $user, #[\SensitiveParameter] string $password, bool $admin = false): void
    {
        $this->record('createDatabase', ['container' => $server->container, 'database' => $database, 'user' => $user, 'admin' => $admin]);

        if (! isset($this->containers[$server->container])) {
            throw new HostOperationFailed('Agent error: container does not exist');
        }

        $this->databases[$server->container][$database] = ['user' => $user, 'password' => $password, 'admin' => $admin];
    }

    public function dropDatabase(DatabaseTarget $server, string $database, string $user): void
    {
        $this->record('dropDatabase', ['container' => $server->container, 'database' => $database, 'user' => $user]);

        unset($this->databases[$server->container][$database]);
    }

    public function setDatabasePrivileges(DatabaseTarget $server, string $database, string $user, string $scope, array $privileges, bool $grantOption = false): void
    {
        $this->record('setDatabasePrivileges', ['container' => $server->container, 'database' => $database, 'user' => $user, 'scope' => $scope, 'privileges' => $privileges, 'grant_option' => $grantOption]);

        if (! isset($this->databases[$server->container][$database])) {
            throw new HostOperationFailed('Agent error: the database does not exist');
        }

        $this->databases[$server->container][$database]['privileges'] = ['scope' => $scope, 'privileges' => $privileges, 'grant_option' => $grantOption];
    }

    public function setDatabasePassword(DatabaseTarget $server, string $user, #[\SensitiveParameter] string $password): void
    {
        $this->record('setDatabasePassword', ['container' => $server->container, 'user' => $user]);

        foreach ($this->databases[$server->container] ?? [] as $name => $entry) {
            if ($entry['user'] === $user) {
                $this->databases[$server->container][$name] = ['user' => $user, 'password' => $password];
            }
        }
    }

    public function dumpDatabase(DatabaseTarget $server, string $database, string $toPath): void
    {
        $this->record('dumpDatabase', ['container' => $server->container, 'database' => $database]);

        if (! isset($this->databases[$server->container][$database])) {
            throw new HostOperationFailed('Agent error: the dump failed: database does not exist');
        }

        file_put_contents($toPath, gzencode("-- fake dump of {$database}\n"));
    }

    public function backupVolume(string $app, string $name, string $toPath): void
    {
        ResourceName::assertValid($app);
        ResourceName::assertValid($name);
        $this->record('backupVolume', ['app' => $app, 'name' => $name]);

        file_put_contents($toPath, gzencode("fake archive of {$app}/{$name}"));
    }

    public function restoreVolume(string $app, string $name, string $archive): array
    {
        ResourceName::assertValid($app);
        ResourceName::assertValid($name);
        $this->record('restoreVolume', ['app' => $app, 'volume' => $name, 'archive' => $archive]);

        if ($this->volumeRestoreFails !== null) {
            throw new HostOperationFailed($this->volumeRestoreFails);
        }

        return ['files' => 1, 'bytes' => 1];
    }

    /**
     * Make volume restores fail with this message (tests).
     */
    public function failVolumeRestoresWith(?string $message): void
    {
        $this->volumeRestoreFails = $message;
    }

    /**
     * How far the fake tool sessions get (tests): 'ready' by default, or 'pulling', 'failed'.
     */
    public function setToolStage(string $stage, ?string $error = null): void
    {
        $this->toolStage = [$stage, $error];
    }

    public function startDatabaseTool(string $engine, string $server, string $database, string $user, #[\SensitiveParameter] string $password, string $publicBase): DatabaseToolSession
    {
        $this->record('startDatabaseTool', ['engine' => $engine, 'server' => $server, 'database' => $database, 'user' => $user, 'public_base' => $publicBase]);

        $id = Str::random(24);
        $tool = $engine === 'postgres' ? 'pgadmin' : 'phpmyadmin';
        $this->toolSessions[$id] = ['tool' => $tool, 'server' => $server, 'database' => $database];

        return new DatabaseToolSession($id, $this->toolStage[0] === 'ready' ? 'pulling' : $this->toolStage[0], $tool, $server, $database, $this->toolStage[1]);
    }

    public function databaseToolStatus(string $session): ?DatabaseToolSession
    {
        $this->record('databaseToolStatus', ['session' => $session]);

        $s = $this->toolSessions[$session] ?? null;

        return $s === null ? null : new DatabaseToolSession($session, $this->toolStage[0], $s['tool'], $s['server'], $s['database'], $this->toolStage[1]);
    }

    public function databaseToolTicket(string $session): string
    {
        $this->record('databaseToolTicket', ['session' => $session]);

        if (! isset($this->toolSessions[$session])) {
            throw new HostOperationFailed('Agent error: the database tool is not ready');
        }

        return 'ticket-'.Str::random(37);
    }

    public function stopDatabaseTool(string $session): void
    {
        $this->record('stopDatabaseTool', ['session' => $session]);
        unset($this->toolSessions[$session]);
    }

    public function restoreDatabase(DatabaseTarget $server, string $database, string $user, string $serverSlug, string $file, string $mode = 'new'): void
    {
        $this->record('restoreDatabase', ['container' => $server->container, 'database' => $database, 'user' => $user, 'server' => $serverSlug, 'file' => $file] + ($mode === 'replace' ? ['mode' => 'replace'] : []));

        if (! isset($this->databases[$server->container][$database])) {
            throw new HostOperationFailed('Agent error: the database does not exist');
        }

        if ($this->restoreFails !== null) {
            throw new HostOperationFailed($this->restoreFails);
        }
    }

    /**
     * Make restores fail with this message (tests).
     */
    public function failRestoresWith(?string $message): void
    {
        $this->restoreFails = $message;
    }

    public function ensureDatabaseTls(string $server, string $engine, array $hosts): DatabaseTls
    {
        ResourceName::assertValid($server);
        $this->record('ensureDatabaseTls', ['server' => $server, 'engine' => $engine, 'hosts' => $hosts]);

        sort($hosts);
        $key = implode(',', $hosts);
        $changed = ($this->tlsHosts[$server] ?? null) !== $key;
        $this->tlsHosts[$server] = $key;

        return new DatabaseTls("-----BEGIN CERTIFICATE-----\nZmFrZS1jYS0{$server}\n-----END CERTIFICATE-----\n", $changed);
    }

    public function openDatabaseRemote(string $server, string $engine, int $port, array $allow, int $expiresAt): void
    {
        ResourceName::assertValid($server);
        $this->record('openDatabaseRemote', ['server' => $server, 'engine' => $engine, 'port' => $port, 'allow' => $allow, 'expires_at' => $expiresAt]);

        if (in_array($port, $this->busyRemotePorts, true)) {
            throw new RemotePortInUse('Agent error: port in use');
        }

        $this->remote[$server] = new RemoteListener($server, $port, $allow, $expiresAt, 0, 0);
    }

    public function closeDatabaseRemote(string $server): void
    {
        ResourceName::assertValid($server);
        $this->record('closeDatabaseRemote', ['server' => $server]);
        unset($this->remote[$server]);
    }

    public function databaseRemoteListeners(): array
    {
        $this->record('databaseRemoteListeners', []);

        return array_values($this->remote);
    }

    /**
     * Ports something else holds, so opening on them fails (tests).
     *
     * @param  list<int>  $ports
     */
    public function setBusyRemotePorts(array $ports): void
    {
        $this->busyRemotePorts = $ports;
    }

    /** The agent restarted: every public port is gone (tests). */
    public function loseRemoteListeners(): void
    {
        $this->remote = [];
    }

    public function removeDatabaseData(string $server): void
    {
        ResourceName::assertValid($server);
        $this->record('removeDatabaseData', ['server' => $server]);
    }

    /**
     * What the fake database servers hold (tests): container => database => user and password.
     *
     * @return array<string, array<string, array{user: string, password: string}>>
     */
    public function databases(): array
    {
        return $this->databases;
    }

    /**
     * @return list<string>
     */
    public function pulledImages(): array
    {
        return $this->pulledImages;
    }

    /**
     * Containers attached to link networks while running (tests).
     *
     * @return array<string, array<string, list<string>>>
     */
    public function connections(): array
    {
        return $this->connections;
    }

    public function connectNetwork(string $container, string $network, array $aliases = []): void
    {
        ResourceName::assertValid($container);
        $this->record('connectNetwork', ['container' => $container, 'network' => $network, 'aliases' => $aliases]);

        $this->connections[$network][$container] = $aliases;
    }

    public function disconnectNetwork(string $container, string $network): void
    {
        $this->record('disconnectNetwork', ['container' => $container, 'network' => $network]);

        unset($this->connections[$network][$container]);
    }

    public function pruneLinkNetworks(): array
    {
        $this->record('pruneLinkNetworks', []);

        $empty = array_keys(array_filter($this->connections, fn (array $members) => $members === []));

        foreach ($empty as $name) {
            unset($this->connections[$name]);
        }

        return $empty;
    }

    public function createTerminalTicket(string $container, string $origin): string
    {
        ResourceName::assertValid($container);
        $this->record('createTerminalTicket', ['container' => $container, 'origin' => $origin]);

        return 'fake-ticket-'.count($this->actions);
    }

    public function listNetworks(): array
    {
        $members = [];

        foreach ($this->listContainers() as $container) {
            foreach ($container->networks as $network) {
                $members[$network['name']][] = ['name' => $container->name, 'ip' => $network['ip']];
            }
        }

        foreach ($this->containers as $spec) {
            foreach ($spec->networks as $attachment) {
                $members[$attachment->name][] = ['name' => $spec->name, 'ip' => '172.21.0.'.(count($members[$attachment->name] ?? []) + 2)];
            }
        }

        foreach ($this->connections as $network => $containers) {
            foreach (array_keys($containers) as $container) {
                $members[$network][] = ['name' => $container, 'ip' => '172.22.0.'.(count($members[$network] ?? []) + 2)];
            }
        }

        $names = array_unique(['commypanel', ...array_keys($members)]);
        sort($names);

        return array_map(fn (string $name) => new NetworkInfo($name, 'bridge', '172.20.0.0/16', '172.20.0.1', false, $members[$name] ?? []), $names);
    }

    public function containerLogs(string $name, int $tail = 200): string
    {
        ResourceName::assertValid($name);
        $this->record('containerLogs', ['name' => $name, 'tail' => $tail]);

        return "[fake] logs for {$name}\n";
    }

    public function removeVolumes(string $app, ?string $name = null): void
    {
        ResourceName::assertValid($app);
        $this->record('removeVolumes', ['app' => $app, 'name' => $name]);
    }

    /**
     * Put a file into a fake volume (tests): $path is relative to the volume.
     */
    public function putVolumeFile(string $app, string $name, string $path, string $content): static
    {
        $this->volumeFiles["{$app}/{$name}"][trim($path, '/')] = $content;

        return $this;
    }

    public function listVolumes(string $app): array
    {
        ResourceName::assertValid($app);
        $this->record('listVolumes', ['app' => $app]);

        $out = [];

        foreach ($this->volumeFiles as $key => $files) {
            [$owner, $name] = explode('/', $key, 2);

            if ($owner === $app) {
                $out[] = new VolumeUsage($name, array_sum(array_map('strlen', $files)), count($files));
            }
        }

        usort($out, fn (VolumeUsage $a, VolumeUsage $b) => $a->name <=> $b->name);

        return $out;
    }

    public function browseVolume(string $app, string $name, string $path = ''): VolumeListing
    {
        ResourceName::assertValid($app);
        $this->record('browseVolume', ['app' => $app, 'name' => $name, 'path' => $path]);

        $files = $this->volumeFiles["{$app}/{$name}"] ?? throw new HostOperationFailed('Agent error: that does not exist');
        $prefix = trim($path, '/') === '' ? '' : trim($path, '/').'/';
        $entries = [];

        foreach ($files as $file => $content) {
            if (! str_starts_with($file, $prefix)) {
                continue;
            }

            $rest = substr($file, strlen($prefix));
            $first = explode('/', $rest, 2);

            if (count($first) === 2) {
                $entries[$first[0]] = new VolumeEntry($first[0], 'dir', 0, 1_700_000_000);
            } else {
                $entries[$first[0]] = new VolumeEntry($first[0], 'file', strlen($content), 1_700_000_000);
            }
        }

        if ($entries === [] && $prefix !== '') {
            throw new HostOperationFailed('Agent error: that does not exist');
        }

        uasort($entries, fn (VolumeEntry $a, VolumeEntry $b) => [$a->kind !== 'dir', strtolower($a->name)] <=> [$b->kind !== 'dir', strtolower($b->name)]);

        return new VolumeListing(array_values($entries));
    }

    public function previewVolumeFile(string $app, string $name, string $path): VolumeFilePreview
    {
        $content = $this->readVolumeFile($app, $name, $path);
        $this->record('previewVolumeFile', ['app' => $app, 'name' => $name, 'path' => $path]);

        if (str_contains($content, "\0")) {
            return new VolumeFilePreview(strlen($content), '', binary: true);
        }

        return new VolumeFilePreview(strlen($content), substr($content, 0, 262144), truncated: strlen($content) > 262144);
    }

    public function readVolumeFile(string $app, string $name, string $path): string
    {
        ResourceName::assertValid($app);
        $this->record('readVolumeFile', ['app' => $app, 'name' => $name, 'path' => $path]);

        return $this->volumeFiles["{$app}/{$name}"][trim($path, '/')] ?? throw new HostOperationFailed('Agent error: that does not exist');
    }

    public function pruneDanglingImages(): int
    {
        $this->record('pruneDanglingImages', []);

        return 0;
    }

    /**
     * The exit code the next tasks report.
     */
    public function taskExitsWith(int $code): static
    {
        $this->taskExitCode = $code;

        return $this;
    }

    /**
     * Make the next call of the given action throw, to test failure paths.
     */
    public function failOn(string $action): static
    {
        $this->failOn = $action;

        return $this;
    }

    /**
     * @return list<array{action: string, args: array<string, mixed>}>
     */
    public function actions(): array
    {
        return $this->actions;
    }

    /**
     * @return list<string>
     */
    public function actionNames(): array
    {
        return array_column($this->actions, 'action');
    }

    /**
     * @return array<string, NginxSite>
     */
    public function sites(): array
    {
        return $this->sites;
    }

    /**
     * @return array<string, ContainerSpec>
     */
    public function containers(): array
    {
        return $this->containers;
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function record(string $action, array $args): void
    {
        if ($this->dockerDown && in_array($action, self::DOCKER_ACTIONS, true)) {
            throw new DockerUnavailable('Agent error: docker is not available');
        }

        if ($this->failOn === $action) {
            $this->failOn = null;

            throw new HostOperationFailed("Fake failure on [{$action}].");
        }

        $this->actions[] = ['action' => $action, 'args' => $args];

        Log::debug("[fake host] {$action}");
    }
}
