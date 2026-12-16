<?php

namespace App\Deploy;

use App\Alerts\DeployAlerts;
use App\Audit\AuditLogger;
use App\Databases\AppLinks;
use App\Deploy\Health\HealthChecker;
use App\Deploy\Safe\RolloutService;
use App\Deploy\Safe\WatchService;
use App\Deploy\Source\SourceFetcher;
use App\Deploy\Stacks\DetectionFailed;
use App\Deploy\Stacks\StackDetector;
use App\Enums\DeploymentStage;
use App\Enums\DeploymentStatus;
use App\Enums\DeployStrategy;
use App\Enums\SourceType;
use App\Enums\Stack;
use App\FastApps\QuickInstall;
use App\Host\Data\ContainerSpec;
use App\Host\Data\ImageBuildSpec;
use App\Host\Data\TaskSpec;
use App\Host\Exceptions\DockerUnavailable;
use App\Host\Exceptions\HostOperationFailed;
use App\Host\HostDriver;
use App\Models\App;
use App\Models\Deployment;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Runs one deployment: fetch, build, run the release command, start the new
 * container next to the old one, health-check it, move traffic, then retire
 * the old container. If any step fails the previous version keeps serving.
 */
class DeployApp
{
    public function __construct(
        private readonly HostDriver $host,
        private readonly SourceFetcher $source,
        private readonly StackDetector $detector,
        private readonly HealthChecker $health,
        private readonly PortAllocator $ports,
        private readonly AuditLogger $audit,
        private readonly AppVolumes $volumes,
        private readonly AppLinks $links,
        private readonly ReleaseSwitcher $switcher,
        private readonly WatchService $watch,
        private readonly RolloutService $rollouts,
        private readonly QuickInstall $quick,
        private readonly ReleaseProcesses $processes,
    ) {}

    public function __invoke(Deployment $deployment): void
    {
        $app = $deployment->app;
        $log = new DeployLogger($deployment);
        $workDir = null;
        $started = false;
        $restart = null;

        try {
            $deployment->forceFill(['status' => DeploymentStatus::Building, 'started_at' => now()])->save();

            // A release still being watched is accepted now: the one it replaced is stopped before another starts.
            $this->watch->finish($app, 'A new deployment started.');

            if ($deployment->rolled_back_from_id === null) {
                $workDir = $this->workDir($app, $deployment);
                $this->build($app, $deployment, $workDir, $log);

                if ($deployment->release_script !== null || $deployment->release_command !== null) {
                    $this->release($app, $deployment, $log);
                }
            } else {
                $log->step(match (true) {
                    $deployment->settings_only => "Recreating the container from release {$deployment->image_tag} with the current variables, volumes and links.",
                    $deployment->retry => "Going live again with release {$deployment->image_tag}.",
                    default => "Rolling back to release {$deployment->image_tag}.",
                });
            }

            $deployment->forceFill(['status' => DeploymentStatus::Starting])->save();

            // The containers this release will have, written down before anything starts (and before the old
            // version is stopped to make room), so a command that cannot run fails the deployment now.
            $this->processes->plan($app, $deployment);

            $previous = $app->activeDeployment;
            $stopFirst = $deployment->strategy === DeployStrategy::StopFirst;

            if ($stopFirst && $previous !== null) {
                $restart = $this->stopPrevious($app, $previous, $log);
            }

            $started = $this->start($app, $deployment, $log);
            $this->processes->startOverlap($app, $deployment, $log);
            $this->checkHealth($app, $deployment, $log);

            if ($this->rollouts->shouldRoll($app, $deployment, $previous) && $previous !== null) {
                // The release is running and healthy but not live: the rollout carries on in the queue.
                $this->rollouts->start($app, $deployment, $previous, $log);

                return;
            }

            $this->switcher->goLive($app, $deployment, $previous, $log, mayWatch: ! $stopFirst, previousStopped: $stopFirst && $previous !== null);

            // A quick-install app's first-start answers (Kibana's one-time password) have done their job.
            if ($app->template !== null) {
                $this->quick->afterLive($app);
            }

            $log->line('Deployment finished.');
            $this->audit->record('deploy.succeeded', null, ['app' => $app->slug, 'deployment' => $deployment->number]);
            DeployAlerts::dispatchFor($deployment);
        } catch (Throwable $e) {
            $this->fail($deployment, $log, $e, $started, $restart);
        } finally {
            $log->flush();

            if ($workDir !== null) {
                File::deleteDirectory($workDir);
            }
        }
    }

    /**
     * Stop-first: the old version goes down before the new one starts, because the two cannot run
     * together. Returns the release to start again if this deployment fails, or null when the app
     * was already stopped by a person (it stays stopped).
     */
    private function stopPrevious(App $app, Deployment $previous, DeployLogger $log): ?Deployment
    {
        if ($previous->container_name === null) {
            return null;
        }

        if ($app->stopped_at !== null) {
            $log->step("The previous version ({$previous->container_name}) is already stopped.");

            return null;
        }

        $log->step("Stopping the previous version ({$previous->container_name}) first: this app cannot run two versions at once, so it is unavailable until the new one answers.");
        $this->host->stopContainer($previous->container_name);
        $this->processes->control($previous, 'stop');

        return $previous;
    }

    /** Starts the release that was stopped to make room, and says how that went. */
    private function startAgain(Deployment $release, DeployLogger $log): string
    {
        $log->step("Starting the previous version ({$release->container_name}) again.");

        try {
            $this->host->startContainer((string) $release->container_name);
            $this->processes->control($release, 'start');
        } catch (Throwable $e) {
            $log->line('Could not start the previous version again: '.$e->getMessage());

            return 'The previous version could not be started again; start the app from its page.';
        }

        return 'The previous version is running again.';
    }

    /**
     * The worker died or timed out in the middle of a stop-first deployment: if the old version was
     * stopped and the switch never happened, start it again so the app is not left down.
     */
    public function restorePrevious(Deployment $deployment): void
    {
        $app = $deployment->app;

        if ($deployment->strategy !== DeployStrategy::StopFirst || $app->stopped_at !== null) {
            return;
        }

        $live = $app->activeDeployment;

        // Still the old release live (the switch did not happen) and with a container to start.
        if ($live === null || $live->id === $deployment->id || $live->container_name === null) {
            return;
        }

        try {
            $this->host->startContainer($live->container_name);
            $this->processes->control($live, 'start');
        } catch (Throwable $e) {
            Log::warning('Could not start the previous version after an interrupted deployment.', ['error' => $e->getMessage()]);
        }
    }

    private function stage(Deployment $deployment, DeploymentStage $stage): void
    {
        $deployment->forceFill(['stage' => $stage])->save();
    }

    private function workDir(App $app, Deployment $deployment): string
    {
        $dir = rtrim((string) config('commypanel.data_path'), '/')."/builds/{$app->slug}-{$deployment->number}";

        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir, 0755);

        return $dir;
    }

    private function build(App $app, Deployment $deployment, string $workDir, DeployLogger $log): void
    {
        $this->stage($deployment, DeploymentStage::Fetch);
        $log->step($app->source_type === SourceType::Template ? 'Preparing the quick-install recipe.' : "Fetching {$app->git_url} ({$app->git_branch}).");
        $sha = $this->source->fetch($app, $workDir);
        $deployment->forceFill(['commit_sha' => $sha, 'commit_message' => $this->source->lastCommitMessage()])->save();
        $log->step("Commit {$sha}.");

        try {
            // An SSR service needs its bundle in the image, whatever the wizard's options say. Only Laravel apps
            // have services, and a stack ignores options it does not know.
            $options = $app->stack_options ?? [];

            if (AppProcesses::runsSsr($app)) {
                $options['ssr'] = true;
            }

            $plan = $this->detector->plan($workDir, $app->container_port, $options);
        } catch (DetectionFailed $e) {
            throw new DeploymentFailed($e->getMessage(), 0, $e);
        }

        foreach ($plan->notes as $note) {
            $log->line($note);
        }

        $dockerfile = 'Dockerfile';

        if ($plan->dockerfile !== null) {
            $dockerfile = 'Dockerfile.commypanel';
            File::put("{$workDir}/{$dockerfile}", $plan->dockerfile);

            if ($plan->dockerignore !== null && ! File::exists("{$workDir}/.dockerignore")) {
                File::put("{$workDir}/.dockerignore", $plan->dockerignore);
            }
        }

        // Files the stack needs next to the Dockerfile (an entrypoint script, a web server config). A repository's
        // own .dockerignore must not hide them, so their folder is let through explicitly.
        foreach ($plan->files as $relative => $contents) {
            if (! preg_match('/^\.commypanel\/[A-Za-z0-9._-]+$/', $relative)) {
                throw new DeploymentFailed("The build plan asked for a file outside the build folder: {$relative}.");
            }

            File::ensureDirectoryExists("{$workDir}/.commypanel", 0755);
            File::put("{$workDir}/{$relative}", $contents);
        }

        if ($plan->files !== [] && File::exists("{$workDir}/.dockerignore")) {
            File::append("{$workDir}/.dockerignore", "\n!.commypanel/\n");
        }

        if ($app->stack_hint !== null && $plan->stack !== $app->stack_hint && $plan->stack !== Stack::Dockerfile) {
            throw new DeploymentFailed("You chose {$app->stack_hint->label()}, but this project looks like {$plan->stack->label()}. Change the app type or leave it blank to detect it.");
        }

        $app->forceFill(['stack' => $plan->stack])->save();

        $tag = "commypanel/{$app->slug}:{$deployment->number}";
        $deployment->forceFill(['image_tag' => $tag])->save();
        $this->stage($deployment, DeploymentStage::Build);
        $log->step($deployment->fresh_build
            ? "Building image {$tag} without the cache, fetching the base images again."
            : "Building image {$tag}.");

        $this->host->buildImage(new ImageBuildSpec($tag, $workDir, $dockerfile, (bool) $deployment->fresh_build), $log->line(...));
    }

    private function start(App $app, Deployment $deployment, DeployLogger $log): bool
    {
        $port = $this->ports->allocate($deployment);
        $name = "{$app->slug}-{$deployment->number}";
        $deployment->forceFill(['container_name' => $name])->save();

        $this->stage($deployment, DeploymentStage::Start);
        $log->step("Starting container {$name} on port {$port}.");

        $this->host->runContainer(new ContainerSpec(
            name: $name,
            image: (string) $deployment->image_tag,
            hostPort: $port,
            containerPort: $app->container_port,
            env: $this->environment($app),
            memoryLimitMb: $app->memory_limit_mb,
            cpuLimit: $app->cpu_limit === null ? null : (float) $app->cpu_limit,
            volumes: $this->volumes->mounts($app),
            network: $app->networkName(),
            // The name other apps call this one by is added once it has traffic, see moveLinkNames().
            networks: $this->links->attachments($app, providing: false),
        ));

        return true;
    }

    /**
     * Run the release step once in a container from the new image, with the app's environment, before the
     * new version starts: the release script (several lines, run by `sh -ec`, so any shell syntax works and
     * the first failing command stops it) or the single release command. The old version keeps serving while
     * it runs, so it must leave the data usable by it.
     */
    private function release(App $app, Deployment $deployment, DeployLogger $log): void
    {
        $script = $deployment->release_script;

        if ($script !== null) {
            $command = ['sh', '-ec', $script];
            $what = 'release script';
            $shown = "\n".trim($script);
        } else {
            try {
                $command = CommandLine::split((string) $deployment->release_command);
            } catch (InvalidArgumentException $e) {
                throw new DeploymentFailed("The release command is not valid: {$e->getMessage()}", 0, $e);
            }

            $what = 'release command';
            $shown = (string) $deployment->release_command;
        }

        $timeout = min(3600, max(1, (int) config('commypanel.deploy.release_timeout')));
        $this->stage($deployment, DeploymentStage::Release);
        $log->step("Running the {$what}: {$shown}");

        $code = $this->host->runTask(new TaskSpec(
            name: "{$app->slug}-{$deployment->number}-release",
            image: (string) $deployment->image_tag,
            command: $command,
            env: $this->environment($app),
            memoryLimitMb: $app->memory_limit_mb,
            cpuLimit: $app->cpu_limit === null ? null : (float) $app->cpu_limit,
            volumes: $this->volumes->mounts($app),
            network: $app->networkName(),
            timeoutSeconds: $timeout,
            networks: $this->links->attachments($app),
        ), $log->line(...));

        if ($code !== 0) {
            throw new DeploymentFailed("The {$what} failed with exit code {$code}. The new version was not started.");
        }

        $log->line("The {$what} finished.");
    }

    /**
     * @return array<string, string>
     */
    private function environment(App $app): array
    {
        return $this->processes->environment($app);
    }

    private function checkHealth(App $app, Deployment $deployment, DeployLogger $log): void
    {
        $timeout = $app->health_timeout ?? (int) config('commypanel.deploy.health_timeout');
        $this->stage($deployment, DeploymentStage::Health);
        $ping = $app->pingHealth();
        $log->step($ping ? "Waiting up to {$timeout}s for the app to answer a PING." : "Waiting up to {$timeout}s for {$app->health_path} to answer.");

        $healthy = $ping
            ? $this->health->waitUntilPingAnswers((int) $deployment->host_port, $timeout)
            : $this->health->waitUntilHealthy((int) $deployment->host_port, $app->health_path, $timeout);

        if ($healthy) {
            $log->line('The new version is healthy.');

            return;
        }

        try {
            $log->line('--- container output ---');
            $log->line(rtrim($this->host->containerLogs((string) $deployment->container_name, 50)));
            $log->line('------------------------');
        } catch (HostOperationFailed) {
            // Output is a nicety; the failure below is what matters.
        }

        throw new DeploymentFailed("The app did not answer on port {$app->container_port} within {$timeout} seconds. Check that it listens on the PORT environment variable.");
    }

    private function fail(Deployment $deployment, DeployLogger $log, Throwable $e, bool $containerStarted, ?Deployment $restart = null): void
    {
        $message = match (true) {
            $e instanceof DeploymentFailed, $e instanceof DetectionFailed => $e->getMessage(),
            $e instanceof DockerUnavailable => 'Docker is not available on this server.',
            $e instanceof HostOperationFailed => $e->getMessage(),
            default => 'An unexpected error occurred. See the panel log for details.',
        };

        if (! ($e instanceof DeploymentFailed || $e instanceof HostOperationFailed || $e instanceof DetectionFailed)) {
            report($e);
        }

        $log->line("Deployment failed: {$message}");

        if ($containerStarted && $deployment->container_name !== null) {
            try {
                $this->host->removeContainer($deployment->container_name);
            } catch (Throwable $cleanup) {
                Log::warning('Could not remove the failed container.', ['error' => $cleanup->getMessage()]);
            }
        }

        // The extra processes this release had started or been given.
        $this->processes->removeAll($deployment->fresh() ?? $deployment, planned: true);

        // A stop-first release took the old version down: put it back, so a failed deploy ends with the app serving again.
        if ($restart !== null) {
            $message .= ' '.$this->startAgain($restart, $log);
        }

        $log->flush();
        $deployment->forceFill([
            'status' => DeploymentStatus::Failed,
            'error' => $message,
            'finished_at' => now(),
        ])->save();

        $this->audit->record('deploy.failed', null, [
            'app' => $deployment->app->slug,
            'deployment' => $deployment->number,
            'reason' => $message,
        ]);
        DeployAlerts::dispatchFor($deployment);
    }
}
