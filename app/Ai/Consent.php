<?php

namespace App\Ai;

use App\Audit\AuditLogger;
use App\Models\AiConversation;
use App\Models\App;
use App\Models\User;

/**
 * What the assistant may read for one answer, and what it wants to read. A log can hold anything,
 * so it is read only after the person said yes: for this answer, or for the rest of the chat, and
 * always for one app and one kind of data. The panel asks, not the model, and the tools check
 * here on every call.
 *
 * Without a yes the answer ends at the question, and goes on with the next request.
 *
 * @phpstan-type Ask array{kind: string, app_id: int, app: string, number: int|null}
 */
class Consent
{
    public const BUILD_LOG = 'build_log';

    public const APP_LOG = 'app_log';

    /** @var list<Ask> */
    private array $once = [];

    /** @var list<Ask> */
    private array $refused = [];

    /** @var Ask|null */
    private ?array $wanted = null;

    /** @var list<array{tool: string, about: string}> */
    private array $reads = [];

    public function __construct(private readonly ?AiConversation $conversation = null) {}

    /** @return Ask */
    public static function about(string $kind, App $app, ?int $number = null): array
    {
        return ['kind' => $kind, 'app_id' => $app->id, 'app' => $app->slug, 'number' => $number];
    }

    /**
     * For this answer only.
     *
     * @param  Ask  $ask
     */
    public function allow(array $ask): self
    {
        $this->once[] = $ask;

        return $this;
    }

    /** @param Ask $ask */
    public function refuse(array $ask): self
    {
        $this->refused[] = $ask;

        return $this;
    }

    /** @param Ask $ask */
    public function allowed(array $ask): bool
    {
        foreach ($this->once as $given) {
            // A yes to one deployment is not a yes to all of them.
            if ($this->same($given, $ask) && $given['number'] === $ask['number']) {
                return true;
            }
        }

        foreach ($this->conversation->allowed ?? [] as $given) {
            if ($this->same($given, $ask)) {
                return true;
            }
        }

        return false;
    }

    /** @param Ask $ask */
    public function refused(array $ask): bool
    {
        foreach ($this->refused as $refused) {
            if ($this->same($refused, $ask)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first one is asked. Another can follow once that is answered.
     *
     * @param  Ask  $ask
     */
    public function want(array $ask): void
    {
        $this->wanted ??= $ask;
    }

    /** @return Ask|null */
    public function wanted(): ?array
    {
        return $this->wanted;
    }

    /**
     * Writes down that something was read: in the audit log, and for the person to see in the chat.
     *
     * @param  Ask  $ask
     */
    public function read(User $user, string $tool, array $ask, App $app): void
    {
        app(AuditLogger::class)->record('ai.read', $user, ['app' => $app->slug, 'what' => $ask['kind'], ...($ask['number'] === null ? [] : ['deployment' => $ask['number']])], $app);
        $this->reads[] = ['tool' => $tool, 'about' => $app->slug.($ask['number'] === null ? '' : ' #'.$ask['number'])];
    }

    /** @return list<array{tool: string, about: string}> */
    public function takeReads(): array
    {
        [$reads, $this->reads] = [$this->reads, []];

        return $reads;
    }

    /**
     * @param  array{kind: string, app_id: int}  $a
     * @param  array{kind: string, app_id: int}  $b
     */
    private function same(array $a, array $b): bool
    {
        return $a['kind'] === $b['kind'] && $a['app_id'] === $b['app_id'];
    }
}
