<?php

namespace App\Ai\Files;

/** Files that are made to hold secrets. They are not read, whatever the person allowed. */
class NeverRead
{
    private const FOLDERS = ['.git', '.ssh', '.aws', '.azure', '.gnupg', '.kube'];

    /** In a volume these are what the app wrote: who is signed in. In code they are only a name. */
    private const VOLUME_FOLDERS = ['sessions', 'session'];

    private const NAMES = [
        'auth.json', '.npmrc', '.pypirc', '.netrc', '_netrc', '.git-credentials', '.htpasswd', '.pgpass', '.my.cnf', '.dockercfg',
        'nuget.config', 'credentials', 'credentials.json', 'kubeconfig', '.vault-token', '.bash_history', '.sh_history',
    ];

    private const PATTERN = '/^(?:id_(?:rsa|dsa|ecdsa|ed25519)(?:_sk)?|service[-_]?account.*\.json|client_secret.*\.json|secrets?\.(?:ya?ml|json|toml|ini|env|properties)|.*\.(?:pem|key|p12|pfx|jks|keystore|ppk|asc|gpg|kdbx?|tfstate|tfstate\.backup|tfvars|env|rdb|aof))$/D';

    private const EXAMPLE = '/^\.env(?:\.[a-z]+)?\.(?:example|sample|dist|template)$/D';

    public static function has(string $path, bool $volume = false): bool
    {
        $parts = explode('/', strtolower(trim($path, '/')));
        $name = (string) end($parts);

        if (str_ends_with('/'.implode('/', $parts), '/.docker/config.json')) {
            return true;
        }

        if (array_intersect($parts, [...self::FOLDERS, ...($volume ? self::VOLUME_FOLDERS : [])]) !== []) {
            return true;
        }

        if (preg_match(self::EXAMPLE, $name) === 1) {
            return false;
        }

        return str_starts_with($name, '.env') || in_array($name, self::NAMES, true) || preg_match(self::PATTERN, $name) === 1;
    }
}
