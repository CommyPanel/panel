<?php

use App\Ai\AiSettings;
use App\Ai\Assistant;
use App\Ai\Guide\Guide;
use App\Ai\Guide\Targets;
use App\Ai\Tools\ShowPlace;
use App\Auth\Permissions;
use App\Auth\SyncRolesAndPermissions;
use App\Dns\DnsResolver;
use App\Enums\DatabaseEngine;
use App\Enums\DeploymentStatus;
use App\Enums\SetupStep;
use App\Models\AiMessage;
use App\Models\AiProvider;
use App\Models\App;
use App\Models\DatabaseServer;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Ai\Tools\Request;
use Symfony\Component\Finder\Finder;
use Tests\Support\FakeDnsResolver;

beforeEach(function () {
    app(SyncRolesAndPermissions::class)();
    $this->user = User::factory()->create();
    $this->shop = App::factory()->create(['name' => 'My Shop', 'slug' => 'shop']);
    $this->guide = new Guide;
    $this->show = function (string $place, array $more = [], ?User $user = null): array {
        $answer = json_decode((new ShowPlace($user ?? $this->user, $this->guide))->handle(new Request(['place' => $place, 'note' => 'Press it.', ...$more])), true);

        return [...$answer, 'step' => $this->guide->take()[0] ?? null];
    };
    $this->only = function (string ...$permissions): User {
        $user = User::factory()->regular()->create();
        $user->givePermissionTo([Permissions::AI_USE, ...$permissions]);

        return $user;
    };
});

it('has an element for every place, and a place for every element', function () {
    $marks = [];

    foreach (Finder::create()->files()->in(resource_path('js'))->name('*.tsx') as $file) {
        preg_match_all('/data-guide="([a-z_.]+)"/', $file->getContents(), $found);
        array_push($marks, ...$found[1]);
    }

    $wanted = array_map(fn ($target, string $name) => $target->mark ?? $name, Targets::all(), array_keys(Targets::all()));

    expect(collect($marks)->unique()->sort()->values()->all())->toBe(collect($wanted)->unique()->sort()->values()->all());
});

it('asks for the permission of the page it opens', function () {
    foreach (Targets::all() as $name => $target) {
        $path = preg_replace('/\{\w+\}/', '1', strtok($target->path, '?'));
        $route = Route::getRoutes()->match(Illuminate\Http\Request::create($path));
        $needed = array_map(fn (string $m) => substr($m, 4), array_values(array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'can:'))));

        expect(array_diff($needed, $target->permissions))->toBe([], $name)
            ->and(array_diff($target->permissions, array_keys(Permissions::definitions())))->toBe([], $name)
            ->and($name === 'app' || $name === 'database' || Targets::label($name) !== '')->toBeTrue($name);
    }
});

it('points to a place with an address of its own making', function () {
    expect(($this->show)('app.deploy', ['item' => 'Shop']))->toMatchArray([
        'shown' => true,
        'step' => ['target' => 'app.deploy', 'url' => '/apps/shop', 'label' => 'Deploy', 'note' => 'Press it.'],
    ])
        ->and(($this->show)('app', ['item' => 'shop'])['step'])->toMatchArray(['target' => 'page', 'label' => 'My Shop'])
        ->and(($this->show)('app.env.add', ['item' => 'shop'])['step']['url'])->toBe('/apps/shop?tab=environment')
        ->and(($this->show)('apps.create', ['item' => 'https://evil.example.com', 'url' => 'https://evil.example.com'])['step']['url'])->toBe('/apps');

    $server = DatabaseServer::query()->create(['name' => 'Main', 'slug' => 'main', 'engine' => DatabaseEngine::Postgres, 'version' => '17', 'status' => 'running', 'root_password' => 'x']);
    $domain = Domain::query()->create(['name' => 'shop.example.com', 'app_id' => $this->shop->id, 'status' => 'pending']);

    expect(($this->show)('database.add', ['item' => 'main'])['step']['url'])->toBe('/databases/main')
        ->and(($this->show)('domain.dns', ['item' => 'shop.example.com'])['step']['url'])->toBe("/domains/{$domain->id}");

    $server->update(['status' => 'stopped']);
    expect(($this->show)('database.add', ['item' => 'main']))->toMatchArray(['shown' => false, 'step' => null]);
});

it('opens the log of the newest deployment, or of the one asked for', function () {
    expect(($this->show)('app.deployment_log', ['item' => 'shop'])['problem'])->toContain('no such deployment');

    foreach ([4, 5] as $number) {
        Deployment::factory()->create(['app_id' => $this->shop->id, 'number' => $number, 'status' => DeploymentStatus::Failed]);
    }

    expect(($this->show)('app.deployment_log', ['item' => 'shop'])['step']['url'])->toBe('/apps/shop/deployments/5')
        ->and(($this->show)('app.deployment_log', ['item' => 'shop', 'deployment' => 4])['step']['url'])->toBe('/apps/shop/deployments/4')
        ->and(($this->show)('app.deployment_log', ['item' => 'shop', 'deployment' => 9]))->toMatchArray(['shown' => false, 'step' => null]);
});

it('goes nowhere without the permission, and names it', function () {
    $user = ($this->only)(Permissions::APPS_VIEW);

    expect(($this->show)('app.deploy', ['item' => 'shop'], $user))->toMatchArray(['shown' => false, 'step' => null])
        ->and(($this->show)('app.deploy', ['item' => 'shop'], $user)['problem'])->toContain('Deploy')
        ->and(($this->show)('app', ['item' => 'shop'], $user)['shown'])->toBeTrue()
        // Whether something exists is not told either.
        ->and(($this->show)('app', ['item' => 'shop'], ($this->only)())['problem'])->toBe(($this->show)('app', ['item' => 'nope'], ($this->only)())['problem'])
        ->and(($this->show)('account.two_factor', [], ($this->only)())['shown'])->toBeTrue()
        ->and((new ShowPlace(User::factory()->regular()->create(), $this->guide))->handle(new Request(['place' => 'dashboard'])))->toBe('The person is not allowed to see this.');
});

it('says so when there is nothing to point to', function (string $place, array $app, string $problem) {
    $this->shop->update($app);

    expect(($this->show)($place, ['item' => 'shop'])['problem'])->toContain($problem);
})->with([
    'unfinished setup' => ['app.deploy', ['setup_step' => SetupStep::Source], '/apps/shop/setup'],
    'no container' => ['app.power', [], 'no running or stopped container'],
    'no changes' => ['app.apply_changes', [], 'no changes'],
    'no volumes' => ['app.volumes.backups', [], 'no volumes'],
    'no services' => ['app.services', [], 'Only Laravel'],
    'another app' => ['app.unknown', [], 'no such place'],
]);

it('points to the remote access of a server that has it', function () {
    $server = DatabaseServer::query()->create(['name' => 'Main', 'slug' => 'main', 'engine' => DatabaseEngine::Postgres, 'version' => '17', 'status' => 'running', 'root_password' => 'x']);

    expect(($this->show)('database.remote', ['item' => 'main'])['step'])->toMatchArray(['target' => 'database.remote', 'url' => '/databases/main', 'label' => 'Remote access']);

    $server->update(['status' => 'failed']);
    expect(($this->show)('database.remote', ['item' => 'main'])['shown'])->toBeFalse();
});

it('keeps the note short and on one line, and stops after a few places', function () {
    $step = ($this->show)('apps', ['note' => "One\n\ntwo ".str_repeat('x', 1000)])['step'];
    expect($step['note'])->toStartWith('One two')->and(mb_strlen($step['note']))->toBeLessThanOrEqual(300);

    foreach (range(2, Guide::MOST) as $i) {
        expect(($this->show)('apps')['shown'])->toBeTrue();
    }
    expect(($this->show)('apps'))->toMatchArray(['shown' => false, 'step' => null]);
});

describe('in a chat', function () {
    beforeEach(function () {
        Http::preventStrayRequests();
        app()->instance(DnsResolver::class, new FakeDnsResolver(['api.anthropic.com' => ['a' => ['203.0.113.10']]]));
        app(AiSettings::class)->save(['enabled' => true, 'default_model' => null, 'panel_tokens' => null, 'person_tokens' => null, 'keep_days' => 30]);
        $provider = AiProvider::query()->create(['name' => 'P', 'kind' => 'anthropic', 'key' => 'k', 'models' => [['id' => 'm', 'label' => 'M']], 'offered' => ['m']]);
        $this->ask = function (User $user, array $input, string $text) use ($provider): string {
            $sse = fn (array $events) => implode('', array_map(fn (array $e) => "event: {$e['type']}\ndata: ".json_encode($e)."\n\n", $events));
            $start = ['type' => 'message_start', 'message' => ['id' => 'm', 'model' => 'm', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];
            $block = fn (array $content, array $delta, string $reason) => [
                $start,
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => $content],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => $delta],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => $reason], 'usage' => ['output_tokens' => 5]],
                ['type' => 'message_stop'],
            ];
            $headers = ['Content-Type' => 'text/event-stream'];
            Http::fake(['api.anthropic.com/*' => Http::sequence()
                ->push($sse($block(['type' => 'tool_use', 'id' => 't', 'name' => 'show', 'input' => (object) []], ['type' => 'input_json_delta', 'partial_json' => json_encode($input)], 'tool_use')), 200, $headers)
                ->push($sse($text === '' ? [$start, ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]], ['type' => 'message_stop']] : $block(['type' => 'text', 'text' => ''], ['type' => 'text_delta', 'text' => $text], 'end_turn')), 200, $headers)]);

            return $this->actingAs($user)->postJson('/assistant/ask', ['question' => 'Where do I deploy?', 'model' => "{$provider->id}:m"])->assertOk()->streamedContent();
        };
        $this->step = ['target' => 'app.deploy', 'url' => '/apps/shop', 'label' => 'Deploy', 'note' => 'Press Deploy.'];
        $this->input = ['place' => 'app.deploy', 'item' => 'shop', 'note' => 'Press Deploy.'];
    });

    it('sends the place to the browser and keeps it with the answer', function () {
        $said = ($this->ask)($this->user, $this->input, 'It is at the top.');

        expect($said)->toContain('data: '.json_encode(['type' => 'show', 'step' => $this->step], JSON_UNESCAPED_UNICODE))->not->toContain('"type":"look"')
            ->and(AiMessage::query()->where('role', 'assistant')->sole()->looked_at)->toBe([['tool' => 'show', 'about' => 'Deploy', 'step' => $this->step]]);
    });

    it('sends nothing when the place is refused', function () {
        expect(($this->ask)(($this->only)(), $this->input, 'You may not deploy.'))->not->toContain('"type":"show"')->toContain('You may not deploy.')
            ->and(AiMessage::query()->where('role', 'assistant')->sole()->looked_at)->toBeNull();
    });

    it('answers with the note when the model only points', function () {
        expect(($this->ask)($this->user, $this->input, ''))->not->toContain('"type":"error"')
            ->and(AiMessage::query()->where('role', 'assistant')->sole()->content)->toBe('Press Deploy.');
    });
});

it('links only pages that exist', function () {
    $pages = json_decode((string) file_get_contents(resource_path('js/lib/pages.json')), true);
    $routes = array_map(fn ($route) => '/'.preg_replace('/\{[^}]+\}/', '{}', $route->uri()), app('router')->getRoutes()->get('GET'));
    $plain = fn (string $path) => (string) preg_replace(['/\{[^}]+\}/', '/\?.*/'], ['{}', ''], $path);

    expect(array_values(array_diff(array_map($plain, $pages), $routes)))->toBe([])
        // Everything the assistant can point to can be linked as well.
        ->and(array_values(array_diff(array_unique(array_map(fn ($target) => $plain($target->path), array_values(Targets::all()))), array_map($plain, $pages))))->toBe([]);
});

it('knows every command of the panel and no other', function () {
    preg_match_all('/^    ([a-z][a-z:-]*)\)$/m', (string) file_get_contents(base_path('installer/templates/commypanel-cli')), $found);
    $told = array_map(fn (string $command) => explode(' ', $command)[0], array_keys(Assistant::COMMANDS));

    expect($told)->toEqualCanonicalizing($found[1]);
});
