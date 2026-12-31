<?php

namespace App\Ai\Tools;

use App\Ai\Redactor;
use App\Host\Exceptions\HostOperationFailed;
use App\Models\App;
use App\Models\DatabaseServer;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Throwable;

/**
 * Something of the panel the assistant can look at, for the person who asks. It reads and never
 * changes anything. The permission is checked on every call, not only when the tool is offered.
 *
 * Each tool names the fields it gives, one by one: a field added to a model or a page later must
 * not reach an AI provider by itself. Values of variables, passwords, keys, tokens, commands and
 * people's addresses are never among them.
 */
abstract class PanelTool implements Tool
{
    private ?Redactor $masks = null;

    public function __construct(protected readonly User $user) {}

    abstract public function name(): string;

    /** The permission of the page that shows the same thing. */
    abstract public static function permission(): string;

    /**
     * @return array<string, mixed>
     *
     * @throws HostOperationFailed
     */
    abstract protected function read(Request $request): array;

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    final public function handle(Request $request): string
    {
        if (! $this->user->can(static::permission())) {
            return 'The person is not allowed to see this.';
        }

        try {
            $found = $this->read($request);
        } catch (HostOperationFailed $e) {
            $found = ['problem' => $this->short($e->getMessage())];
        } catch (Throwable $e) {
            Log::warning('The assistant could not look something up', ['tool' => $this->name(), 'exception' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            $found = ['problem' => 'This could not be read.'];
        }

        return (string) json_encode(
            ['time_now' => now()->toIso8601String(), ...$found],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /**
     * A part that needs the agent: when it cannot be read, the rest of the answer is still given.
     *
     * @param  callable(): mixed  $read
     */
    protected function part(callable $read): mixed
    {
        try {
            return $read();
        } catch (HostOperationFailed $e) {
            return ['problem' => $this->short($e->getMessage())];
        }
    }

    /**
     * Whether a database server can be reached from the internet, in words that leave nothing to
     * guess: a wrong "closed" is the worst answer there is. The addresses are people's, so only counted.
     *
     * @return array<string, mixed>
     */
    protected function remoteAccess(DatabaseServer $server): array
    {
        if (! $server->remoteOpen()) {
            return ['state' => 'closed: only apps on this server reach it'];
        }

        return [
            'state' => match ($server->remote_status) {
                'open' => 'OPEN to the internet now, for the allowed addresses',
                'opening' => 'is being opened',
                default => 'should be open, but the last try to open it failed',
            },
            'ends_by_itself' => $server->remote_forever ? 'never: it stays open until someone closes it' : 'yes, at '.$this->time($server->remote_expires_at),
            'port' => $server->remote_port,
            'number_of_allowed_addresses' => count($server->remote_allow ?? []),
            'problem' => $this->short($server->remote_error),
        ];
    }

    protected function size(int $bytes): string
    {
        return Number::fileSize($bytes, 1);
    }

    protected function time(CarbonInterface|int|null $time): ?string
    {
        return is_int($time) ? date('c', $time) : $time?->toIso8601String();
    }

    /**
     * Commit messages and errors can be of any length, and are written by others. They can hold a
     * secret too, such as a command that failed, and nobody was asked about them.
     */
    protected function short(?string $text, int $length = 500, ?App $app = null): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = mb_scrub($text, 'UTF-8');
        $redactor = $this->masks ??= app(Redactor::class);

        return $this->cut($app === null ? $redactor->patterns($text) : $redactor->clean($text, $app), $length);
    }

    protected function cut(string $text, int $length): string
    {
        return mb_strimwidth(mb_scrub($text, 'UTF-8'), 0, $length, '...');
    }
}
