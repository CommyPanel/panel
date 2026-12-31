<?php

namespace App\Ai\Guide;

use App\Auth\Permissions;

/**
 * Everything the assistant can point to. The model picks a name from this list and can give no
 * address and no selector of its own. An element is found by its `data-guide`, and a test holds
 * the two together.
 *
 * Not on the list: buttons that delete something, reveal a secret or open the server to others.
 * The assistant can go to the page and explain, and the person finds the button.
 */
final class Targets
{
    /** The title of a page. */
    public const PAGE = 'page';

    /** @return array<string, Target> */
    public static function all(): array
    {
        $app = [Permissions::APPS_VIEW];
        $https = [Permissions::DOMAINS_VIEW, Permissions::DOMAINS_SETTINGS];

        return [
            'dashboard' => new Target('/dashboard', [], 'the dashboard', self::PAGE),

            'apps' => new Target('/apps', $app, 'the list of apps', self::PAGE),
            'apps.create' => new Target('/apps', [...$app, Permissions::APPS_CREATE], 'button to add a new app'),
            'app' => new Target('/apps/{app}', $app, 'the page of an app', self::PAGE),
            'app.deploy' => new Target('/apps/{app}', [...$app, Permissions::APPS_DEPLOY], 'button that builds and deploys'),
            'app.power' => new Target('/apps/{app}', [...$app, Permissions::APPS_CONTROL], 'start, stop or restart the container'),
            'app.apply_changes' => new Target('/apps/{app}', [...$app, Permissions::APPS_DEPLOY], 'button that brings changed variables, volumes and links to the running app without a build'),
            'app.deployments' => new Target('/apps/{app}?tab=deployments', $app, 'list of deployments, with Roll back'),
            'app.deployment_log' => new Target('/apps/{app}/deployments/{deployment}', $app, 'build and start log of one deployment, the newest unless a number is given'),
            'app.usage' => new Target('/apps/{app}?tab=usage', $app, 'CPU, memory and traffic'),
            'app.logs' => new Target('/apps/{app}?tab=logs', [...$app, Permissions::APPS_LOGS], 'what the running app prints'),
            'app.terminal' => new Target('/apps/{app}?tab=terminal', [...$app, Permissions::APPS_TERMINAL], 'shell in the container'),
            'app.domains.add' => new Target('/apps/{app}?tab=domains', [...$app, Permissions::DOMAINS_MANAGE], 'form that adds a domain to the app'),
            'app.certificate' => new Target('/apps/{app}?tab=domains', $app, 'HTTPS certificate of the app'),
            'app.nginx' => new Target('/apps/{app}?tab=nginx', [...$app, Permissions::APPS_NGINX], 'custom nginx directives'),
            'app.links.database' => new Target('/apps/{app}?tab=links', [...$app, Permissions::APPS_LINKS], 'button that links a database to the app'),
            'app.links.app' => new Target('/apps/{app}?tab=links', [...$app, Permissions::APPS_LINKS], 'button that links another app'),
            'app.env.add' => new Target('/apps/{app}?tab=environment', [...$app, Permissions::ENV_MANAGE], 'add or change an environment variable'),
            'app.env.import' => new Target('/apps/{app}?tab=environment', [...$app, Permissions::ENV_MANAGE], 'paste a whole .env file (not for Laravel apps, where app.env.add is the .env file)'),
            'app.volumes.add' => new Target('/apps/{app}?tab=volumes', [...$app, Permissions::APPS_VOLUMES, Permissions::APPS_UPDATE], 'button that adds a persistent volume'),
            'app.volumes.backups' => new Target('/apps/{app}?tab=volumes', [...$app, Permissions::APPS_VOLUMES], 'backups of the volumes'),
            'app.services' => new Target('/apps/{app}?tab=services', [...$app, Permissions::APPS_UPDATE], 'scheduler and queue workers of a Laravel app'),
            'app.script' => new Target('/apps/{app}?tab=script', [...$app, Permissions::APPS_UPDATE], 'script that runs before a release goes live'),
            'app.safe_deploys' => new Target('/apps/{app}?tab=safe', $app, 'watching new releases, automatic rollback, gradual rollout'),
            'app.source' => new Target('/apps/{app}?tab=settings', [...$app, Permissions::APPS_UPDATE], 'repository and branch, or the uploaded files'),
            'app.runtime' => new Target('/apps/{app}?tab=settings', [...$app, Permissions::APPS_UPDATE], 'port, health check, release command, memory and CPU limits'),
            'app.deploy_on_push' => new Target('/apps/{app}?tab=settings', [...$app, Permissions::APPS_UPDATE], 'deploy when the branch is pushed'),
            'app.alerts' => new Target('/apps/{app}?tab=settings', [...$app, Permissions::APPS_UPDATE], 'alerts about this app on or off'),

            'databases' => new Target('/databases', [Permissions::DATABASES_VIEW], 'the list of all database servers. For anything about one server use a place that begins with "database"', self::PAGE),
            'databases.add_server' => new Target('/databases', [Permissions::DATABASES_VIEW, Permissions::DATABASES_MANAGE], 'button that adds a MariaDB, MySQL or PostgreSQL server'),
            'database' => new Target('/databases/{server}', [Permissions::DATABASES_VIEW], 'the page of a database server', self::PAGE),
            'database.add' => new Target('/databases/{server}', [Permissions::DATABASES_VIEW, Permissions::DATABASES_MANAGE], 'button that creates a database on a server'),
            'database.list' => new Target('/databases/{server}', [Permissions::DATABASES_VIEW], 'databases on a server, with their backup and connection buttons'),
            'database.remote' => new Target('/databases/{server}', [Permissions::DATABASES_VIEW], 'remote access of a server: whether it is open to the internet, until when and for whom, with the button to close or change it'),
            'database.backups' => new Target('/databases/{server}', [Permissions::DATABASES_VIEW], 'backups of the databases on a server, with Restore'),

            'domains' => new Target('/domains', [Permissions::DOMAINS_VIEW], 'the list of domains', self::PAGE),
            'domain.dns' => new Target('/domains/{domain}', [Permissions::DOMAINS_VIEW], 'the DNS records a domain needs and what was found'),
            'domains.https' => new Target('/domains?tab=https', $https, "Let's Encrypt terms, automatic HTTPS"),
            'domains.panel' => new Target('/domains?tab=https', $https, 'the domain of the panel itself'),
            'domains.cloudflare' => new Target('/domains?tab=https', $https, 'Cloudflare token for wildcard certificates'),
            'domains.server_address' => new Target('/domains?tab=server', $https, 'public addresses of the server that domains must point to'),

            'server' => new Target('/server', [Permissions::SERVER_VIEW], 'the server: memory, services', self::PAGE),
            'server.disk' => new Target('/server', [Permissions::SERVER_VIEW], 'what uses the disk'),
            'server.docker' => new Target('/server/docker', [Permissions::SERVER_VIEW], 'containers, networks and images', self::PAGE),
            'server.nginx' => new Target('/server/nginx', [Permissions::SERVER_VIEW], 'nginx: test, reload, sites', self::PAGE),
            'server.panel_access' => new Target('/server/nginx', [Permissions::SERVER_VIEW, Permissions::SERVER_MANAGE], 'password or allowed addresses in front of the panel'),
            'server.updates' => new Target('/server/updates', [Permissions::SERVER_VIEW], 'updates for nginx, PHP and Docker'),

            'backups' => new Target('/settings/backups', [Permissions::BACKUPS_VIEW], 'backups of the panel', self::PAGE),
            'backups.create' => new Target('/settings/backups', [Permissions::BACKUPS_VIEW, Permissions::BACKUPS_MANAGE], 'button that backs the panel up now'),
            'backups.remote' => new Target('/settings/backups', [Permissions::BACKUPS_VIEW, Permissions::BACKUPS_MANAGE], 'copies of backups to S3 storage'),
            'github' => new Target('/settings/github', [Permissions::GITHUB_MANAGE], 'connecting GitHub', self::PAGE),
            'notifications.add' => new Target('/settings/notifications', [Permissions::NOTIFICATIONS_MANAGE], 'button that adds a place for alerts (Slack, Discord, Telegram and others)'),
            'tokens' => new Target('/settings/tokens', [Permissions::TOKENS_MANAGE], 'API tokens', self::PAGE),
            'audit_log' => new Target('/settings/audit-log', [Permissions::AUDIT_VIEW], 'who did what', self::PAGE),
            'updates' => new Target('/settings/updates', [Permissions::SERVER_VIEW], 'version of CommyPanel and how to upgrade', self::PAGE),
            'assistant.providers' => new Target('/settings/assistant', [Permissions::AI_MANAGE], 'AI providers and keys of this assistant'),
            'assistant.limits' => new Target('/settings/assistant', [Permissions::AI_MANAGE], 'token limits and use of this assistant'),

            'users' => new Target('/users', [Permissions::USERS_VIEW], 'the people who can sign in', self::PAGE),
            'users.create' => new Target('/users', [Permissions::USERS_VIEW, Permissions::USERS_CREATE], 'button that adds a person'),
            'roles' => new Target('/roles', [Permissions::ROLES_VIEW], 'roles and their permissions', self::PAGE),
            'roles.create' => new Target('/roles', [Permissions::ROLES_VIEW, Permissions::ROLES_MANAGE], 'button that adds a role'),

            'account.password' => new Target('/settings/security', [], "the person's own password"),
            'account.two_factor' => new Target('/settings/security', [], "the person's own two-factor authentication"),
            'account.sessions' => new Target('/settings/security', [], 'where the person is signed in'),
            'account.language' => new Target('/settings/appearance', [], 'language of the panel'),
            'account.theme' => new Target('/settings/appearance', [], 'light and dark'),
        ];
    }

    /** What people see it called: the words on the button or the card, in their language. */
    public static function label(string $name): string
    {
        return match ($name) {
            'dashboard' => __('Dashboard'),
            'apps' => __('Apps'),
            'apps.create' => __('New app'),
            'app.deploy' => __('Deploy'),
            'app.power' => __('Container'),
            'app.apply_changes' => __('Apply changes'),
            'app.deployments' => __('Deployments'),
            'app.deployment_log' => __('Log'),
            'app.usage' => __('Usage'),
            'app.logs' => __('Logs'),
            'app.terminal' => __('Terminal'),
            'app.domains.add' => __('Add a domain'),
            'app.certificate' => __('HTTPS certificate'),
            'app.nginx' => __('Custom nginx directives'),
            'app.links.database' => __('Link a database'),
            'app.links.app' => __('Link an app'),
            'app.env.add' => __('Environment variables'),
            'app.env.import' => __('Paste a .env file'),
            'app.volumes.add' => __('Add volume'),
            'app.volumes.backups', 'database.backups', 'backups' => __('Backups'),
            'app.services' => __('Services'),
            'app.script' => __('Deployment script'),
            'app.safe_deploys' => __('Safe deployments'),
            'app.source' => __('Source'),
            'app.runtime' => __('Runtime'),
            'app.deploy_on_push' => __('Deploy on push'),
            'app.alerts' => __('Alerts'),
            'databases', 'database.list' => __('Databases'),
            'databases.add_server' => __('Add server'),
            'database.add' => __('Add database'),
            'database.remote' => __('Remote access'),
            'domains' => __('Domains'),
            'domain.dns' => __('DNS'),
            'domains.https' => __('Automatic HTTPS'),
            'domains.panel' => __('Panel domain'),
            'domains.cloudflare' => __('Wildcard certificates'),
            'domains.server_address' => __('Server address'),
            'server' => __('Server'),
            'server.disk' => __('Disk'),
            'server.docker' => 'Docker',
            'server.nginx' => 'nginx',
            'server.panel_access' => __('Allowed addresses'),
            'server.updates' => __('Updates for nginx, PHP and Docker'),
            'backups.create' => __('Back up now'),
            'backups.remote' => __('Copy to another place (S3)'),
            'github' => 'GitHub',
            'notifications.add' => __('Add a target'),
            'tokens' => __('API tokens'),
            'audit_log' => __('Audit log'),
            'updates' => __('Updates'),
            'assistant.providers' => __('Providers'),
            'assistant.limits' => __('Use and limits'),
            'users' => __('Users'),
            'users.create' => __('New user'),
            'roles' => __('Roles'),
            'roles.create' => __('New role'),
            'account.password' => __('Password'),
            'account.two_factor' => __('Two-factor authentication'),
            'account.sessions' => __('Active sessions'),
            'account.language' => __('Language'),
            'account.theme' => __('Theme'),
            default => '',
        };
    }
}
