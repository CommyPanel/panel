<?php

namespace App\Ai\Tools;

use App\Host\Exceptions\HostOperationFailed;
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
            $found = ['problem' => $e->getMessage()];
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
            return ['problem' => $e->getMessage()];
        }
    }

    protected function size(int $bytes): string
    {
        return Number::fileSize($bytes, 1);
    }

    protected function time(CarbonInterface|int|null $time): ?string
    {
        return is_int($time) ? date('c', $time) : $time?->toIso8601String();
    }

    /** Commit messages and errors can be of any length, and are written by others. */
    protected function short(?string $text, int $length = 500): ?string
    {
        return $text === null ? null : mb_strimwidth(mb_scrub($text, 'UTF-8'), 0, $length, '...');
    }
}
