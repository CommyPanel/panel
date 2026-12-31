<?php

namespace App\Auth;

/**
 * Every permission the panel knows, with the words shown on the Permissions
 * page. Routes are protected with `can:<name>` middleware; the list is synced
 * into the database by SyncRolesAndPermissions, so adding one here is enough.
 */
final class Permissions
{
    public const APPS_VIEW = 'apps.view';

    public const APPS_CREATE = 'apps.create';

    public const APPS_UPDATE = 'apps.update';

    public const APPS_DEPLOY = 'apps.deploy';

    public const APPS_CONTROL = 'apps.control';

    public const APPS_NGINX = 'apps.nginx';

    public const APPS_LOGS = 'apps.logs';

    public const APPS_VOLUMES = 'apps.volumes';

    public const APPS_SOURCE = 'apps.source';

    public const APPS_TERMINAL = 'apps.terminal';

    public const APPS_DEACTIVATE = 'apps.deactivate';

    public const APPS_DELETE = 'apps.delete';

    public const ENV_MANAGE = 'env.manage';

    public const APPS_CREDENTIALS = 'apps.credentials';

    public const DOMAINS_VIEW = 'domains.view';

    public const DOMAINS_MANAGE = 'domains.manage';

    public const DOMAINS_SETTINGS = 'domains.settings';

    public const DATABASES_VIEW = 'databases.view';

    public const DATABASES_MANAGE = 'databases.manage';

    public const DATABASES_CREDENTIALS = 'databases.credentials';

    public const DATABASES_TOOLS = 'databases.tools';

    public const DATABASES_REMOTE = 'databases.remote';

    public const APPS_LINKS = 'apps.links';

    public const BACKUPS_VIEW = 'backups.view';

    public const BACKUPS_MANAGE = 'backups.manage';

    public const TOKENS_MANAGE = 'tokens.manage';

    public const GITHUB_MANAGE = 'github.manage';

    public const NOTIFICATIONS_MANAGE = 'notifications.manage';

    public const AI_USE = 'ai.use';

    public const AI_MANAGE = 'ai.manage';

    public const SERVER_VIEW = 'server.view';

    public const SERVER_MANAGE = 'server.manage';

    public const SERVER_KEY = 'server.key';

    public const USERS_VIEW = 'users.view';

    public const USERS_CREATE = 'users.create';

    public const USERS_UPDATE = 'users.update';

    public const USERS_DELETE = 'users.delete';

    public const ROLES_VIEW = 'roles.view';

    public const ROLES_MANAGE = 'roles.manage';

    public const PERMISSIONS_VIEW = 'permissions.view';

    public const AUDIT_VIEW = 'audit.view';

    public const AUDIT_EXPORT = 'audit.export';

    public const SESSIONS_VIEW = 'sessions.view';

    public const SESSIONS_REVOKE = 'sessions.revoke';

    /**
     * @return array<string, array{group: string, label: string, description: string}>
     */
    public static function definitions(): array
    {
        return [
            self::APPS_VIEW => ['group' => __('Apps'), 'label' => __('View apps'), 'description' => __('See the list of apps, their releases, logs, settings and domains. Environment variable values are never shown.')],
            self::APPS_CREATE => ['group' => __('Apps'), 'label' => __('Create apps'), 'description' => __('Create new apps with the setup wizard, including connecting a repository or uploading a project.')],
            self::APPS_UPDATE => ['group' => __('Apps'), 'label' => __('Change app settings'), 'description' => __('Change an app\'s name, source, port, health check and resource limits; generate its deploy key; upload a new project archive.')],
            self::APPS_DEPLOY => ['group' => __('Apps'), 'label' => __('Deploy and roll back'), 'description' => __('Start deployments and roll an app back to an earlier release. Deploying runs the app\'s code on this server.')],
            self::APPS_CONTROL => ['group' => __('Apps'), 'label' => __('Start, stop and restart apps'), 'description' => __('Stop an app\'s running container, start it again and restart it. Its domains stay configured; visitors see an error while it is stopped.')],
            self::APPS_NGINX => ['group' => __('Apps'), 'label' => __('Edit nginx directives'), 'description' => __('Add custom nginx directives to an app\'s site: upload limits, timeouts, headers, redirects and extra locations. Only a list of safe directives is accepted and nginx tests the result before it is applied, but the app\'s traffic goes through it.')],
            self::APPS_LOGS => ['group' => __('Apps'), 'label' => __('Read app logs'), 'description' => __('Read and download the output of an app\'s running container. Apps often print secrets, such as tokens or personal data, into their logs, and a download is recorded in the audit log.')],
            self::APPS_VOLUMES => ['group' => __('Apps'), 'label' => __('Browse volume files'), 'description' => __('See how much space an app\'s persistent volumes use, look at their files and download them. Volumes often hold databases, uploads and other private data, and a download is recorded in the audit log.')],
            self::APPS_SOURCE => ['group' => __('Apps'), 'label' => __('Let the assistant read code'), 'description' => __('Let the AI assistant read an app\'s source code. It asks before it reads, what it reads is sent to the AI provider, and every read is recorded in the audit log. Files made to hold secrets, such as .env and private keys, are never read.')],
            self::APPS_TERMINAL => ['group' => __('Apps'), 'label' => __('Open a terminal in an app'), 'description' => __('Run commands in a shell inside an app\'s running container, with the app\'s environment variables (often secrets such as database passwords) and its volumes. Asks for the password unless it was confirmed recently, and opening one is recorded in the audit log. This is close to full control of the app.')],
            self::APPS_DEACTIVATE => ['group' => __('Apps'), 'label' => __('Deactivate and activate apps'), 'description' => __('Take an app offline without deleting it, and bring it back.')],
            self::APPS_DELETE => ['group' => __('Apps'), 'label' => __('Delete apps'), 'description' => __('Permanently delete an app with its releases, images, domains, certificate and variables.')],
            self::APPS_CREDENTIALS => ['group' => __('Apps'), 'label' => __('See quick-install passwords'), 'description' => __('Show the generated password or key of a quick-install app (Meilisearch, Typesense, Grafana, Elasticsearch, Kibana). Asks for the password unless it was confirmed recently, and every time it is shown is recorded in the audit log.')],
            self::ENV_MANAGE => ['group' => __('Apps'), 'label' => __('Manage environment variables'), 'description' => __('Add, replace, import and remove an app\'s environment variables. These often hold secrets such as database passwords.')],
            self::DOMAINS_VIEW => ['group' => __('Domains'), 'label' => __('View domains'), 'description' => __('See every domain with its DNS and HTTPS state.')],
            self::DOMAINS_MANAGE => ['group' => __('Domains'), 'label' => __('Manage domains and certificates'), 'description' => __('Add domains to apps, set redirects, re-check DNS, remove domains and request certificates.')],
            self::DOMAINS_SETTINGS => ['group' => __('Domains'), 'label' => __('Change HTTPS and server address'), 'description' => __('Accept the Let\'s Encrypt terms, set the server\'s public address and the panel\'s own domain.')],
            self::DATABASES_VIEW => ['group' => __('Databases'), 'label' => __('View databases'), 'description' => __('See the database servers, the databases on them and which apps use them. Passwords and connection strings are not shown.')],
            self::DATABASES_MANAGE => ['group' => __('Databases'), 'label' => __('Manage databases'), 'description' => __('Create, start, stop and delete database servers, and create, drop and change the password of databases on them. Deleting a server deletes the data of every database on it.')],
            self::DATABASES_CREDENTIALS => ['group' => __('Databases'), 'label' => __('See database passwords'), 'description' => __('Show a database\'s password and connection string. Asks for the password unless it was confirmed recently, and every time it is shown is recorded in the audit log.')],
            self::DATABASES_REMOTE => ['group' => __('Databases'), 'label' => __('Open databases to the internet'), 'description' => __('Make a database server reachable from chosen IP addresses on the internet for a limited time (or without end), and close it again. Anyone who holds a database password and comes from an allowed address can then connect. Asks for the password unless it was confirmed recently, and every change is recorded in the audit log as a high-risk action.')],
            self::DATABASES_TOOLS => ['group' => __('Databases'), 'label' => __('Open databases in phpMyAdmin or pgAdmin'), 'description' => __('Open a database in phpMyAdmin (MySQL, MariaDB) or pgAdmin (PostgreSQL), logged in as that database\'s own user: read, change and delete its data, run SQL and import or export dumps. Asks for the password unless it was confirmed recently, and every opening is recorded in the audit log. Treat it like the database\'s password.')],
            self::APPS_LINKS => ['group' => __('Apps'), 'label' => __('Link apps to databases and other apps'), 'description' => __('Let an app reach a database, or another app, over a private network made for that link. A linked app can use the database it is given, and its connection details are added to its environment variables.')],
            self::BACKUPS_VIEW => ['group' => __('Server'), 'label' => __('View backups'), 'description' => __('See the list of the panel\'s backups, when they were made and how big they are.')],
            self::BACKUPS_MANAGE => ['group' => __('Server'), 'label' => __('Manage backups'), 'description' => __('Take a backup now, download one and delete one. A backup holds everything in the panel\'s database, including the encrypted secrets of apps and databases, so downloading asks for the password and is recorded in the audit log.')],
            self::TOKENS_MANAGE => ['group' => __('Access'), 'label' => __('Manage own API tokens'), 'description' => __('Create and revoke your own API tokens for scripts and CI. A token can only do what you may do yourself (read apps, start deployments), optionally limited to some apps, and stops working if you lose that permission. Creating and revoking ask for your password and are recorded in the audit log.')],
            self::GITHUB_MANAGE => ['group' => __('Server'), 'label' => __('Connect GitHub'), 'description' => __('Create the panel\'s GitHub App, install it on an account and disconnect it. The app can read the code of the repositories you give it access to on GitHub, and anyone who may create apps can then deploy those repositories.')],
            self::NOTIFICATIONS_MANAGE => ['group' => __('Server'), 'label' => __('Manage notifications'), 'description' => __('Choose where alerts are sent (Slack, Discord, Teams, ntfy, Telegram or any webhook) and which events each target gets, send a test message and switch a target off. Addresses are stored encrypted and never shown again; messages say what happened and link to the panel, never logs or secrets.')],
            self::AI_USE => ['group' => __('Server'), 'label' => __('Use the assistant'), 'description' => __('Ask the AI assistant questions. What is asked is sent to the connected AI provider and costs money there. The assistant shows nobody more than their own permissions allow.')],
            self::AI_MANAGE => ['group' => __('Server'), 'label' => __('Manage the assistant'), 'description' => __('Switch the AI assistant on or off, connect AI providers with their keys, choose which models people may use and set the limits. Keys are stored encrypted and never shown again. Using the assistant costs money at the provider.')],
            self::SERVER_VIEW => ['group' => __('Server'), 'label' => __('View the server'), 'description' => __('See host resources, service states, Docker and nginx status.')],
            self::SERVER_MANAGE => ['group' => __('Server'), 'label' => __('Manage Docker and nginx'), 'description' => __('Reload nginx, test its configuration, limit who reaches the panel\'s domain, remove unused images and read container logs.')],
            self::SERVER_KEY => ['group' => __('Server'), 'label' => __('See the encryption key'), 'description' => __('Show the panel\'s encryption key (APP_KEY). Anyone who holds it together with a copy of the panel\'s database can read every stored secret: environment variables, database passwords, tokens. Asks for the password unless it was confirmed recently, and every visit is recorded in the audit log as a high-risk action.')],
            self::USERS_VIEW => ['group' => __('Users'), 'label' => __('View users'), 'description' => __('See the list of user accounts and their roles.')],
            self::USERS_CREATE => ['group' => __('Users'), 'label' => __('Create users'), 'description' => __('Create accounts. A user can only be given a role that grants no more than the creator has.')],
            self::USERS_UPDATE => ['group' => __('Users'), 'label' => __('Update users'), 'description' => __('Change a user\'s name, email, password and role. Not the super user, and not users with more access than you have.')],
            self::USERS_DELETE => ['group' => __('Users'), 'label' => __('Delete users'), 'description' => __('Delete accounts. Not the super user, yourself, or users with more access than you have.')],
            self::ROLES_VIEW => ['group' => __('Access'), 'label' => __('View roles'), 'description' => __('See the roles and which permissions they grant.')],
            self::ROLES_MANAGE => ['group' => __('Access'), 'label' => __('Manage roles'), 'description' => __('Create, edit and delete roles. A role can only grant permissions you hold yourself.')],
            self::PERMISSIONS_VIEW => ['group' => __('Access'), 'label' => __('View permissions'), 'description' => __('See the list of permissions and what each one allows.')],
            self::AUDIT_VIEW => ['group' => __('Access'), 'label' => __('View the audit log'), 'description' => __('Read the record of who did what on this panel.')],
            self::AUDIT_EXPORT => ['group' => __('Access'), 'label' => __('Export the audit log'), 'description' => __('Download the audit log (with the filters you chose) as a CSV or JSON file. It lists who did what and from which address. Asks for the password unless it was confirmed recently, and every export is recorded in the audit log.')],
            self::SESSIONS_VIEW => ['group' => __('Users'), 'label' => __('See other users\' sessions'), 'description' => __('See where other users are signed in: IP address, browser and when they were last active. Every look is recorded in the audit log.')],
            self::SESSIONS_REVOKE => ['group' => __('Users'), 'label' => __('Sign other users out'), 'description' => __('End other users\' sessions, one browser or all of them. Not the super user and not users with more access than you have. Asks for the password unless it was confirmed recently, and is recorded in the audit log.')],
        ];
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::definitions());
    }
}
