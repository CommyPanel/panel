<?php

use App\Alerts\AlertEvent;
use App\Alerts\AlertKind;
use App\Auth\SyncRolesAndPermissions;
use App\Host\Data\SecurityUpdates;
use App\Host\Drivers\AgentHostDriver;
use App\Host\Drivers\FakeHostDriver;
use App\Host\Exceptions\HostOperationFailed;
use App\Host\HostDriver;
use App\Host\HostUpdates;
use App\Jobs\CheckHostUpdatesJob;
use App\Jobs\SendAlertJob;
use App\Models\AlertState;
use App\Models\AlertTarget;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    Cache::flush();
    Carbon::setTestNow('2026-11-28 10:00:00');
    app(SyncRolesAndPermissions::class)();
    AlertTarget::query()->create(['name' => 'Chat', 'kind' => AlertKind::Slack, 'address' => 'https://hooks.example.com/x', 'events' => AlertEvent::keys()]);
    $this->host = app(HostDriver::class);
    expect($this->host)->toBeInstanceOf(FakeHostDriver::class);

    $this->nginx = fn (string $kind = 'security', string $candidate = '1.26.3-3+deb13u11') => [
        'name' => 'nginx', 'installed' => '1.26.3-3+deb13u10', 'candidate' => $candidate, 'component' => 'nginx', 'kind' => $kind,
    ];
    $this->pending = fn (array $packages = [], array $restarts = [], ?string $error = null, bool $supported = true) => $this->host->setSecurityUpdates(
        new SecurityUpdates(supported: $supported, listsRefreshedAt: now()->subHours(2)->getTimestamp(), packages: $packages, restarts: $restarts, error: $error),
    );
    $this->sent = fn (): array => Queue::pushed(SendAlertJob::class)->map(fn ($job) => $job->message->event->value)->values()->all();
    $this->look = fn () => app(HostUpdates::class)->check();
});

describe('looking', function () {
    it('keeps what the agent found, and nothing is sent when nothing is waiting', function () {
        ($this->pending)();
        ($this->look)();

        $snapshot = app(HostUpdates::class)->snapshot();
        expect($snapshot['packages'])->toBe([])
            ->and($snapshot['supported'])->toBeTrue()
            ->and($snapshot['unreachable'])->toBeFalse()
            ->and(($this->sent)())->toBe([]);
    });

    it('queues a first check when a page finds no answer yet, but only once in a while', function () {
        app(HostUpdates::class)->forPage();
        app(HostUpdates::class)->forPage();

        Queue::assertPushed(CheckHostUpdatesJob::class, 1);

        ($this->look)();
        app(HostUpdates::class)->forPage();

        Queue::assertPushed(CheckHostUpdatesJob::class, 1);
    });

    it('keeps the last answer, with a note, when the agent cannot be asked, and sends nothing', function () {
        ($this->pending)([($this->nginx)()]);
        ($this->look)();
        $this->host->setSecurityUpdates(new HostOperationFailed('down'));
        ($this->look)();

        $snapshot = app(HostUpdates::class)->snapshot();
        expect($snapshot['unreachable'])->toBeTrue()
            ->and($snapshot['packages'])->toHaveCount(1)
            ->and(($this->sent)())->toBe([AlertEvent::UpdatesAvailable->value]); // only the first look's
    });
});

describe('telling people', function () {
    it('sends one message for new security updates and not again for the same ones', function () {
        ($this->pending)([($this->nginx)()]);

        ($this->look)();
        ($this->look)();
        Carbon::setTestNow(now()->addDays(3));
        ($this->look)();

        expect(($this->sent)())->toBe([AlertEvent::UpdatesAvailable->value]);

        $message = Queue::pushed(SendAlertJob::class)->first()->message;
        expect($message->title)->toBe('Updates are waiting for nginx')
            ->and($message->lines[0])->toBe('nginx: 1.26.3-3+deb13u10 → 1.26.3-3+deb13u11 (security)')
            ->and(implode(' ', $message->lines))->toContain('CommyPanel does not install updates by itself')
            ->and($message->link)->toEndWith('/server/updates');
    });

    it('sends again when the set changes, and as a reminder after a week', function () {
        ($this->pending)([($this->nginx)()]);
        ($this->look)();

        ($this->pending)([($this->nginx)(candidate: '1.26.3-3+deb13u12')]);
        ($this->look)();
        expect(($this->sent)())->toHaveCount(2);

        Carbon::setTestNow(now()->addDays(HostUpdates::REMINDER_DAYS)->addMinute());
        ($this->look)();
        expect(($this->sent)())->toHaveCount(3);
    });

    it('treats upgrades from another repository as worth a message, but not the distribution\'s ordinary updates', function () {
        ($this->pending)([($this->nginx)('update')]);
        ($this->look)();
        expect(($this->sent)())->toBe([]);

        ($this->pending)([[...($this->nginx)('vendor'), 'name' => 'docker-ce', 'component' => 'docker']]);
        ($this->look)();
        expect(($this->sent)())->toBe([AlertEvent::UpdatesAvailable->value]);
    });

    it('is quiet once everything is updated, and speaks again for the next update', function () {
        ($this->pending)([($this->nginx)()]);
        ($this->look)();
        ($this->pending)();
        ($this->look)();

        expect(AlertState::for('host:updates')->state)->toBe('ok');

        ($this->pending)([($this->nginx)()]);
        ($this->look)();
        expect(($this->sent)())->toHaveCount(2);
    });

    it('tells which service needs a restart, once, with the command', function () {
        ($this->pending)([], ['nginx', 'docker']);
        ($this->look)();
        ($this->look)();

        expect(($this->sent)())->toBe([AlertEvent::RestartNeeded->value]);

        $message = Queue::pushed(SendAlertJob::class)->first()->message;
        expect($message->title)->toBe('nginx and docker needs a restart after an update')
            ->and($message->lines)->toContain('sudo systemctl restart nginx')
            ->and(implode(' ', $message->lines))->toContain('live-restore');
    });

    it('does not read a failed or unsupported look as "all updated"', function () {
        ($this->pending)([($this->nginx)()]);
        ($this->look)();
        $before = AlertState::for('host:updates')->state;

        ($this->pending)([], [], 'apt could not list the updates');
        ($this->look)();
        ($this->pending)([], [], null, false);
        ($this->look)();

        expect(AlertState::for('host:updates')->state)->toBe($before)->and(($this->sent)())->toHaveCount(1);
    });

    it('sends only to channels that listen to the event', function () {
        AlertTarget::query()->delete();
        AlertTarget::query()->create(['name' => 'Quiet', 'kind' => AlertKind::Slack, 'address' => 'https://hooks.example.com/y', 'events' => [AlertEvent::DiskWarning->value]]);
        ($this->pending)([($this->nginx)()]);
        ($this->look)();

        expect(($this->sent)())->toBe([]);
    });

    it('is on by default for a new channel', function () {
        expect(AlertEvent::defaults())->toContain('server.updates_available', 'server.restart_needed');
    });
});

describe('the agent\'s answer', function () {
    it('keeps only plain package facts', function () {
        Http::fake(['agent/*' => Http::response([
            'supported' => true, 'lists_refreshed_at' => 1764300000,
            'packages' => [
                ['name' => 'nginx', 'installed' => '1.0', 'candidate' => '1.1', 'component' => 'nginx', 'kind' => 'security'],
                ['name' => 'nginx; rm -rf /', 'installed' => '1.0', 'candidate' => '1.1', 'component' => 'nginx', 'kind' => 'security'],
                ['name' => 'bash', 'installed' => '1.0', 'candidate' => '1.1', 'component' => 'shell', 'kind' => 'security'],
                ['name' => 'php8.4-fpm', 'installed' => '1.0', 'candidate' => '1.1', 'component' => 'php', 'kind' => 'bogus'],
            ],
            'restarts' => [['service' => 'nginx'], ['service' => 'nginx'], ['service' => 'x y'], ['service' => 'php8.4-fpm']],
        ])]);

        $updates = (new AgentHostDriver('/nonexistent/agent.sock'))->securityUpdates();

        expect($updates->supported)->toBeTrue()
            ->and($updates->listsRefreshedAt)->toBe(1764300000)
            ->and(array_column($updates->packages, 'name'))->toBe(['nginx'])
            ->and($updates->restarts)->toBe(['nginx', 'php8.4-fpm']);
    });

    it('reports an agent that does not know the action as a failure to ask', function () {
        Http::fake(['agent/*' => Http::response('404 page not found', 404)]);

        expect(fn () => (new AgentHostDriver('/nonexistent/agent.sock'))->securityUpdates())->toThrow(HostOperationFailed::class);
    });
});

describe('the Server page', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    });

    it('shows what the last check found, and reads only the cache', function () {
        ($this->pending)([($this->nginx)()], ['nginx']);
        ($this->look)();

        $this->get('/server/updates')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('server/updates')
            ->where('snapshot.packages.0.name', 'nginx')
            ->where('snapshot.packages.0.kind', 'security')
            ->where('snapshot.restarts', ['nginx'])
            ->where('checking', false));

        $this->get('/server')->assertInertia(fn (Assert $page) => $page
            ->where('updates.waiting', 1)->where('updates.security', 1)->where('updates.restarts', 1));
    });

    it('says it is looking, and queues the first check, before there is an answer', function () {
        $this->get('/server/updates')->assertInertia(fn (Assert $page) => $page->where('snapshot', null)->where('checking', true));

        Queue::assertPushed(CheckHostUpdatesJob::class);
    });

    it('lets people who manage the server check again, and limits it', function () {
        $this->post('/server/updates/check')->assertRedirect();
        Queue::assertPushed(CheckHostUpdatesJob::class, 1);

        $viewer = User::factory()->regular()->create();
        $viewer->givePermissionTo('server.view');

        $this->actingAs($viewer)->post('/server/updates/check')->assertForbidden();
        $this->actingAs($viewer)->get('/server/updates')->assertOk();
    });
});

describe('the schedule', function () {
    it('looks every hour', function () {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'commypanel:check-host-updates'));

        expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('23 * * * *');

        $this->artisan('commypanel:check-host-updates')->assertSuccessful();
        Queue::assertPushed(CheckHostUpdatesJob::class);
    });
});
