<?php

use App\Ai\AiSettings;
use App\Auth\SyncRolesAndPermissions;
use App\Dns\DnsResolver;
use App\Models\AiProvider;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeDnsResolver;

const AI_KEY = 'sk-test-very-secret-key-1234567890';

beforeEach(function () {
    app(SyncRolesAndPermissions::class)();
    app()->instance(DnsResolver::class, new FakeDnsResolver([
        'api.anthropic.com' => ['a' => ['203.0.113.10']],
        'api.openai.com' => ['a' => ['203.0.113.11']],
        'openrouter.ai' => ['a' => ['203.0.113.12']],
        'generativelanguage.googleapis.com' => ['a' => ['203.0.113.13']],
        'ai.example.com' => ['a' => ['203.0.113.14']],
        'other.example.com' => ['a' => ['203.0.113.15']],
        'sneaky.example.com' => ['a' => ['127.0.0.1']],
    ]));
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()]);
});

function aiProvider(array $with = []): AiProvider
{
    return AiProvider::query()->create([
        'name' => 'Claude', 'kind' => 'anthropic', 'key' => AI_KEY,
        'models' => [['id' => 'model-a', 'label' => 'Model A'], ['id' => 'model-b', 'label' => 'Model B']],
        'offered' => ['model-a'], ...$with,
    ]);
}

describe('access', function () {
    it('needs the permission', function () {
        $provider = aiProvider();
        $this->actingAs(User::factory()->regular()->create());

        $this->get('/settings/assistant')->assertForbidden();
        $this->put('/settings/assistant')->assertForbidden();
        $this->post('/settings/assistant/providers')->assertForbidden();
        $this->put("/settings/assistant/providers/{$provider->id}")->assertForbidden();
        $this->post("/settings/assistant/providers/{$provider->id}/refresh")->assertForbidden();
        $this->put("/settings/assistant/providers/{$provider->id}/models")->assertForbidden();
        $this->delete("/settings/assistant/providers/{$provider->id}")->assertForbidden();
    });

    it('asks for the password before a change', function () {
        $provider = aiProvider();
        $this->withSession(['auth.password_confirmed_at' => 0]);

        foreach ([['put', ''], ['post', '/providers'], ['put', "/providers/{$provider->id}"], ['put', "/providers/{$provider->id}/models"], ['delete', "/providers/{$provider->id}"]] as [$method, $path]) {
            $this->{$method}('/settings/assistant'.$path)->assertRedirect('/user/confirm-password');
        }

        expect(AiProvider::query()->count())->toBe(1);
    });
});

describe('a provider', function () {
    it('is tested, stored encrypted and never shown again', function () {
        Http::fake(['api.anthropic.com/*' => Http::response(['data' => [['id' => 'claude-x', 'display_name' => 'Claude X'], ['id' => 'claude-y', 'display_name' => 'Claude Y']]])]);

        $this->post('/settings/assistant/providers', ['kind' => 'anthropic', 'name' => 'Claude', 'key' => AI_KEY])->assertSessionHasNoErrors();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.anthropic.com/v1/models?limit=1000' && $r->hasHeader('x-api-key', AI_KEY));
        $provider = AiProvider::query()->sole();
        expect($provider->secret())->toBe(AI_KEY)
            ->and($provider->offered)->toBe([])
            ->and($provider->models)->toBe([['id' => 'claude-x', 'label' => 'Claude X'], ['id' => 'claude-y', 'label' => 'Claude Y']])
            ->and(DB::table('ai_providers')->value('key'))->not->toContain(AI_KEY)
            ->and(json_encode(AuditLog::query()->get()))->toContain('ai.provider_saved')->not->toContain(AI_KEY);

        $page = $this->get('/settings/assistant')->assertInertia(fn (Assert $p) => $p->component('settings/assistant')->where('providers.0.has_key', true)->missing('providers.0.key'));
        expect($page->getContent())->not->toContain(AI_KEY);
    });

    it('is not saved when the key does not work', function (int $status, array $body) {
        Http::fake(['*' => Http::response($body, $status)]);

        $this->post('/settings/assistant/providers', ['kind' => 'gemini', 'name' => 'x', 'key' => AI_KEY])->assertSessionHasErrors('key');

        expect(AiProvider::query()->count())->toBe(0)
            ->and(session('errors')->first('key'))->toContain('did not accept')->not->toContain(AI_KEY);
    })->with([
        'unauthorized' => [401, []],
        'gemini says 400' => [400, ['error' => ['message' => 'bad '.AI_KEY, 'details' => [['reason' => 'API_KEY_INVALID']]]]],
    ]);

    it('checks an OpenRouter key apart from the public list of models', function () {
        Http::fake(['openrouter.ai/api/v1/key' => Http::response([], 401), 'openrouter.ai/api/v1/models' => Http::response(['data' => []])]);

        $this->post('/settings/assistant/providers', ['kind' => 'openrouter', 'name' => 'x', 'key' => AI_KEY])->assertSessionHasErrors('key');
    });

    it('lists only models that can be used, with clean names', function (string $kind, array $answer, array $expected) {
        Http::fake(['*/key' => Http::response(['data' => []]), '*' => Http::response($answer)]);

        $this->post('/settings/assistant/providers', ['kind' => $kind, 'name' => 'x', 'key' => AI_KEY])->assertSessionHasNoErrors();

        expect(array_column(AiProvider::query()->sole()->models, 'label', 'id'))->toBe($expected);
    })->with([
        'openai' => ['openai', ['data' => [['id' => 'gpt-9'], ['id' => 'text-embedding-9'], ['id' => 'whisper-9'], ['id' => '<script>']]], ['gpt-9' => 'gpt-9']],
        'gemini' => ['gemini', ['models' => [
            ['name' => 'models/gemini-9', 'displayName' => "Gemini\n9", 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/other', 'displayName' => 'Other', 'supportedGenerationMethods' => ['embedContent']],
        ]], ['gemini-9' => 'Gemini 9']],
        'openrouter' => ['openrouter', ['data' => [
            ['id' => 'a/tools', 'name' => 'With tools', 'supported_parameters' => ['tools']],
            ['id' => 'a/tools:batch', 'name' => 'Batch', 'supported_parameters' => ['tools']],
            ['id' => 'a/none', 'name' => 'Without', 'supported_parameters' => []],
        ]], ['a/tools' => 'With tools']],
    ]);

    it('can be an address of your own, without a list of models or a key', function () {
        Http::fake(['ai.example.com/*' => Http::response('no', 404)]);

        $this->post('/settings/assistant/providers', ['kind' => 'compatible', 'name' => 'Mine', 'url' => 'https://ai.example.com/v1/'])->assertSessionHasNoErrors();

        $provider = AiProvider::query()->sole();
        expect($provider->url)->toBe('https://ai.example.com/v1')->and($provider->models)->toBe([]);
        Http::assertSent(fn (HttpRequest $r) => ! $r->hasHeader('Authorization'));
    });

    it('refuses an address that is not https or is this server', function (string $url) {
        $this->post('/settings/assistant/providers', ['kind' => 'compatible', 'name' => 'x', 'url' => $url, 'key' => AI_KEY])->assertSessionHasErrors();

        Http::assertNothingSent();
        expect(AiProvider::query()->count())->toBe(0);
    })->with(['http://ai.example.com/v1', 'https://localhost/v1', 'https://127.0.0.1/v1', 'https://169.254.169.254/latest', 'https://ai.example.com/v1?x=1', 'https://sneaky.example.com/v1']);

    it('does not follow a redirect with the key', function () {
        Http::fake(['ai.example.com/*' => Http::response('', 302, ['Location' => 'https://other.example.com/v1/models'])]);

        $this->post('/settings/assistant/providers', ['kind' => 'compatible', 'name' => 'x', 'url' => 'https://ai.example.com/v1', 'key' => AI_KEY])->assertSessionHasErrors('key');

        Http::assertSentCount(1);
    });

    it('refuses a key that could break out of its header', function () {
        $this->post('/settings/assistant/providers', ['kind' => 'anthropic', 'name' => 'x', 'key' => "abc\r\nX-Other: 1"])->assertSessionHasErrors('key');

        Http::assertNothingSent();
    });

    it('never sends the saved key to a new address', function () {
        Http::fake();
        $provider = aiProvider(['kind' => 'compatible', 'url' => 'https://ai.example.com/v1']);

        $this->put("/settings/assistant/providers/{$provider->id}", ['name' => 'x', 'url' => 'https://other.example.com/v1'])->assertSessionHasErrors('key');

        Http::assertNothingSent();
        expect($provider->fresh()->url)->toBe('https://ai.example.com/v1');
    });

    it('keeps its key when only the name changes', function () {
        $provider = aiProvider();

        $this->put("/settings/assistant/providers/{$provider->id}", ['name' => 'Renamed', 'key' => ''])->assertSessionHasNoErrors();

        expect($provider->fresh()->name)->toBe('Renamed')->and($provider->fresh()->secret())->toBe(AI_KEY);
        Http::assertNothingSent();
    });

    it('says so when the saved key cannot be read any more', function () {
        $provider = aiProvider();
        DB::table('ai_providers')->update(['key' => 'not-encrypted-with-this-key']);

        $this->get('/settings/assistant')->assertInertia(fn (Assert $p) => $p->where('providers.0.key_readable', false));
        $this->post("/settings/assistant/providers/{$provider->id}/refresh")->assertSessionHasErrors('assistant');
        Http::assertNothingSent();
    });

    it('is removed with its key', function () {
        $provider = aiProvider();

        $this->delete("/settings/assistant/providers/{$provider->id}")->assertSessionHasNoErrors();

        expect(AiProvider::query()->count())->toBe(0)->and(AuditLog::query()->where('action', 'ai.provider_removed')->exists())->toBeTrue();
    });
});

describe('the settings', function () {
    $input = ['enabled' => true, 'default_model' => null, 'panel_tokens' => 200000, 'person_tokens' => null, 'keep_days' => 7];

    it('is off until someone switches it on, which needs a model', function () use ($input) {
        expect(app(AiSettings::class)->available())->toBeFalse();
        $this->put('/settings/assistant', $input)->assertSessionHasErrors('enabled');

        aiProvider();
        $this->put('/settings/assistant', $input)->assertSessionHasNoErrors();

        expect(app(AiSettings::class)->available())->toBeTrue()
            ->and(app(AiSettings::class)->toArray())->toMatchArray(['panel_tokens' => 200000, 'person_tokens' => null, 'keep_days' => 7]);
    });

    it('offers the chosen models and falls back when the default is gone', function () use ($input) {
        $provider = aiProvider(['offered' => ['model-a', 'model-b']]);
        $this->put('/settings/assistant', [...$input, 'default_model' => "{$provider->id}:model-b"])->assertSessionHasNoErrors();
        expect(app(AiSettings::class)->toArray()['default_model'])->toBe("{$provider->id}:model-b");

        $this->put("/settings/assistant/providers/{$provider->id}/models", ['offered' => ['model-a', 'typed-by-hand']])->assertSessionHasNoErrors();

        expect(app(AiSettings::class)->toArray()['default_model'])->toBe("{$provider->id}:model-a")
            ->and(array_column(app(AiSettings::class)->models(), 'label'))->toBe(['Model A', 'typed-by-hand']);

        $this->put("/settings/assistant/providers/{$provider->id}/models", ['offered' => []])->assertSessionHasNoErrors();
        expect(app(AiSettings::class)->available())->toBeFalse();
    });

    it('refuses a default nobody offers and names that are not models', function () use ($input) {
        $provider = aiProvider();

        $this->put('/settings/assistant', [...$input, 'default_model' => "{$provider->id}:model-b"])->assertSessionHasErrors('default_model');
        $this->put("/settings/assistant/providers/{$provider->id}/models", ['offered' => ['<img src=x>']])->assertSessionHasErrors('offered.0');
    });
});
