<?php

use App\Auth\Permissions;
use App\Http\Controllers\AiSettingsController;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AppAlertsController;
use App\Http\Controllers\AppAutoDeployController;
use App\Http\Controllers\AppContainerController;
use App\Http\Controllers\AppController;
use App\Http\Controllers\AppCredentialsController;
use App\Http\Controllers\AppDomainController;
use App\Http\Controllers\AppLinkController;
use App\Http\Controllers\AppLockController;
use App\Http\Controllers\AppLogController;
use App\Http\Controllers\AppNginxController;
use App\Http\Controllers\AppProcessController;
use App\Http\Controllers\AppSafeDeployController;
use App\Http\Controllers\AppScriptController;
use App\Http\Controllers\AppSetupController;
use App\Http\Controllers\AppSourceController;
use App\Http\Controllers\AppStateController;
use App\Http\Controllers\AppTerminalController;
use App\Http\Controllers\AppTrafficController;
use App\Http\Controllers\AppUsageController;
use App\Http\Controllers\AppVolumeBackupController;
use App\Http\Controllers\AppVolumeController;
use App\Http\Controllers\AppVolumeFilesController;
use App\Http\Controllers\AppWebhookController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuditExportController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BackupRemoteController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\CloudflareController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseBackupController;
use App\Http\Controllers\DatabaseRemoteController;
use App\Http\Controllers\DatabaseServerController;
use App\Http\Controllers\DatabaseToolController;
use App\Http\Controllers\DeployKeyController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\EncryptionKeyController;
use App\Http\Controllers\EnvTextController;
use App\Http\Controllers\EnvVarController;
use App\Http\Controllers\FallbackController;
use App\Http\Controllers\GitHubController;
use App\Http\Controllers\GitTokenController;
use App\Http\Controllers\HttpsController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\ManagedDatabaseController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OwnSessionController;
use App\Http\Controllers\PanelAccessController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\RolloutController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\ServerAddressController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerDockerController;
use App\Http\Controllers\ServerNginxController;
use App\Http\Controllers\ServerUpdatesController;
use App\Http\Controllers\ServerUsageController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\SetupDatabaseController;
use App\Http\Controllers\SetupRedisController;
use App\Http\Controllers\UpdateController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserSessionController;
use App\Http\Controllers\WelcomeController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['guest', 'throttle:10,1'])->group(function () {
    Route::get('/setup/{token}', [SetupController::class, 'show'])->name('setup');
    Route::post('/setup/{token}', [SetupController::class, 'store'])->name('setup.store');
});

Route::middleware('auth')->group(function () {
    // Any signed-in user: their own dashboard and account settings.
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::inertia('/settings/appearance', 'settings/appearance')->name('settings.appearance');
    Route::put('/settings/language', [LanguageController::class, 'update'])->name('settings.language');
    Route::get('/settings/security', SecurityController::class)
        ->middleware('password.confirm')
        ->name('settings.security');
    Route::delete('/settings/sessions/{handle}', [OwnSessionController::class, 'destroy'])
        ->where('handle', '[a-f0-9]{32}')->name('settings.sessions.destroy');
    Route::delete('/settings/sessions', [OwnSessionController::class, 'destroyOthers'])->name('settings.sessions.destroy-others');

    // The encryption key: a password-confirmed page, audited on every visit as a high-risk action.
    Route::get('/settings/encryption-key', EncryptionKeyController::class)
        ->middleware(['can:'.Permissions::SERVER_KEY, 'password.confirm'])
        ->name('settings.encryption-key');

    // A person's own API tokens: they carry only what that person may do (see App\Api\TokenAccess).
    Route::middleware('can:'.Permissions::TOKENS_MANAGE)->group(function () {
        Route::get('/settings/tokens', [ApiTokenController::class, 'index'])->name('settings.tokens');
        Route::get('/settings/tokens/create', [ApiTokenController::class, 'create'])->name('settings.tokens.create');
        Route::post('/settings/tokens', [ApiTokenController::class, 'store'])->middleware('password.confirm')->name('settings.tokens.store');
        Route::delete('/settings/tokens/{token}', [ApiTokenController::class, 'destroy'])->whereNumber('token')->middleware('password.confirm')->name('settings.tokens.destroy');
    });

    // Everything below is guarded by a permission (see App\Auth\Permissions).
    // `create` must be registered before `show`, or /apps/create would match /apps/{app}.
    Route::resource('apps', AppController::class)->parameters(['apps' => 'app:slug'])
        ->only(['create', 'store'])->middleware('can:'.Permissions::APPS_CREATE);
    Route::resource('apps', AppController::class)->parameters(['apps' => 'app:slug'])
        ->only(['index', 'show'])->middleware('can:'.Permissions::APPS_VIEW);
    Route::resource('apps', AppController::class)->parameters(['apps' => 'app:slug'])
        ->only(['update'])->middleware('can:'.Permissions::APPS_UPDATE);
    Route::resource('apps', AppController::class)->parameters(['apps' => 'app:slug'])
        ->only(['destroy'])->middleware('can:'.Permissions::APPS_DELETE);

    Route::scopeBindings()->prefix('apps/{app:slug}')->name('apps.')->group(function () {
        Route::middleware('can:'.Permissions::APPS_CREATE)->group(function () {
            Route::get('setup', [AppSetupController::class, 'show'])->name('setup');
            Route::post('setup/check', [AppSetupController::class, 'check'])->name('setup.check');
            Route::post('setup/upload', [AppSetupController::class, 'upload'])->name('setup.upload');
            Route::post('setup/continue', [AppSetupController::class, 'continue'])->name('setup.continue');
            Route::post('setup/back', [AppSetupController::class, 'back'])->name('setup.back');
            Route::post('setup/settings', [AppSetupController::class, 'settings'])->name('setup.settings');
            Route::get('setup/database', [SetupDatabaseController::class, 'show'])->name('setup.database.show');
            Route::put('setup/database', [SetupDatabaseController::class, 'update'])->name('setup.database.update');
            Route::put('setup/redis', [SetupRedisController::class, 'update'])->name('setup.redis.update');
            Route::post('setup/database/continue', [AppSetupController::class, 'databaseContinue'])->name('setup.database.continue');
            Route::post('setup/services/continue', [AppSetupController::class, 'servicesContinue'])->name('setup.services.continue');
            Route::post('setup/volumes/continue', [AppSetupController::class, 'volumesContinue'])->name('setup.volumes.continue');
            Route::post('setup/domain/continue', [AppSetupController::class, 'domainContinue'])->name('setup.domain.continue');
            Route::post('setup/finish', [AppSetupController::class, 'finish'])->name('setup.finish');
            Route::delete('setup', [AppSetupController::class, 'cancel'])->name('setup.cancel');
        });

        Route::get('containers', [AppContainerController::class, 'show'])
            ->middleware('can:'.Permissions::APPS_VIEW)->name('containers');

        Route::get('usage', [AppUsageController::class, 'show'])
            ->middleware('can:'.Permissions::APPS_VIEW)->name('usage');

        Route::get('traffic', [AppTrafficController::class, 'show'])
            ->middleware('can:'.Permissions::APPS_VIEW)->name('traffic');

        Route::get('deployments/{deployment:number}', [DeploymentController::class, 'show'])
            ->middleware('can:'.Permissions::APPS_VIEW)->name('deployments.show');

        Route::middleware('can:'.Permissions::APPS_DEPLOY)->group(function () {
            Route::post('deployments', [DeploymentController::class, 'store'])->name('deployments.store');
            Route::post('apply', [DeploymentController::class, 'apply'])->name('apply');
            Route::post('deployments/{deployment:number}/retry', [DeploymentController::class, 'retry'])->name('deployments.retry');
            Route::post('deployments/{deployment:number}/end-watch', [DeploymentController::class, 'endWatch'])->name('deployments.end-watch');
            Route::post('rollout/advance', [RolloutController::class, 'advance'])->name('rollout.advance');
            Route::post('rollout/promote', [RolloutController::class, 'promote'])->name('rollout.promote');
            Route::post('rollout/abort', [RolloutController::class, 'abort'])->name('rollout.abort');
            Route::post('deployments/{deployment:number}/rollback', [DeploymentController::class, 'rollback'])->name('deployments.rollback');
        });

        // The generated password or key of a quick-install app: its own permission and a recent password.
        Route::get('credentials', AppCredentialsController::class)
            ->middleware(['can:'.Permissions::APPS_CREDENTIALS, 'password.confirm'])->name('credentials');

        Route::middleware('can:'.Permissions::ENV_MANAGE)->group(function () {
            Route::post('env', [EnvVarController::class, 'store'])->name('env.store');
            Route::delete('env/{key}', [EnvVarController::class, 'destroy'])->where('key', '[A-Za-z_][A-Za-z0-9_]*')->name('env.destroy');
            Route::post('env/import', [EnvVarController::class, 'import'])->name('env.import');
            Route::delete('env', [EnvVarController::class, 'clear'])->name('env.clear');
            // Laravel apps: the whole .env as text. Registered before env/{key}, which would match "text".
            Route::get('env/text', [EnvTextController::class, 'show'])->middleware('password.confirm')->name('env.text.show');
            Route::put('env/text', [EnvTextController::class, 'update'])->middleware('password.confirm')->name('env.text.update');
            Route::get('env/download', [EnvVarController::class, 'download'])->middleware('password.confirm')->name('env.download');
            Route::get('env/{key}/value', [EnvVarController::class, 'reveal'])->where('key', '[A-Za-z_][A-Za-z0-9_]*')->middleware('password.confirm')->name('env.reveal');
            Route::put('env/{key}', [EnvVarController::class, 'update'])->where('key', '[A-Za-z_][A-Za-z0-9_]*')->middleware('password.confirm')->name('env.update');
        });

        Route::middleware('can:'.Permissions::APPS_UPDATE)->group(function () {
            Route::post('deploy-key', [DeployKeyController::class, 'store'])->name('deploy-key.store');
            Route::post('git-token', [GitTokenController::class, 'store'])->name('git-token.store');
            Route::delete('git-token', [GitTokenController::class, 'destroy'])->name('git-token.destroy');
            Route::put('auto-deploy', [AppAutoDeployController::class, 'update'])->name('auto-deploy.update');
            Route::put('alerts', [AppAlertsController::class, 'update'])->name('alerts.update');
            Route::put('safe-deploys', [AppSafeDeployController::class, 'update'])->name('safe-deploys.update');
            Route::put('processes', [AppProcessController::class, 'update'])->name('processes.update');
            Route::put('script', [AppScriptController::class, 'update'])->name('script.update');
            Route::post('webhook', [AppWebhookController::class, 'store'])->name('webhook.store');
            Route::delete('webhook', [AppWebhookController::class, 'destroy'])->name('webhook.destroy');
            Route::post('source', [AppSourceController::class, 'upload'])->name('source.upload');
            Route::put('lock', [AppLockController::class, 'app'])->name('lock');
            Route::put('volumes/{volume}/lock', [AppLockController::class, 'volume'])->whereNumber('volume')->name('volumes.lock');
            Route::put('volumes/{volume}/nightly', [AppVolumeController::class, 'nightly'])->whereNumber('volume')->name('volumes.nightly');
            Route::post('volumes', [AppVolumeController::class, 'store'])->name('volumes.store');
            Route::delete('volumes/{volume}', [AppVolumeController::class, 'destroy'])->whereNumber('volume')->name('volumes.destroy');
            Route::delete('volumes/{name}/data', [AppVolumeFilesController::class, 'destroyData'])->where('name', '[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?')->middleware('password.confirm')->name('volumes.data.destroy');
        });

        Route::get('source/{file}', [AppSourceController::class, 'download'])->where('file', '[a-z0-9.-]+')->middleware(['can:'.Permissions::APPS_UPDATE, 'password.confirm'])->name('source.download');

        Route::get('links', [AppLinkController::class, 'index'])->middleware('can:'.Permissions::APPS_LINKS)->name('links.index');

        Route::middleware('can:'.Permissions::APPS_LINKS)->group(function () {
            Route::post('links/database', [AppLinkController::class, 'storeDatabase'])->name('links.database.store');
            Route::post('links/app', [AppLinkController::class, 'storeApp'])->name('links.app.store');
            Route::delete('links/database/{databaseLink}', [AppLinkController::class, 'destroyDatabase'])->whereNumber('databaseLink')->name('links.database.destroy');
            Route::delete('links/app/{appLink}', [AppLinkController::class, 'destroyApp'])->whereNumber('appLink')->name('links.app.destroy');
        });

        Route::middleware('can:'.Permissions::APPS_LOGS)->group(function () {
            Route::get('logs', [AppLogController::class, 'show'])->name('logs.show');
            Route::get('logs/download', [AppLogController::class, 'download'])->name('logs.download');
        });

        Route::middleware('can:'.Permissions::APPS_VOLUMES)->where(['name' => '[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?'])->group(function () {
            Route::get('volumes', [AppVolumeFilesController::class, 'index'])->name('volumes.index');
            Route::get('volumes/{name}', [AppVolumeFilesController::class, 'show'])->name('volumes.show');
            Route::get('volumes/{name}/file', [AppVolumeFilesController::class, 'file'])->name('volumes.file');
            Route::get('volumes/{name}/download', [AppVolumeFilesController::class, 'download'])->name('volumes.download');
            Route::get('volume-backups', [AppVolumeBackupController::class, 'index'])->name('volume-backups.index');
            Route::post('volumes/{name}/backup', [AppVolumeBackupController::class, 'store'])->name('volumes.backup');
            Route::get('volume-backups/{file}', [AppVolumeBackupController::class, 'download'])->where('file', '[a-z0-9_.-]+')->middleware('password.confirm')->name('volume-backups.download');
            Route::post('volume-backups/{file}/restore', [AppVolumeBackupController::class, 'restore'])->where('file', '[a-z0-9_.-]+')->middleware('password.confirm')->name('volume-backups.restore');
            Route::delete('volume-backups/{file}', [AppVolumeBackupController::class, 'destroy'])->where('file', '[a-z0-9_.-]+')->middleware('password.confirm')->name('volume-backups.destroy');
        });

        Route::post('terminal', [AppTerminalController::class, 'ticket'])
            ->middleware(['can:'.Permissions::APPS_TERMINAL, 'password.confirm', 'throttle:10,1'])->name('terminal');

        Route::middleware('can:'.Permissions::APPS_NGINX)->group(function () {
            Route::get('nginx', [AppNginxController::class, 'show'])->name('nginx.show');
            Route::put('nginx', [AppNginxController::class, 'update'])->middleware('password.confirm')->name('nginx.update');
        });

        Route::middleware('can:'.Permissions::APPS_CONTROL)->group(function () {
            Route::post('stop', [AppStateController::class, 'stop'])->name('stop');
            Route::post('start', [AppStateController::class, 'start'])->name('start');
            Route::post('restart', [AppStateController::class, 'restart'])->name('restart');
        });

        Route::middleware('can:'.Permissions::APPS_DEACTIVATE)->group(function () {
            Route::post('deactivate', [AppStateController::class, 'deactivate'])->name('deactivate');
            Route::post('activate', [AppStateController::class, 'activate'])->name('activate');
        });

        Route::middleware('can:'.Permissions::DOMAINS_MANAGE)->group(function () {
            Route::post('domains', [AppDomainController::class, 'store'])->name('domains.store');
            Route::post('certificate', [CertificateController::class, 'store'])->name('certificate.store');
            Route::post('certificate/dns', [CertificateController::class, 'refreshDns'])->name('certificate.dns.refresh');
        });
    });

    Route::prefix('databases')->name('databases.')->scopeBindings()->group(function () {
        Route::middleware('can:'.Permissions::DATABASES_VIEW)->group(function () {
            Route::get('/', [DatabaseServerController::class, 'index'])->name('index');
            Route::get('{server:slug}', [DatabaseServerController::class, 'show'])->name('show');
            Route::get('{server:slug}/databases/{database}/permissions', [ManagedDatabaseController::class, 'permissions'])->whereNumber('database')->name('databases.permissions');
        });

        Route::middleware('can:'.Permissions::DATABASES_MANAGE)->group(function () {
            Route::post('/', [DatabaseServerController::class, 'store'])->name('store');
            Route::post('{server:slug}/start', [DatabaseServerController::class, 'start'])->name('start');
            Route::post('{server:slug}/stop', [DatabaseServerController::class, 'stop'])->name('stop');
            Route::post('{server:slug}/restart', [DatabaseServerController::class, 'restart'])->name('restart');
            Route::post('{server:slug}/retry', [DatabaseServerController::class, 'retry'])->name('retry');
            Route::delete('{server:slug}', [DatabaseServerController::class, 'destroy'])->middleware('password.confirm')->name('destroy');
            Route::post('{server:slug}/databases', [ManagedDatabaseController::class, 'store'])->name('databases.store');
            Route::delete('{server:slug}/databases/{database}', [ManagedDatabaseController::class, 'destroy'])->whereNumber('database')->middleware('password.confirm')->name('databases.destroy');
            Route::post('{server:slug}/databases/{database}/backup', [DatabaseBackupController::class, 'store'])->whereNumber('database')->name('databases.backup');
            Route::get('{server:slug}/backups/{name}', [DatabaseBackupController::class, 'download'])->where('name', '[a-z0-9_.-]+')->middleware('password.confirm')->name('backups.download');
            Route::post('{server:slug}/backups/{name}/restore', [DatabaseBackupController::class, 'restore'])->where('name', '[a-z0-9_.-]+')->middleware('password.confirm')->name('backups.restore');
            Route::post('{server:slug}/backups/{name}/restore-over', [DatabaseBackupController::class, 'restoreOver'])->where('name', '[a-z0-9_.-]+')->middleware('password.confirm')->name('backups.restore-over');
            Route::delete('{server:slug}/backups/{name}', [DatabaseBackupController::class, 'destroy'])->where('name', '[a-z0-9_.-]+')->middleware('password.confirm')->name('backups.destroy');
            Route::put('{server:slug}/databases/{database}/privileges', [ManagedDatabaseController::class, 'privileges'])->whereNumber('database')->middleware('password.confirm')->name('databases.privileges');
            Route::post('{server:slug}/databases/{database}/password', [ManagedDatabaseController::class, 'password'])->whereNumber('database')->middleware('password.confirm')->name('databases.password');
        });

        // Reachable from the internet: its own permission, and a recent password for every change.
        Route::middleware(['can:'.Permissions::DATABASES_REMOTE, 'password.confirm'])->group(function () {
            Route::post('{server:slug}/remote', [DatabaseRemoteController::class, 'store'])->name('remote.store');
            Route::put('{server:slug}/remote', [DatabaseRemoteController::class, 'update'])->name('remote.update');
            Route::delete('{server:slug}/remote', [DatabaseRemoteController::class, 'destroy'])->name('remote.destroy');
            Route::get('{server:slug}/remote/ca', [DatabaseRemoteController::class, 'ca'])->name('remote.ca');
        });

        // phpMyAdmin and pgAdmin: a page that starts the tool and follows it, and the calls it makes.
        Route::middleware(['can:'.Permissions::DATABASES_TOOLS, 'password.confirm'])->where(['database' => '[0-9]+', 'session' => '[A-Za-z0-9_-]{16,64}'])->group(function () {
            Route::get('{server:slug}/databases/{database}/tool', [DatabaseToolController::class, 'show'])->name('databases.tool.show');
            Route::post('{server:slug}/databases/{database}/tool', [DatabaseToolController::class, 'start'])->middleware('throttle:10,1')->name('databases.tool.start');
            Route::get('{server:slug}/databases/{database}/tool/{session}', [DatabaseToolController::class, 'status'])->name('databases.tool.status');
            Route::post('{server:slug}/databases/{database}/tool/{session}/open', [DatabaseToolController::class, 'open'])->middleware('throttle:20,1')->name('databases.tool.open');
            Route::post('{server:slug}/databases/{database}/tool/{session}/stop', [DatabaseToolController::class, 'stop'])->name('databases.tool.stop');
        });

        Route::get('{server:slug}/databases/{database}/credentials', [ManagedDatabaseController::class, 'credentials'])
            ->whereNumber('database')->middleware(['can:'.Permissions::DATABASES_CREDENTIALS, 'password.confirm'])->name('databases.credentials');
    });

    Route::prefix('server')->name('server.')->group(function () {
        Route::middleware('can:'.Permissions::SERVER_VIEW)->group(function () {
            Route::get('/', [ServerController::class, 'index'])->name('index');
            Route::get('usage', [ServerUsageController::class, 'show'])->name('usage');
            Route::get('docker', [ServerDockerController::class, 'index'])->name('docker');
            Route::get('nginx', [ServerNginxController::class, 'index'])->name('nginx');
            Route::get('updates', [ServerUpdatesController::class, 'index'])->name('updates');
        });

        // Container logs can hold secrets, so reading them is a management action.
        Route::middleware('can:'.Permissions::SERVER_MANAGE)->group(function () {
            Route::get('docker/containers/{name}/logs', [ServerDockerController::class, 'logs'])
                ->where('name', '[a-z0-9][a-z0-9-]*')->name('docker.logs');
            Route::post('docker/prune', [ServerDockerController::class, 'prune'])->name('docker.prune');
            Route::post('docker/restart', [ServerDockerController::class, 'restart'])
                ->middleware('password.confirm')->name('docker.restart');
            Route::post('nginx/test', [ServerNginxController::class, 'test'])->name('nginx.test');
            Route::post('nginx/reload', [ServerNginxController::class, 'reload'])->name('nginx.reload');
            Route::put('nginx/login', [PanelAccessController::class, 'login'])->middleware('password.confirm')->name('nginx.login');
            Route::put('nginx/addresses', [PanelAccessController::class, 'addresses'])->middleware('password.confirm')->name('nginx.addresses');
            Route::post('updates/check', [ServerUpdatesController::class, 'check'])->middleware('throttle:6,1')->name('updates.check');
        });
    });

    Route::middleware('can:'.Permissions::DOMAINS_SETTINGS)->group(function () {
        Route::get('welcome', [WelcomeController::class, 'show'])->name('welcome');
        Route::post('welcome/terms', [WelcomeController::class, 'terms'])->name('welcome.terms');
        Route::post('welcome/domain', [WelcomeController::class, 'domain'])->name('welcome.domain');
        Route::post('welcome/domain/check', [WelcomeController::class, 'check'])->name('welcome.check');
        Route::post('welcome/domain/switch', [WelcomeController::class, 'switch'])->middleware('password.confirm')->name('welcome.switch');
        Route::delete('welcome/domain/next', [WelcomeController::class, 'cancel'])->name('welcome.cancel');
        Route::delete('welcome/domain', [WelcomeController::class, 'clear'])->middleware('password.confirm')->name('welcome.clear');
        Route::put('settings/https', [HttpsController::class, 'update'])->name('settings.https.update');
        Route::put('settings/cloudflare', [CloudflareController::class, 'update'])->middleware('password.confirm')->name('settings.cloudflare.update');
        Route::delete('settings/cloudflare', [CloudflareController::class, 'destroy'])->middleware('password.confirm')->name('settings.cloudflare.destroy');
        Route::put('settings/server-address', [ServerAddressController::class, 'update'])->name('settings.server-address.update');
        Route::post('settings/server-address/detect', [ServerAddressController::class, 'detect'])->name('settings.server-address.detect');
    });

    Route::middleware('can:'.Permissions::DOMAINS_VIEW)->group(function () {
        Route::get('domains', [DomainController::class, 'index'])->name('domains.index');
        Route::get('domains/{domain}', [DomainController::class, 'show'])->name('domains.show');
    });
    Route::middleware('can:'.Permissions::DOMAINS_MANAGE)->group(function () {
        Route::post('domains/{domain}/check', [DomainController::class, 'check'])->name('domains.check');
        Route::delete('domains/{domain}', [DomainController::class, 'destroy'])->name('domains.destroy');
    });

    // Anyone who can see the server sees whether it is up to date; checking by hand and
    // switching the automatic check on or off is server management.
    Route::get('/settings/backups', [BackupController::class, 'index'])
        ->middleware('can:'.Permissions::BACKUPS_VIEW)->name('settings.backups');
    Route::middleware('can:'.Permissions::BACKUPS_MANAGE)->group(function () {
        $name = '[a-z0-9.-]+';
        Route::post('/settings/backups', [BackupController::class, 'store'])->name('settings.backups.store');
        Route::put('/settings/backups/remote', [BackupRemoteController::class, 'update'])->middleware('password.confirm')->name('settings.backups.remote.update');
        Route::post('/settings/backups/remote/test', [BackupRemoteController::class, 'test'])->middleware('throttle:6,1')->name('settings.backups.remote.test');
        Route::delete('/settings/backups/remote', [BackupRemoteController::class, 'destroy'])->middleware('password.confirm')->name('settings.backups.remote.destroy');
        Route::get('/settings/backups/remote/files', [BackupRemoteController::class, 'files'])->middleware('throttle:12,1')->name('settings.backups.remote.files');
        Route::get('/settings/backups/remote/download', [BackupRemoteController::class, 'download'])->middleware('password.confirm')->name('settings.backups.remote.download');
        Route::get('/settings/backups/{name}', [BackupController::class, 'download'])->where('name', $name)->middleware('password.confirm')->name('settings.backups.download');
        Route::delete('/settings/backups/{name}', [BackupController::class, 'destroy'])->where('name', $name)->middleware('password.confirm')->name('settings.backups.destroy');
    });

    Route::middleware('can:'.Permissions::GITHUB_MANAGE)->group(function () {
        Route::get('/settings/github', [GitHubController::class, 'index'])->name('settings.github');
        Route::post('/settings/github/prepare', [GitHubController::class, 'prepare'])->middleware('password.confirm')->name('settings.github.prepare');
        Route::get('/settings/github/callback', [GitHubController::class, 'callback'])->middleware('throttle:10,1')->name('settings.github.callback');
        Route::get('/settings/github/installed', [GitHubController::class, 'installed'])->middleware('throttle:10,1')->name('settings.github.installed');
        Route::post('/settings/github/refresh', [GitHubController::class, 'refresh'])->middleware('throttle:10,1')->name('settings.github.refresh');
        Route::delete('/settings/github', [GitHubController::class, 'destroy'])->middleware('password.confirm')->name('settings.github.destroy');
    });

    Route::middleware('can:'.Permissions::AI_USE)->group(function () {
        Route::get('/assistant', [AssistantController::class, 'index'])->name('assistant.index');
        Route::post('/assistant/ask', [AssistantController::class, 'ask'])->middleware('throttle:20,1')->name('assistant.ask');
        Route::get('/assistant/conversations/{conversation}', [AssistantController::class, 'show'])->whereUlid('conversation')->name('assistant.conversations.show');
        Route::delete('/assistant/conversations/{conversation}', [AssistantController::class, 'destroy'])->whereUlid('conversation')->name('assistant.conversations.destroy');
    });

    Route::middleware('can:'.Permissions::AI_MANAGE)->group(function () {
        Route::get('/settings/assistant', [AiSettingsController::class, 'index'])->name('settings.assistant');
        Route::put('/settings/assistant', [AiSettingsController::class, 'update'])->middleware('password.confirm')->name('settings.assistant.update');
        Route::post('/settings/assistant/providers', [AiSettingsController::class, 'store'])->middleware(['password.confirm', 'throttle:10,1'])->name('settings.assistant.providers.store');
        Route::put('/settings/assistant/providers/{aiProvider}', [AiSettingsController::class, 'updateProvider'])->middleware(['password.confirm', 'throttle:10,1'])->whereNumber('aiProvider')->name('settings.assistant.providers.update');
        Route::post('/settings/assistant/providers/{aiProvider}/refresh', [AiSettingsController::class, 'refresh'])->middleware('throttle:10,1')->whereNumber('aiProvider')->name('settings.assistant.providers.refresh');
        Route::put('/settings/assistant/providers/{aiProvider}/models', [AiSettingsController::class, 'models'])->middleware('password.confirm')->whereNumber('aiProvider')->name('settings.assistant.providers.models');
        Route::delete('/settings/assistant/conversations', [AiSettingsController::class, 'destroyConversations'])->middleware('password.confirm')->name('settings.assistant.conversations.destroy');
        Route::delete('/settings/assistant/providers/{aiProvider}', [AiSettingsController::class, 'destroy'])->middleware('password.confirm')->whereNumber('aiProvider')->name('settings.assistant.providers.destroy');
    });

    Route::middleware('can:'.Permissions::NOTIFICATIONS_MANAGE)->group(function () {
        Route::get('/settings/notifications', [NotificationController::class, 'index'])->name('settings.notifications');
        Route::post('/settings/notifications', [NotificationController::class, 'store'])->middleware('password.confirm')->name('settings.notifications.store');
        Route::put('/settings/notifications/{alertTarget}', [NotificationController::class, 'update'])->middleware('password.confirm')->whereNumber('alertTarget')->name('settings.notifications.update');
        Route::put('/settings/notifications/{alertTarget}/toggle', [NotificationController::class, 'toggle'])->whereNumber('alertTarget')->name('settings.notifications.toggle');
        Route::post('/settings/notifications/{alertTarget}/test', [NotificationController::class, 'test'])->middleware('throttle:6,1')->whereNumber('alertTarget')->name('settings.notifications.test');
        Route::delete('/settings/notifications/{alertTarget}', [NotificationController::class, 'destroy'])->middleware('password.confirm')->whereNumber('alertTarget')->name('settings.notifications.destroy');
    });

    Route::get('/settings/updates', [UpdateController::class, 'show'])
        ->middleware('can:'.Permissions::SERVER_VIEW)->name('settings.updates');
    Route::middleware('can:'.Permissions::SERVER_MANAGE)->group(function () {
        Route::post('/settings/updates/check', [UpdateController::class, 'check'])->name('settings.updates.check');
        Route::put('/settings/updates', [UpdateController::class, 'update'])->name('settings.updates.update');
    });

    Route::get('/settings/audit-log', [AuditLogController::class, 'index'])
        ->middleware('can:'.Permissions::AUDIT_VIEW)->name('settings.audit-log');
    Route::get('/settings/audit-log/export', AuditExportController::class)
        ->middleware(['can:'.Permissions::AUDIT_EXPORT, 'password.confirm'])->name('settings.audit-log.export');

    Route::get('users', [UserController::class, 'index'])->middleware('can:'.Permissions::USERS_VIEW)->name('users.index');
    Route::middleware('can:'.Permissions::USERS_CREATE)->group(function () {
        Route::get('users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
    });
    Route::middleware('can:'.Permissions::USERS_UPDATE)->group(function () {
        Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
    });
    Route::get('users/{user}/sessions', [UserSessionController::class, 'index'])
        ->middleware('can:'.Permissions::SESSIONS_VIEW)->whereNumber('user')->name('users.sessions');
    Route::middleware(['can:'.Permissions::SESSIONS_REVOKE, 'password.confirm'])->group(function () {
        Route::delete('users/{user}/sessions/{handle}', [UserSessionController::class, 'destroy'])
            ->where('handle', '[a-f0-9]{32}')->whereNumber('user')->name('users.sessions.destroy');
        Route::delete('users/{user}/sessions', [UserSessionController::class, 'destroyAll'])
            ->whereNumber('user')->name('users.sessions.destroy-all');
    });
    Route::delete('users/{user}', [UserController::class, 'destroy'])->middleware('can:'.Permissions::USERS_DELETE)->name('users.destroy');

    Route::get('roles', [RoleController::class, 'index'])->middleware('can:'.Permissions::ROLES_VIEW)->name('roles.index');
    Route::middleware('can:'.Permissions::ROLES_MANAGE)->group(function () {
        Route::get('roles/create', [RoleController::class, 'create'])->name('roles.create');
        Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
        Route::get('roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit');
        Route::put('roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::delete('roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    });

    Route::get('permissions', [PermissionController::class, 'index'])->middleware('can:'.Permissions::PERMISSIONS_VIEW)->name('permissions.index');
});

// Anything that matches nothing: through the web group, so the 404 page has a session and the
// panel's look (a route-less 404 never runs the middleware that draws it).
// It only ever answers 404 or 405 and changes nothing, so it needs no CSRF check (without this a POST to
// a wrong address would be told its "page expired" instead of "not found").
Route::match(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], '{fallbackPlaceholder}', FallbackController::class)
    ->where('fallbackPlaceholder', '.*')->fallback()->withoutMiddleware(ValidateCsrfToken::class);
