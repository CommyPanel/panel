<?php

namespace App\Ai;

use App\Audit\AuditLogger;
use App\Models\AiConversation;
use App\Models\App;
use App\Models\User;

/**
 * What the assistant may read for one answer, and what it wants to read. A log or a file can hold anything,
 * so it is read only after the person said yes: for this answer, or for the rest of the chat, and
 * always for one app and one kind of data. The panel asks, not the model, and the tools check
 * here on every call.
 *
 * Without a yes the answer ends at the question, and goes on with the next request. What was decided
 * holds until the person asks something new (Conversations::consent).
 *
 * @phpstan-type Ask array{kind: string, app_id: int, app: string, number: int|null}
 */
class Consent
{
    public const BUILD_LOG = 'build_log';

    public const APP_LOG = 'app_log';

    public const CODE = 'code';

    public const VOLUME_FILES = 'volume_files';

    /** How much of files one answer may take in, about 30,000 tokens: every step sends it again. */
    private const CHARACTERS = 120_000;

    private int $given = 0;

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
     * What the question itself allowed, before anything was asked.
     *
     * @return Ask|null
     */
    public function given(): ?array
    {
        return $this->once[0] ?? null;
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
     * @param  string|null  $file  which file, or what was searched for
     */
    public function read(User $user, string $tool, array $ask, App $app, ?string $file = null): void
    {
        app(AuditLogger::class)->record('ai.read', $user, ['app' => $app->slug, 'what' => $ask['kind'], ...($ask['number'] === null ? [] : ['deployment' => $ask['number']]), ...($file === null ? [] : ['file' => $file])], $app);
        $this->reads[] = ['tool' => $tool, 'about' => $file ?? $app->slug.($ask['number'] === null ? '' : ' #'.$ask['number'])];
    }

    /** @return list<array{tool: string, about: string}> */
    public function takeReads(): array
    {
        [$reads, $this->reads] = [$this->reads, []];

        return $reads;
    }

    /** How many characters of files this answer may still take in. */
    public function left(): int
    {
        $left = self::CHARACTERS - $this->given;

        // The last bit is too short for a line that helps.
        return $left < 2000 ? 0 : $left;
    }

    public function gave(string $text): string
    {
        $this->given += mb_strlen($text);

        return $text;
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
