<?php

namespace App\Host;

use App\Alerts\Alerter;
use App\Alerts\AlertEvent;
use App\Alerts\AlertMessage;
use App\Host\Exceptions\HostOperationFailed;
use App\Jobs\CheckHostUpdatesJob;
use App\Models\AlertState;
use Illuminate\Support\Facades\Cache;

/**
 * What is waiting to be updated on the server for nginx, PHP and Docker, and which services still
 * run a program that an update replaced. The agent only looks (an apt simulation and /proc);
 * CommyPanel never installs or restarts anything for you, it tells you, on the Server page and
 * through the alert channels. The answer is kept in the cache: pages read it and never ask the
 * agent, and a queued job refreshes it every hour.
 *
 * An alert is sent when the set of pending security updates (or of services needing a restart)
 * CHANGES, and as a reminder once a week while it stays the same: never on every look.
 */
class HostUpdates
{
    private const SNAPSHOT = 'host.updates';

    private const MARKER = 'host.updates.marker';

    /** A page asks for a first check only when there is none and none was tried lately. */
    private const RETRY_SECONDS = 600;

    public const REMINDER_DAYS = 7;

    /** How many packages an alert lists before it says "and N more". */
    private const LISTED = 10;

    public function __construct(private readonly HostDriver $host, private readonly Alerter $alerter) {}

    /**
     * Ask the agent and keep the answer. Run by the queued job. When the agent cannot be asked, the
     * last answer stays, with a note, and nothing is alerted.
     */
    public function check(): void
    {
        $previous = $this->snapshot();

        try {
            $updates = $this->host->securityUpdates();
        } catch (HostOperationFailed) {
            Cache::forever(self::SNAPSHOT, [...($previous ?? $this->empty()), 'checked_at' => now()->getTimestamp(), 'unreachable' => true]);
            Cache::forget(self::MARKER);

            return;
        }

        $snapshot = [
            'checked_at' => now()->getTimestamp(),
            'unreachable' => false,
            'supported' => $updates->supported,
            'lists_refreshed_at' => $updates->listsRefreshedAt,
            'packages' => $updates->packages,
            'restarts' => $updates->restarts,
            'error' => $updates->error,
        ];

        Cache::forever(self::SNAPSHOT, $snapshot);
        Cache::forget(self::MARKER);

        // A failed look says nothing about what is pending: it must not look like "all updated".
        if ($updates->supported && $updates->error === null) {
            $this->alertPackages($snapshot['packages']);
            $this->alertRestarts($snapshot['restarts']);
        }
    }

    /**
     * The last answer, or null when none was made yet.
     *
     * @return array{checked_at: int, unreachable: bool, supported: bool, lists_refreshed_at: int|null, packages: list<array{name: string, installed: string, candidate: string, component: string, kind: string}>, restarts: list<string>, error: string|null}|null
     */
    public function snapshot(): ?array
    {
        $stored = Cache::get(self::SNAPSHOT);

        if (! is_array($stored)) {
            return null;
        }

        // The cache is read back as it was written, but never trusted to have the shape: a half-written or
        // older entry becomes a valid, if empty, answer.
        $packages = [];

        foreach (is_array($stored['packages'] ?? null) ? $stored['packages'] : [] as $package) {
            if (is_array($package)) {
                $packages[] = [
                    'name' => (string) ($package['name'] ?? ''), 'installed' => (string) ($package['installed'] ?? ''),
                    'candidate' => (string) ($package['candidate'] ?? ''), 'component' => (string) ($package['component'] ?? ''),
                    'kind' => (string) ($package['kind'] ?? 'update'),
                ];
            }
        }

        return [
            'checked_at' => (int) ($stored['checked_at'] ?? 0),
            'unreachable' => (bool) ($stored['unreachable'] ?? false),
            'supported' => (bool) ($stored['supported'] ?? true),
            'lists_refreshed_at' => isset($stored['lists_refreshed_at']) ? (int) $stored['lists_refreshed_at'] : null,
            'packages' => $packages,
            'restarts' => array_values(array_map('strval', is_array($stored['restarts'] ?? null) ? $stored['restarts'] : [])),
            'error' => isset($stored['error']) ? (string) $stored['error'] : null,
        ];
    }

    /**
     * For a page: the last answer, and a first check queued when there is none yet.
     *
     * @return array{snapshot: array<string, mixed>|null, checking: bool}
     */
    public function forPage(): array
    {
        $snapshot = $this->snapshot();

        if ($snapshot === null && ! Cache::has(self::MARKER)) {
            Cache::put(self::MARKER, now()->getTimestamp(), self::RETRY_SECONDS);
            CheckHostUpdatesJob::dispatch();
        }

        return ['snapshot' => $snapshot, 'checking' => $snapshot === null];
    }

    /** A check by hand: queued, and the page shows the new answer when it is made. */
    public function checkSoon(): void
    {
        Cache::put(self::MARKER, now()->getTimestamp(), self::RETRY_SECONDS);
        CheckHostUpdatesJob::dispatch();
    }

    /**
     * @return array<string, mixed>
     */
    private function empty(): array
    {
        return ['supported' => true, 'lists_refreshed_at' => null, 'packages' => [], 'restarts' => [], 'error' => null];
    }

    /**
     * Security updates, and upgrades from a repository that does not label them (Docker's): the ones
     * worth a message. The distribution's ordinary updates are shown on the page and never alerted.
     *
     * @param  list<array{name: string, installed: string, candidate: string, component: string, kind: string}>  $packages
     */
    private function alertPackages(array $packages): void
    {
        $worth = array_values(array_filter($packages, fn (array $p) => $p['kind'] !== 'update'));
        $state = AlertState::for('host:updates');

        if ($worth === []) {
            if ($state->state !== 'ok') {
                $state->forceFill(['state' => 'ok', 'notified_at' => null])->save();
            }

            return;
        }

        $signature = $this->signature(array_map(fn (array $p) => "{$p['name']}={$p['candidate']}", $worth));

        if (! $this->due($state, $signature)) {
            return;
        }

        $components = array_values(array_unique(array_map(fn (array $p) => $p['component'], $worth)));
        $lines = [];

        foreach (array_slice($worth, 0, self::LISTED) as $package) {
            $lines[] = "{$package['name']}: {$package['installed']} → {$package['candidate']}".($package['kind'] === 'security' ? ' (security)' : '');
        }

        if (count($worth) > self::LISTED) {
            $lines[] = 'and '.(count($worth) - self::LISTED).' more';
        }

        $lines[] = 'Update on the server with: sudo apt-get update && sudo apt-get upgrade. CommyPanel does not install updates by itself.';

        $this->alerter->send(new AlertMessage(
            AlertEvent::UpdatesAvailable,
            'Updates are waiting for '.$this->join($components),
            $lines,
            route('server.updates'),
            data: ['components' => $components, 'packages' => array_map(fn (array $p) => ['name' => $p['name'], 'candidate' => $p['candidate'], 'kind' => $p['kind']], array_slice($worth, 0, 30))],
        ));

        $state->forceFill(['state' => "pending:{$signature}", 'notified_at' => now()])->save();
    }

    /**
     * @param  list<string>  $services
     */
    private function alertRestarts(array $services): void
    {
        $state = AlertState::for('host:restart');

        if ($services === []) {
            if ($state->state !== 'ok') {
                $state->forceFill(['state' => 'ok', 'notified_at' => null])->save();
            }

            return;
        }

        $signature = $this->signature($services);

        if (! $this->due($state, $signature)) {
            return;
        }

        $lines = ['An update replaced the program on disk, but the running service still uses the old one. Reloading is not enough, it has to be restarted.'];

        foreach ($services as $service) {
            $lines[] = "sudo systemctl restart {$service}".($service === 'docker' ? ' (this stops the containers unless Docker has live-restore on)' : '');
        }

        $this->alerter->send(new AlertMessage(
            AlertEvent::RestartNeeded,
            $this->join($services).' needs a restart after an update',
            $lines,
            route('server.updates'),
            data: ['services' => $services],
        ));

        $state->forceFill(['state' => "pending:{$signature}", 'notified_at' => now()])->save();
    }

    /** Whether a message is due: the set changed, or it stayed the same for a week. */
    private function due(AlertState $state, string $signature): bool
    {
        if ($state->state !== "pending:{$signature}") {
            return true;
        }

        return $state->notified_at === null || $state->notified_at->isBefore(now()->subDays(self::REMINDER_DAYS));
    }

    /**
     * @param  list<string>  $parts
     */
    private function signature(array $parts): string
    {
        sort($parts);

        return substr(sha1(implode("\n", $parts)), 0, 12);
    }

    /**
     * @param  list<string>  $items
     */
    private function join(array $items): string
    {
        return count($items) <= 1 ? implode('', $items) : implode(', ', array_slice($items, 0, -1)).' and '.$items[count($items) - 1];
    }
}
