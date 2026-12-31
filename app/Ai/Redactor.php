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
        $name = '(?=[\w-]*(?:password|passwd|passphrase|pwd|secret|token|(?:api|private|access|account|signing|encryption|master)[_-]?key|credential|sess(?:ion)?_?id))[\w-]++';
        // Around a name or a value, also inside a text that is quoted itself: \"password\":\"...\"
        $quote = '\\\\*+["\']?';

        $rules = [
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----|\z)/s' => $hidden,
            // The end of a key whose beginning was cut off.
            '/\A[A-Za-z0-9+\/=\s]*-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----/' => $hidden,
            // A signed token, and what Laravel encrypts, such as its session cookie.
            '/(?<![\w-])(?=(?:[\w-]*-)?eyJ)[\w-]{11,}+\.[\w-]{8,}+\.[\w-]*/' => $hidden,
            '/\beyJ(?:pdiI6|pdiI)[\w+\/=%-]{16,}/' => $hidden,
            '/\b(?:gh[pousr]_\w{16,}|github_pat_\w{16,}|gl[a-z]{2,5}-[\w-]{16,}|npm_\w{16,}|pypi-[\w-]{16,}|xox[a-z]-[\w-]{10,}|sk[-_][\w-]{16,}|[rp]k_(?:live|test)_\w{10,}|whsec_[\w+\/=]{16,}|A(?:KIA|SIA)[A-Z0-9]{16}|AIza[\w-]{30,}|ya29\.[\w-]{16,}|hf_\w{20,}|do[op]_v1_\w{16,}|shp[a-z]{2}_\w{16,}|cpt_\S{16,}|SG\.[\w-]{16,}\.[\w-]{16,}|\d{6,12}:AA[\w-]{30,})/' => $hidden,
            // Addresses that are a secret themselves.
            '#(hooks\.slack\.com/(?:services|workflows)/|discord(?:app)?\.com/api/webhooks/)[^\s"\'<>]+#i' => '$1'.$hidden,
            '/\bbase64:[A-Za-z0-9+\/]{32,}={0,2}/' => $hidden,
            '/\$(?:2[aby]|argon2\w*|6|5|y)\$[^\s"\']{20,}/' => $hidden,
            // user:password@ in an address.
            '#(?<=://)([^\s:/@"\']*):[^\s/@"\']+@#' => '$1:'.$hidden.'@',
            '/([?&](?:sig|signature|code|key|auth)=)[^&\s"\'<>]{6,}/i' => '$1'.$hidden,
            '/\b(bearer|basic)\s+[\w.~+\/=-]{16,}/i' => '$1 '.$hidden,
            '/\b(authorization'.$quote.'\s{0,3}[:=]\s{0,3}'.$quote.'(?:[a-z]{1,20} )?)[^\s"\'\\\\]{6,}/i' => '$1'.$hidden,
            '/\b((?:set-)?cookie'.$quote.'\s{0,3}:\s{0,3})(?=[^\n=]{1,200}=)[^\n]+/i' => '$1'.$hidden,
            // On a command line: mysql -p..., curl -u name:...
            '/\b((?:mysql|mysqldump|mysqladmin|mariadb|mariadb-dump|sshpass)\b[^\n|;&]{0,120}?\s-p)[^\s-]\S*/' => '$1'.$hidden,
            '/(\s(?:-u|--user)[ =]["\']?(?!\d{1,10}:)[^\s:"\'=]{1,100}:)[^\s"\']+/' => '$1'.$hidden,
            // In settings and SQL.
            '/(<(?:[\w.-]{0,60}(?:password|passphrase|secret|token)|(?:api|access|private)[_-]?key)>)[^<\s][^<]*/i' => '$1'.$hidden,
            '/(\bkey="[^"]{0,100}(?:password|secret|token|apikey)[^"]{0,100}"\s{1,20}value=")[^"]+/i' => '$1'.$hidden,
            '/\b((?:identified by|password)\s{1,5})\'[^\'\n]+\'/i' => '$1'.$hidden,
            '/((?<![\w-])'.$name.'["\']\s{0,5},\s{0,5})(?:"[^"\n]+"|\'[^\'\n]+\')/i' => '$1'.$hidden,
            // password=..., "api_key": "..."
            ...($code
                // Only what is written out: "...", or password=... inside a text such as a connection string.
                ? ['/((?<![\w-])'.$name.$quote.'\]?\s*(?::=|=>|={1,3}|:)\s*)(?:\\\\*"[^"\n]+"|\\\\*\'[^\'\n]+\'|`[^`\n]+`)|((?<=[;?&"\'`]|\w )'.$name.'=)[^\s"\'`;&{}$()<>=]{4,}/i' => '$1$2'.$hidden]
                : ['/((?<![\w-])'.$name.$quote.'\s*(?:=>|[:=])\s*(?:[|>][+-]?\s+)?)(?:\\\\*"[^"\n]+"|\\\\*\'[^\'\n]+\'|[^\s"\',;&)}\]]{4,})/i' => '$1'.$hidden]),
            '/((?<![\w-])--[\w-]*(?:password|secret|token|key)[ =])\S{4,}/i' => '$1'.$hidden,
        ];

        // Nothing is given when it cannot be cleaned.
        return preg_replace(array_keys($rules), array_values($rules), $text) ?? $hidden;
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
                foreach ($this->written($part) as $written) {
                    $map[$written] = "[value of {$name}]";
                }
            }
        }

        unset($map['']);

        return $map;
    }

    /**
     * A value in every way it is likely to be written.
     *
     * @return list<string>
     */
    private function written(string $value): array
    {
        $json = fn (string $v, int $flags = 0) => substr((string) json_encode($v, $flags), 1, -1);
        $plain = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $forms = [
            $value, rawurlencode($value), urlencode($value), htmlspecialchars($value),
            $json($value), $json($value, $plain), $json($json($value)), $json($json($value, $plain), $plain),
            // In quotes in PHP and in a shell.
            addcslashes($value, "'\\"), str_replace("'", "'\\''", $value), addcslashes($value, '"$`\\'),
        ];
        $encoded = [bin2hex($value), strtoupper(bin2hex($value))];

        // With something before it, as in "name:password", base64 looks different: there are three ways.
        foreach ([0 => 0, 1 => 2, 2 => 3] as $before => $skip) {
            $base64 = base64_encode(str_repeat('x', $before).$value);
            $end = (3 - ($before + strlen($value)) % 3) % 3;
            // The last sign depends on what follows.
            $base64 = substr($base64, $skip, $end === 0 ? null : -$end - 1);
            array_push($encoded, $base64, strtr($base64, '+/', '-_'));
        }

        // Short ones would be found inside other words.
        return array_values(array_unique([...array_filter($forms), base64_encode($value), ...array_filter($encoded, fn (string $e) => strlen($e) >= 8)]));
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
