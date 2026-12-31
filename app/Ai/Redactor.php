<?php

namespace App\Ai;

use App\Databases\AppLinks;
use App\Models\App;
use App\Models\DatabaseServer;
use App\Models\ManagedDatabase;

/**
 * Takes secrets out of a text before it goes to a provider: the values the panel itself knows, and
 * what looks like a secret. It catches much and cannot catch everything, which is why people are
 * asked first and told so.
 */
class Redactor
{
    /** Values that are in every other log line and give nothing away. */
    private const HARMLESS = ['true', 'false', 'null', 'none', 'file', 'redis', 'cookie', 'smtp', 'sync', 'production', 'development', 'staging', 'testing', 'localhost', 'database', 'default', 'stderr', 'stdout', 'warning', 'notice', 'postgres', 'postgresql', 'sqlite', 'mariadb', 'laravel', '127.0.0.1', '0.0.0.0'];

    private const SECRET_NAME = 'pass|pwd|secret|token|key|credential|dsn|auth|salt|private';

    public function __construct(private readonly AppLinks $links) {}

    /** @var array<int, array<string, string>> */
    private array $known = [];

    /** @param bool $code whether it is program code, where a word after "token =" is a name and not the token */
    public function clean(string $text, App $app, bool $code = false): string
    {
        return $this->patterns(strtr($text, $this->known[$app->id] ??= $this->known($app)), $code);
    }

    /** What looks like a secret, whoever it belongs to. */
    public function patterns(string $text, bool $code = false): string
    {
        $hidden = '[hidden]';
        // Looks ahead once and then takes the whole word: trying every split of a long one takes seconds.
        $name = '(?=[\w-]*(?:password|passwd|pwd|secret|token|api[_-]?key|private[_-]?key|access[_-]?key|credential))[\w-]++';

        // Nothing is given when it cannot be cleaned.
        return preg_replace(
            [
                '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|\z)/s',
                // The end of a key whose beginning was cut off.
                '/\A[A-Za-z0-9+\/=\s]*-----END [A-Z0-9 ]*PRIVATE KEY-----/',
                '/(?<![\w-])(?=(?:[\w-]*-)?eyJ)[\w-]{11,}+\.[\w-]{8,}+\.[\w-]*/',
                '/\b(?:gh[pousr]_\w{16,}|github_pat_\w{16,}|glpat-[\w-]{16,}|npm_\w{16,}|xox[a-z]-[\w-]{10,}|sk[-_][\w-]{16,}|[rp]k_(?:live|test)_\w{10,}|A(?:KIA|SIA)[A-Z0-9]{16}|AIza[\w-]{30,}|hf_\w{20,}|cpt_\S{16,}|SG\.[\w-]{16,}\.[\w-]{16,})/',
                '/\bbase64:[A-Za-z0-9+\/]{32,}={0,2}/',
                '/\$(?:2[aby]|argon2\w*|6|5|y)\$[^\s"\']{20,}/',
                // user:password@ in an address.
                '#(?<=://)([^\s:/@"\']*):[^\s/@"\']+@#',
                '/\b(bearer|basic)\s+[\w.~+\/=-]{16,}/i',
                // password=..., "api_key": "...", --token ...
                $code
                    // Only what is written out: "...", or password=... inside a text such as a connection string.
                    ? '/((?<![\w-])'.$name.'["\']?\]?\s*(?::=|=>|={1,3}|:)\s*)(?:"[^"\n]+"|\'[^\'\n]+\'|`[^`\n]+`)|((?<=[;?&"\'`]|\w )'.$name.'=)[^\s"\'`;&{}$()<>=]{4,}/i'
                    : '/((?<![\w-])'.$name.'["\']?\s*(?:=>|[:=])\s*)(?:"[^"\n]+"|\'[^\'\n]+\'|[^\s"\',;&)}\]]{4,})/i',
                '/((?<![\w-])--[\w-]*(?:password|secret|token|key)[ =])\S{4,}/i',
            ],
            [$hidden, $hidden, $hidden, $hidden, $hidden, $hidden, '$1:'.$hidden.'@', '$1 '.$hidden, $code ? '$1$2'.$hidden : '$1'.$hidden, '$1'.$hidden],
            $text,
        ) ?? $hidden;
    }

    /**
     * What to replace each known value by, in every way it is likely to be written.
     *
     * @return array<string, string>
     */
    private function known(App $app): array
    {
        $values = [];

        // The app's own variables come last: their names say most.
        foreach (DatabaseServer::query()->get() as $server) {
            $values[] = ['a database password', (string) $server->root_password, true];
        }
        foreach (ManagedDatabase::query()->get() as $database) {
            $values[] = ['a database password', (string) $database->password, true];
        }
        foreach (['git_token' => $app->git_token, 'webhook_secret' => $app->webhook_secret, 'deploy_key' => $app->deploy_key_private, 'panel_key' => config('app.key')] as $name => $value) {
            $values[] = [$name, (string) $value, true];
        }
        foreach ([...$this->links->environment($app), ...$app->envVars()->get()->pluck('value', 'key')->all()] as $name => $value) {
            $values[] = [(string) $name, (string) $value, preg_match('/'.self::SECRET_NAME.'/i', (string) $name) === 1];
        }

        $map = [];

        foreach ($values as [$name, $value, $secret]) {
            foreach ($this->parts($value, $secret) as $part) {
                foreach (array_unique([$part, rawurlencode($part), urlencode($part), base64_encode($part), substr((string) json_encode($part), 1, -1), (string) json_encode($part, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]) as $written) {
                    $map[trim($written, '"')] = "[value of {$name}]";
                }
            }
        }

        unset($map['']);

        return $map;
    }

    /**
     * The value itself, each line of a long one, and the password inside an address.
     *
     * @return list<string>
     */
    private function parts(string $value, bool $secret): array
    {
        $value = trim($value);
        $parts = [$value, ...(str_contains($value, "\n") ? array_map(trim(...), explode("\n", $value)) : [])];

        if (str_contains($value, '://') && is_string($password = parse_url($value, PHP_URL_PASS)) && $password !== '') {
            $parts[] = rawurldecode($password);
            $parts[] = $password;
        }

        // Shorter ones, and plain words, would be found all over the text.
        return array_values(array_filter($parts, fn (string $p) => strlen($p) >= ($secret ? 4 : 6) && ! in_array(strtolower($p), self::HARMLESS, true)));
    }
}
