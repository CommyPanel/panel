<?php

use App\Auth\SyncRolesAndPermissions;
use App\Dns\PanelDomain;
use App\Host\Drivers\FakeHostDriver;
use App\Host\HostDriver;
use App\Models\AuditLog;
use App\Models\User;
use App\Tls\PanelAccess;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    app(SyncRolesAndPermissions::class)();
    $this->actingAs(User::factory()->create());
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->host = app(HostDriver::class);

    $panel = app(PanelDomain::class);
    $panel->set('panel.example.com');
    $panel->markIssued(Carbon::parse(now()->addDays(60)));
});

function panelSite(): mixed
{
    /** @var FakeHostDriver $host */
    $host = app(HostDriver::class);

    return $host->sites()['panel'] ?? null;
}

$login = ['enabled' => true, 'username' => 'ops', 'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery'];

it('asks for a password confirmation', function () use ($login) {
    $this->withSession(['auth.password_confirmed_at' => 0]);

    $this->put('/server/nginx/login', $login)->assertRedirect('/user/confirm-password');
    $this->put('/server/nginx/addresses', ['addresses' => ''])->assertRedirect('/user/confirm-password');

    expect(app(PanelAccess::class)->forNginx())->toBeNull();
});

it('is for people who manage the server', function () use ($login) {
    $viewer = User::factory()->regular()->create();
    $viewer->givePermissionTo('server.view');
    $this->actingAs($viewer);

    $this->put('/server/nginx/login', $login)->assertForbidden();
    $this->put('/server/nginx/addresses', ['addresses' => '203.0.113.9'])->assertForbidden();
    $this->get('/server/nginx')->assertInertia(fn (Assert $page) => $page->where('access', null));
});

it('gives nginx a hash, never the password', function () use ($login) {
    $this->put('/server/nginx/login', $login)->assertSessionHasNoErrors();

    $access = panelSite()->access;

    expect($access->user)->toBe('ops')
        ->and($access->hash)->toStartWith('$6$')
        ->and(crypt('correct-horse-battery', $access->hash))->toBe($access->hash)
        ->and(AuditLog::query()->where('action', 'panel.login_protection_changed')->count())->toBe(1);

    $this->get('/server/nginx')->assertInertia(fn (Assert $page) => $page
        ->where('access.username', 'ops')
        ->missing('access.hash'));
});

it('keeps the password when only the name changes, and switches off', function () use ($login) {
    $this->put('/server/nginx/login', $login);
    $hash = panelSite()->access->hash;

    $this->put('/server/nginx/login', ['enabled' => true, 'username' => 'admin'])->assertSessionHasNoErrors();
    expect(panelSite()->access->user)->toBe('admin')->and(panelSite()->access->hash)->toBe($hash);

    $this->put('/server/nginx/login', ['enabled' => false])->assertSessionHasNoErrors();
    expect(panelSite()->access)->toBeNull();
});

it('refuses a weak or unusable login', function (array $input, string $field) use ($login) {
    $this->put('/server/nginx/login', [...$login, ...$input])->assertSessionHasErrors($field);

    expect(app(PanelAccess::class)->username())->toBeNull();
})->with([
    'short' => [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
    'mistyped' => [['password_confirmation' => 'something-else-here'], 'password'],
    'colon in the name' => [['username' => 'a:b'], 'username'],
    'no password' => [['password' => '', 'password_confirmation' => ''], 'password'],
]);

it('limits the addresses, in their usual form', function () {
    $this->put('/server/nginx/addresses', ['addresses' => "127.0.0.1\n203.0.113.0/24, 2001:DB8::1 127.0.0.1"])
        ->assertSessionHasNoErrors();

    expect(panelSite()->access->allow)->toBe(['127.0.0.1', '203.0.113.0/24', '2001:db8::1'])
        ->and(panelSite()->access->user)->toBeNull();

    $this->put('/server/nginx/addresses', ['addresses' => ''])->assertSessionHasNoErrors();
    expect(panelSite()->access)->toBeNull();
});

it('refuses a list that would lock out the person saving it', function () {
    $this->put('/server/nginx/addresses', ['addresses' => '203.0.113.9'])->assertSessionHasErrors('addresses');

    expect(app(PanelAccess::class)->addresses())->toBe([]);
});

it('refuses entries that are not addresses', function (string $entry) {
    $this->put('/server/nginx/addresses', ['addresses' => "127.0.0.1 {$entry}"])->assertSessionHasErrors('addresses');
})->with(['example.com', '0.0.0.0/0', '10.0.0.0/33', '1.2.3.4;', 'all', 'fe80::1%eth0']);

it('keeps the old settings when nginx does not take the new ones', function () use ($login) {
    $this->host->failOn('applyNginxSite');

    $this->put('/server/nginx/login', $login)->assertSessionHasErrors('access');

    expect(app(PanelAccess::class)->username())->toBeNull();
});

describe('commypanel:reset-access', function () use ($login) {
    beforeEach(function () use ($login) {
        $this->put('/server/nginx/login', $login);
        $this->put('/server/nginx/addresses', ['addresses' => '127.0.0.1']);
    });

    it('lifts both limits', function () {
        $this->artisan('commypanel:reset-access')->assertSuccessful();

        expect(panelSite()->access)->toBeNull()
            ->and(AuditLog::query()->where('action', 'panel.access_reset')->count())->toBe(1);
    });

    it('lifts one of them', function () {
        $this->artisan('commypanel:reset-access', ['what' => 'addresses'])->assertSuccessful();
        expect(panelSite()->access->allow)->toBe([])->and(panelSite()->access->user)->toBe('ops');

        $this->artisan('commypanel:reset-access', ['what' => 'password'])->assertSuccessful();
        expect(panelSite()->access)->toBeNull();
    });

    it('refuses anything else', function () {
        $this->artisan('commypanel:reset-access', ['what' => 'everything'])->assertFailed();

        expect(panelSite()->access)->not->toBeNull();
    });
});

describe('through Cloudflare', function () {
    beforeEach(fn () => $this->withServerVariables(['REMOTE_ADDR' => '172.69.222.139']));

    it('says that the address is not the visitor\'s', function () {
        $this->get('/server/nginx')->assertInertia(fn (Assert $page) => $page->where('access.through_cloudflare', true));

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('/server/nginx')->assertInertia(fn (Assert $page) => $page->where('access.through_cloudflare', false));
    });

    it('refuses a list and does not suggest adding the address', function () {
        $this->put('/server/nginx/addresses', ['addresses' => '203.0.113.9'])->assertSessionHasErrors('addresses');

        expect(session('errors')->first('addresses'))->toContain('DNS only')->not->toContain('Add it first')
            ->and(app(PanelAccess::class)->addresses())->toBe([]);
    });

    it('refuses a single Cloudflare address, but takes its ranges', function () {
        $this->put('/server/nginx/addresses', ['addresses' => '172.69.222.139'])->assertSessionHasErrors('addresses');
        expect(app(PanelAccess::class)->addresses())->toBe([]);

        $this->put('/server/nginx/addresses', ['addresses' => '172.64.0.0/13'])->assertSessionHasNoErrors();
        expect(app(PanelAccess::class)->addresses())->toBe(['172.64.0.0/13']);
    });

    it('can still empty the list', function () {
        $this->put('/server/nginx/addresses', ['addresses' => ''])->assertSessionHasNoErrors();
    });
});
