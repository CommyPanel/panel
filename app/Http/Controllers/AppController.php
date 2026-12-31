<?php

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Auth\Permissions;
use App\Backups\SourceBackups;
use App\Databases\AppLinks;
use App\Databases\DatabaseException;
use App\Deploy\AppEnvironment;
use App\Deploy\DestroyApp;
use App\Deploy\LockedException;
use App\Deploy\Source\GitProvider;
use App\Dns\CloudflareSettings;
use App\Dns\FreeDomains;
use App\Dns\PanelDomain;
use App\Dns\ServerAddress;
use App\Enums\SetupStep;
use App\Enums\SourceType;
use App\FastApps\FastApps;
use App\FastApps\QuickInstall;
use App\GitHub\GitHubApp;
use App\GitHub\GitHubFailed;
use App\Http\Requests\StoreAppRequest;
use App\Http\Requests\UpdateAppRequest;
use App\Models\App;
use App\Models\DatabaseServer;
use App\Presenters\AppPresenter;
use App\Tls\HttpsSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AppController extends Controller
{
    public function index(): Response
    {
        $apps = App::query()->with(['activeDeployment', 'latestDeployment'])->orderBy('name')->get();

        return Inertia::render('apps/index', [
            'apps' => $apps->map(fn (App $app) => AppPresenter::summary($app))->values(),
        ]);
    }

    public function create(GitHubApp $github): Response
    {
        $repos = ['repositories' => [], 'error' => null];

        if ($github->installed()) {
            try {
                $repos['repositories'] = $github->repositories();
            } catch (GitHubFailed $e) {
                $repos['error'] = $e->getMessage();
            }
        }

        return Inertia::render('apps/create', [
            'github' => $github->installed() ? $repos : null,
            'fast_apps' => FastApps::catalog(),
        ]);
    }

    public function store(StoreAppRequest $request, AuditLogger $audit, QuickInstall $quick): RedirectResponse
    {
        $data = $request->validated();

        if ($data['source'] === SourceType::Template->value) {
            $template = FastApps::find($data['template']);
            abort_if($template === null, 422);

            try {
                $app = $quick->create($template, $data['name'], array_map('strval', $data['settings'] ?? []), isset($data['memory_limit_mb']) ? (int) $data['memory_limit_mb'] : null);
            } catch (DatabaseException $e) {
                return back()->withErrors(['settings' => $e->getMessage()]);
            }

            $audit->record('app.setup_started', null, ['app' => $app->slug, 'template' => $template->id()], $app);

            foreach ($app->databaseLinks()->with('database.server')->get() as $link) {
                $audit->record('app.database_linked', $request->user(), ['app' => $app->slug, 'database' => $link->database->name, 'server' => $link->database->server->slug, 'prefix' => $link->env_prefix], $app);
            }

            return redirect()->route('apps.setup', $app);
        }

        $github = $data['source'] === 'github';
        $git = $github || $data['source'] === SourceType::Git->value;

        $app = App::query()->create([
            'name' => $data['name'],
            'slug' => App::generateSlug($data['name']),
            'stack_hint' => $data['stack_hint'] ?? null,
            'source_type' => $git ? SourceType::Git : SourceType::Upload,
            'git_url' => $github ? "https://github.com/{$data['github_repo']}.git" : ($git ? $data['git_url'] : null),
            'github_repo' => $github ? $data['github_repo'] : null,
            'github_auto_deploy' => $github && (bool) ($data['github_auto_deploy'] ?? false),
            'git_branch' => $git ? $data['git_branch'] : 'main',
            'setup_step' => SetupStep::Source,
        ]);

        $audit->record('app.setup_started', null, ['app' => $app->slug], $app);

        return redirect()->route('apps.setup', $app);
    }

    public function show(Request $request, App $app, HttpsSettings $https, CloudflareSettings $cloudflare, ServerAddress $server, PanelDomain $panel, FreeDomains $free): Response|RedirectResponse
    {
        if ($app->setup_step !== null) {
            return redirect()->route('apps.setup', $app);
        }

        $app->load(['activeDeployment', 'latestDeployment', 'domains', 'certificate']);

        return Inertia::render('apps/show', [
            'app' => AppPresenter::settings($app),
            'deployments' => $app->deployments()->latest('number')->limit(15)->get()
                ->map(fn ($deployment) => AppPresenter::deployment($deployment, $app))->values(),
            'env_keys' => $app->envVars()->orderBy('key')->pluck('key')->values(),
            // Names (never values) the app's links provide, shown next to a Laravel app's .env text.
            'env_linked_keys' => AppEnvironment::usesText($app) ? array_keys(app(AppLinks::class)->environment($app)) : [],
            'https' => ['enabled' => $https->enabled(), 'staging' => $https->staging()],
            'cloudflare' => $cloudflare->configured(),
            'server' => $server->forPage(),
            'free_domains' => $free->names(),
            'webhook' => $this->webhook($request, $app, $panel),
            // Earlier uploads, for people who may replace the project.
            'uploads' => $app->source_type === SourceType::Upload && $request->user()?->can(Permissions::APPS_UPDATE)
                ? ['files' => app(SourceBackups::class)->all($app), 'keep' => (int) config('commypanel.backups.keep_sources')]
                : null,
        ]);
    }

    /**
     * The push webhook's address and, for people who may change the app, its secret.
     *
     * @return array<string, mixed>|null
     */
    private function webhook(Request $request, App $app, PanelDomain $panel): ?array
    {
        if ($app->source_type !== SourceType::Git) {
            return null;
        }

        // Read through the GitHub App: one switch, no address or secret to copy.
        if ($app->github_repo !== null) {
            return ['github' => true, 'enabled' => $app->github_auto_deploy, 'branch' => $app->git_branch, 'provider' => 'GitHub', 'settings_url' => null, 'steps' => []];
        }

        $provider = GitProvider::fromUrl((string) $app->git_url);
        $help = $provider->webhookInstructions((string) $app->git_url);
        $data = ['enabled' => $app->webhook_id !== null, 'provider' => $provider->label(), 'settings_url' => $help['url'], 'steps' => $help['steps']];

        if ($app->webhook_id === null) {
            return $data;
        }

        $public = $panel->name() !== null && $panel->certificateUsable();
        $base = $public ? 'https://'.$panel->name() : url('/');

        return [
            ...$data,
            'url' => rtrim($base, '/').'/webhooks/deploy/'.$app->webhook_id,
            'secret' => $request->user()?->can(Permissions::APPS_UPDATE) ? $app->webhook_secret : null,
            // Without the panel's own HTTPS domain the address may not be reachable from the Git host.
            'on_panel_domain' => $public,
        ];
    }

    public function update(UpdateAppRequest $request, App $app, AuditLogger $audit): RedirectResponse
    {
        $before = $app->strategy();
        $app->update($request->validated());
        $audit->record('app.updated', null, ['app' => $app->slug], $app);

        // A mode that decides whether a deploy takes the app down for a moment is worth its own entry.
        if ($app->refresh()->strategy() !== $before) {
            $audit->record('app.deploy_mode_changed', null, ['app' => $app->slug, 'from' => $before->value, 'to' => $app->strategy()->value], $app);
        }

        return back()->with('status', __('Settings saved. They apply from the next deployment.'));
    }

    public function destroy(Request $request, App $app, DestroyApp $destroy, AuditLogger $audit): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'in:'.$app->slug]], [
            'confirm.in' => 'Type the app name exactly to confirm.',
        ]);

        $slug = $app->slug;
        // Database servers made for this app are kept (see DestroyApp); the person is told.
        $kept = DatabaseServer::query()->where('dedicated_app_id', $app->id)->orderBy('name')->pluck('name')->all();

        try {
            $problems = $destroy($app);
        } catch (LockedException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()]);
        }

        $audit->record('app.deleted', null, ['app' => $slug, 'cleanup_problems' => $problems]);

        $redirect = redirect()->route('apps.index')->with('status', $kept === []
            ? __('App :slug deleted.', ['slug' => $slug])
            : __('App :slug deleted. Its database server (:servers) was kept, with all its data, and is now an ordinary server under Databases.', ['slug' => $slug, 'servers' => implode(', ', $kept)]));

        return $problems === []
            ? $redirect
            : $redirect->with('warning', __('Some resources could not be removed: :problems', ['problems' => implode('; ', $problems)]));
    }
}
