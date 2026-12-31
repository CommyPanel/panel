<?php

use App\Ai\AiProviderKind;
use App\Ai\AiSettings;
use App\Ai\Assistant;
use App\Ai\Toolbox;
use App\Ai\Tools\PanelTool;
use App\Auth\Permissions;
use App\Auth\SyncRolesAndPermissions;
use App\Dns\DnsResolver;
use App\Enums\DatabaseEngine;
use App\Enums\DeploymentStatus;
use App\Host\Data\ContainerSpec;
use App\Host\Data\HostInfo;
use App\Host\Data\TrafficStat;
use App\Host\Drivers\FakeHostDriver;
use App\Host\Exceptions\HostOperationFailed;
use App\Host\HostDriver;
use App\Models\AiMessage;
use App\Models\AiProvider;
use App\Models\App;
use App\Models\AppDatabaseLink;
use App\Models\DatabaseServer;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\ManagedDatabase;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Tools\Request;
use Tests\Support\FakeDnsResolver;

beforeEach(function () {
    app(SyncRolesAndPermissions::class)();
    Http::preventStrayRequests();
    $this->user = User::factory()->create();

    $this->shop = App::factory()->create([
        'name' => 'My Shop', 'slug' => 'shop', 'memory_limit_mb' => 256,
        'git_token' => 'SECRET-git-token', 'webhook_secret' => 'SECRET-webhook', 'deploy_key_private' => 'SECRET-deploy-key',
        'release_command' => 'migrate --password=SECRET-release', 'nginx_custom' => 'add_header X "SECRET-nginx";',
        'env_text' => 'API_KEY=SECRET-env-text',
    ]);
    $live = Deployment::factory()->create([
        'app_id' => $this->shop->id, 'number' => 4, 'status' => DeploymentStatus::Active, 'container_name' => 'shop-4', 'host_port' => 20001,
        'commit_sha' => str_repeat('a', 40), 'commit_message' => 'Fix the cart', 'log' => 'SECRET-build-log',
    ]);
    Deployment::factory()->create([
        'app_id' => $this->shop->id, 'number' => 5, 'status' => DeploymentStatus::Failed, 'error' => 'The app did not answer on port 8080.', 'log' => 'SECRET-build-log',
    ]);
    $this->shop->update(['active_deployment_id' => $live->id]);
    $this->shop->envVars()->create(['key' => 'API_KEY', 'value' => 'SECRET-env-value']);
    $this->shop->processes()->create(['name' => 'worker', 'kind' => 'custom', 'command' => 'work --token=SECRET-process', 'enabled' => true, 'replicas' => 1, 'overlap' => 'overlap', 'stop_grace_seconds' => 10, 'sort' => 0]);
    $this->shop->volumes()->create(['name' => 'uploads', 'path' => '/data', 'nightly_backup' => false]);
    Domain::query()->create(['name' => 'shop.example.com', 'app_id' => $this->shop->id, 'status' => 'misconfigured', 'last_check' => ['a' => ['203.0.113.9'], 'aaaa' => [], 'problems' => ['Points to another server.']]]);

    $server = DatabaseServer::query()->create([
        'name' => 'Main', 'slug' => 'main', 'engine' => DatabaseEngine::Postgres, 'version' => '17', 'status' => 'running', 'root_password' => 'SECRET-root-password',
        'remote_port' => 12345, 'remote_status' => 'open', 'remote_allow' => ['198.51.100.77/32'], 'remote_forever' => true, 'remote_opened_by' => 'someone@example.com',
    ]);
    $database = ManagedDatabase::query()->create(['database_server_id' => $server->id, 'name' => 'orders', 'username' => 'orders', 'password' => 'SECRET-db-password']);
    AppDatabaseLink::query()->create(['app_id' => $this->shop->id, 'managed_database_id' => $database->id, 'env_prefix' => 'DATABASE', 'env_style' => 'prefix']);

    app(HostDriver::class)->runContainer(new ContainerSpec('shop-4', 'commypanel/shop:4', 20001, 8080, memoryLimitMb: 256));
});

/** What a tool answers, whatever the person may see of it. */
function look(User $user, string $tool, array $arguments = []): string
{
    foreach (Toolbox::PANEL as $class) {
        $made = app()->make($class, ['user' => $user]);

        if ($made->name() === $tool) {
            return $made->handle(new Request($arguments));
        }
    }

    throw new LogicException("There is no tool {$tool}.");
}

function found(User $user, string $tool, array $arguments = []): array
{
    return json_decode(look($user, $tool, $arguments), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> */
function offered(User $user): array
{
    return array_map(fn ($tool) => $tool->name(), (new Toolbox)->for($user));
}

function allowedOnly(string ...$permissions): User
{
    $user = User::factory()->regular()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

const EVERY_TOOL = ['list_apps', 'show_app', 'app_health', 'variable_names', 'list_domains', 'list_databases', 'server_state', 'list_backups', 'read_build_log', 'read_app_log', 'list_code', 'search_code', 'read_code', 'list_volume_files', 'read_volume_file'];

describe('what a person may not see', function () {
    it('is neither offered nor answered', function (string $permission, array $tools) {
        $user = allowedOnly(Permissions::AI_USE, $permission);

        expect(offered($user))->toBe(['search_docs', 'show', ...$tools]);

        foreach (array_diff(EVERY_TOOL, $tools) as $tool) {
            expect(look($user, $tool, ['app' => 'shop']))->toBe('The person is not allowed to see this.');
        }
    })->with([
        'only the assistant' => [Permissions::AI_USE, []],
        'apps' => [Permissions::APPS_VIEW, ['list_apps', 'show_app', 'app_health', 'read_build_log']],
        'logs' => [Permissions::APPS_LOGS, ['read_app_log']],
        'code' => [Permissions::APPS_SOURCE, ['list_code', 'search_code', 'read_code']],
        'volumes' => [Permissions::APPS_VOLUMES, ['list_volume_files', 'read_volume_file']],
        'variables' => [Permissions::ENV_MANAGE, ['variable_names']],
        'domains' => [Permissions::DOMAINS_VIEW, ['list_domains']],
        'databases' => [Permissions::DATABASES_VIEW, ['list_databases']],
        'server' => [Permissions::SERVER_VIEW, ['server_state']],
        'backups' => [Permissions::BACKUPS_VIEW, ['list_backups']],
    ]);

    it('ends when the permission is taken away', function () {
        $user = allowedOnly(Permissions::APPS_VIEW);
        $tool = (new Toolbox)->for($user)[2];
        expect($tool)->toBeInstanceOf(PanelTool::class)->and($tool->handle(new Request))->toContain('shop');

        $user->revokePermissionTo(Permissions::APPS_VIEW);

        expect($tool->handle(new Request))->toBe('The person is not allowed to see this.');
    });

    it('leaves out the parts of an answer that need another permission', function () {
        expect(found(allowedOnly(Permissions::APPS_VIEW), 'show_app', ['app' => 'shop']))->not->toHaveKey('linked_databases')
            ->and(found(allowedOnly(Permissions::APPS_VIEW, Permissions::APPS_LINKS), 'show_app', ['app' => 'shop'])['linked_databases'][0])->toHaveKey('database', 'orders')->not->toHaveKey('remote_access_of_the_server')
            ->and(found(allowedOnly(Permissions::BACKUPS_VIEW), 'list_backups'))->not->toHaveKey('volumes')
            ->and(found(allowedOnly(Permissions::BACKUPS_VIEW, Permissions::APPS_VOLUMES), 'list_backups')['volumes'][0])->toBe(['app' => 'shop', 'volume' => 'uploads', 'nightly_backup' => false, 'last_backup_at' => null]);
    });

    it('is named in the instructions, so the assistant can say what is missing', function () {
        $told = fn (User $user) => (string) (new Assistant($user, [], AiProviderKind::Anthropic))->instructions();

        expect($told(allowedOnly(Permissions::APPS_VIEW)))->toContain('View domains')->not->toContain('View apps')
            ->and($told($this->user))->not->toContain('do not have these permissions');
    });
});

it('never gives a secret away, even to someone who may see everything', function () {
    $this->user->forceFill(['is_super' => true])->save();
    $all = implode("\n", array_map(fn (string $tool) => look($this->user, $tool, ['app' => 'shop']), EVERY_TOOL));

    expect($all)->toContain('API_KEY')->toContain('DATABASE_PASSWORD')->toContain('orders')
        ->not->toContain('SECRET')
        ->not->toContain('This could not be read')
        ->not->toContain('198.51.100.77')
        ->not->toContain('someone@example.com')
        ->not->toContain((string) config('app.key'));
});

it('hides secrets in what others wrote: errors and commit messages', function () {
    $this->shop->envVars()->create(['key' => 'LICENCE', 'value' => 'plainwords-and-more']);
    $this->shop->deployments()->where('number', 5)->update([
        'error' => 'The build failed: RUN npm run build --token=SECRET-in-command, licence plainwords-and-more',
        'commit_message' => 'Use https://me:SECRET-in-address@example.com',
    ]);
    DatabaseServer::query()->sole()->forceFill(['error' => 'could not log in with password=SECRET-in-error'])->save();
    $all = look($this->user, 'show_app', ['app' => 'shop']).look($this->user, 'list_apps').look($this->user, 'list_databases');

    expect($all)->toContain('The build failed')->toContain('[value of LICENCE]')->toContain('could not log in')->not->toContain('SECRET')->not->toContain('plainwords');
});

describe('what is found', function () {
    it('tells about the apps', function () {
        $app = found($this->user, 'list_apps')['apps'][0];

        expect($app)->toMatchArray(['slug' => 'shop', 'page' => '/apps/shop', 'domains' => ['shop.example.com'], 'live_deployment' => 4])
            ->and($app['newest_deployment'])->toMatchArray(['number' => 5, 'status' => 'failed', 'error' => 'The app did not answer on port 8080.']);
    });

    it('tells about one app, by its slug or name', function (string $wanted) {
        $app = found($this->user, 'show_app', ['app' => $wanted]);

        expect($app['slug'])->toBe('shop')
            ->and($app['runs_a_release_command'])->toBeTrue()
            ->and(array_column($app['last_deployments'], 'live', 'number'))->toBe([5 => false, 4 => true])
            ->and($app['last_deployments'][1]['commit_message'])->toBe('Fix the cart')
            ->and($app['processes'][0]['name'])->toBe('worker')
            ->and($app['volumes'][0]['path'])->toBe('/data');
    })->with(['shop', 'my shop']);

    it('says so when there is no such app', function () {
        expect(found($this->user, 'show_app', ['app' => 'nope'])['problem'])->toContain('no such app')
            ->and(found($this->user, 'show_app')['problem'])->toContain('no such app');
    });

    it('tells how an app is doing', function () {
        app(HostDriver::class)->useTraffic(fn () => [20001 => new TrafficStat(200, 10, p95: 250.0)]);
        $health = found($this->user, 'app_health', ['app' => 'shop']);

        expect($health['containers'][0])->toMatchArray(['process' => 'web', 'state' => 'running', 'memory_limit' => '256.0 MB'])
            ->and($health['traffic_last_30_minutes'][0])->toMatchArray(['deployment' => 4, 'live' => true, 'requests' => 200, 'error_percent' => 5]);
    });

    it('tells about domains, databases, the server and backups', function () {
        expect(found($this->user, 'list_domains')['domains'][0])->toMatchArray(['name' => 'shop.example.com', 'app' => 'shop', 'dns' => 'misconfigured', 'problems' => ['Points to another server.']]);

        $server = found($this->user, 'list_databases')['servers'][0];
        expect($server['remote_access'])->toMatchArray(['port' => 12345, 'number_of_allowed_addresses' => 1])
            ->and($server['databases'][0])->toMatchArray(['name' => 'orders', 'used_by_apps' => ['shop'], 'last_backup_at' => null]);

        $state = found($this->user, 'server_state');
        expect($state['host'])->toMatchArray(['disk_used_percent' => 50, 'disk_level' => 'ok'])
            ->and($state['containers_using_most_memory'][0]['app'])->toBe('shop')
            ->and($state['updates'])->toBe('Not known.');

        expect(found($this->user, 'list_backups'))->toMatchArray(['panel_backups' => [], 'copies_elsewhere' => false]);
    });

    it('says plainly whether a database server is open to the internet', function (array $server, string $state, ?string $ends) {
        DatabaseServer::query()->sole()->forceFill($server)->save();
        $told = found($this->user, 'list_databases')['servers'][0]['remote_access'];

        expect($told['state'])->toStartWith($state)
            ->and($told['ends_by_itself'] ?? null)->toBe($ends)
            ->and(found($this->user, 'show_app', ['app' => 'shop'])['linked_databases'][0]['remote_access_of_the_server'])->toBe($told);
    })->with([
        'open without end' => [[], 'OPEN', 'never: it stays open until someone closes it'],
        'open for a while' => [['remote_forever' => false, 'remote_expires_at' => '2027-03-01 12:00:00'], 'OPEN', 'yes, at 2027-03-01T12:00:00+00:00'],
        'closed' => [['remote_port' => null, 'remote_status' => null, 'remote_forever' => false], 'closed', null],
        'not opened' => [['remote_status' => 'failed'], 'should be open', 'never: it stays open until someone closes it'],
    ]);

    it('tells what is switched on for an app', function () {
        expect(found($this->user, 'show_app', ['app' => 'shop']))->toMatchArray(['deploys_when_the_branch_is_pushed' => 'when the repository calls the webhook of this app', 'watches_new_releases_and_rolls_back' => 'yes, for 5 minutes', 'gradual_rollout' => false]);

        $this->shop->update(['github_auto_deploy' => true, 'watch_enabled' => false]);

        expect(found($this->user, 'show_app', ['app' => 'shop']))->toMatchArray(['deploys_when_the_branch_is_pushed' => 'yes, through GitHub', 'watches_new_releases_and_rolls_back' => 'no']);
    });

    it('still answers when the agent does not', function () {
        app()->instance(HostDriver::class, new class extends FakeHostDriver
        {
            public function systemInfo(): HostInfo
            {
                throw new HostOperationFailed('The CommyPanel agent is not reachable.');
            }

            public function listContainers(): array
            {
                throw new HostOperationFailed('The CommyPanel agent is not reachable.');
            }
        });

        expect(found($this->user, 'server_state')['host'])->toBe(['problem' => 'The CommyPanel agent is not reachable.'])
            ->and(found($this->user, 'server_state')['nginx']['running'])->toBeTrue()
            ->and(found($this->user, 'app_health', ['app' => 'shop']))->toMatchArray(['slug' => 'shop', 'containers' => ['problem' => 'The CommyPanel agent is not reachable.']]);
    });
});

describe('in a chat', function () {
    beforeEach(function () {
        app()->instance(DnsResolver::class, new FakeDnsResolver([
            'api.anthropic.com' => ['a' => ['203.0.113.10']],
            'api.openai.com' => ['a' => ['203.0.113.11']],
            'generativelanguage.googleapis.com' => ['a' => ['203.0.113.12']],
        ]));
        app(AiSettings::class)->save(['enabled' => true, 'default_model' => null, 'panel_tokens' => null, 'person_tokens' => null, 'keep_days' => 30]);
        $this->ask = function (User $user, string $kind = 'anthropic') {
            $provider = AiProvider::query()->create(['name' => 'P', 'kind' => $kind, 'key' => 'k', 'models' => [['id' => 'm', 'label' => 'M']], 'offered' => ['m']]);

            return $this->actingAs($user)->postJson('/assistant/ask', ['question' => 'Is the shop fine?', 'model' => "{$provider->id}:m"])->assertOk()->streamedContent();
        };
        $this->steps = fn () => Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(toolStep('show_app', ['app' => 'shop']), 200, ['Content-Type' => 'text/event-stream'])
            ->push(textStep('Deployment 5 failed.'), 200, ['Content-Type' => 'text/event-stream'])]);
    });

    it('looks and answers', function () {
        ($this->steps)();

        expect(($this->ask)($this->user))->toContain('Deployment 5 failed.')
            ->and(AiMessage::query()->where('role', 'assistant')->sole()->looked_at)->toBe([['tool' => 'show_app', 'about' => 'shop']]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), 'tool_result') && str_contains($r->body(), 'did not answer on port 8080'));
    });

    it('gives nothing when the model asks for a tool the person was not offered', function () {
        ($this->steps)();

        // It is told, and goes on to answer.
        expect(($this->ask)(allowedOnly(Permissions::AI_USE)))->toContain('Deployment 5 failed.')->not->toContain('"type":"error"')->not->toContain('"type":"look"');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->body(), 'did not answer on port 8080'));
    });

    it('describes tools without arguments in a way each provider takes', function (string $kind) {
        Http::fake(['*' => Http::response('', 500)]);

        ($this->ask)($this->user, $kind);

        Http::assertSent(function (HttpRequest $r) {
            expect($r->body())->toContain('list_apps')->not->toContain('"properties":[]')->not->toContain('"input_schema":[]')->not->toContain('"parameters":[]');

            return true;
        });
    })->with(['anthropic', 'openai', 'gemini']);
});

function sse(array $events): string
{
    return implode('', array_map(fn (array $e) => "event: {$e['type']}\ndata: ".json_encode($e)."\n\n", $events));
}

function toolStep(string $tool, array $input): string
{
    return sse([
        ['type' => 'message_start', 'message' => ['id' => 'm', 'model' => 'm', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'tool_1', 'name' => $tool, 'input' => (object) []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($input)]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 5]],
        ['type' => 'message_stop'],
    ]);
}

function textStep(string $text): string
{
    return sse([
        ['type' => 'message_start', 'message' => ['id' => 'm', 'model' => 'm', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 5]],
        ['type' => 'message_stop'],
    ]);
}
