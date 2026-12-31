<?php

namespace App\Ai;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;

/** People's chats with the assistant: each is seen by its owner only. */
class Conversations
{
    /** How much of a long chat is sent along with the next question. */
    private const HISTORY_MESSAGES = 30;

    private const HISTORY_CHARACTERS = 40_000;

    public function find(User $user, string $id): ?AiConversation
    {
        return AiConversation::query()->where('user_id', $user->id)->whereKey($id)->first();
    }

    public function start(User $user, string $question): AiConversation
    {
        return AiConversation::query()->create(['user_id' => $user->id, 'title' => Str::limit(Str::squish($question), 80)]);
    }

    /**
     * @return list<array{id: string, title: string, updated_at: string|null}>
     */
    public function listFor(User $user): array
    {
        $out = [];

        foreach (AiConversation::query()->where('user_id', $user->id)->latest('updated_at')->limit(50)->get() as $conversation) {
            try {
                $out[] = ['id' => $conversation->id, 'title' => $conversation->title, 'updated_at' => $conversation->updated_at?->toIso8601String()];
            } catch (DecryptException) {
                // Written with another APP_KEY. Nobody can read it again; it goes when its time is up.
            }
        }

        return $out;
    }

    /**
     * The chat so far, as the model gets it: newest messages first to be kept, and every
     * question with its answer.
     *
     * @return list<Message>
     */
    public function history(AiConversation $conversation): array
    {
        $kept = [];
        $characters = 0;

        foreach ($conversation->messages()->latest('id')->limit(self::HISTORY_MESSAGES)->get() as $message) {
            $characters += mb_strlen($this->said($message));

            if ($characters > self::HISTORY_CHARACTERS) {
                break;
            }

            $kept[] = $message;
        }

        $kept = array_reverse($kept);

        // Providers want a chat to begin with the person.
        while ($kept !== [] && $kept[0]->role !== 'user') {
            array_shift($kept);
        }

        return array_map(fn (AiMessage $m) => $m->role === 'user' ? new UserMessage($m->content) : new AssistantMessage($this->said($m)), $kept);
    }

    /** An answer can be nothing but the question whether it may read something. */
    private function said(AiMessage $message): string
    {
        return $message->content === '' && $message->ask() !== null ? '(Asked whether it may read something.)' : $message->content;
    }

    /**
     * What the person is being asked right now, or null when nothing is waiting: only the last
     * message can ask, so typing something else leaves the question behind.
     *
     * @return array{kind: string, app_id: int, app: string, number: int|null}|null
     */
    public function waiting(AiConversation $conversation): ?array
    {
        $last = $conversation->messages()->latest('id')->first();

        return $last?->role === 'assistant' ? $last->ask() : null;
    }

    /**
     * What the person decided since their last question. "Once" is for the whole answer to it, and
     * that can take several requests: the log first, then the code, then the log again.
     */
    public function consent(AiConversation $conversation): Consent
    {
        $consent = new Consent($conversation);
        $decision = null;

        foreach ($conversation->messages()->latest('id')->lazy(20) as $message) {
            if ($message->role === 'assistant') {
                $ask = $message->ask();

                if ($ask !== null) {
                    match ($decision) {
                        Decision::Once => $consent->allow($ask),
                        Decision::No => $consent->refuse($ask),
                        default => null,
                    };
                }

                continue;
            }

            $decision = $message->decision();

            if ($decision === null) {
                // The question itself. The button that explains a failure is a yes to that log.
                $explained = array_column($message->looked_at ?? [], 'allowed')[0] ?? null;

                return $explained === null ? $consent : $consent->allow($explained);
            }
        }

        return $consent;
    }

    /** @param array{kind: string, app_id: int, app: string, number: int|null} $ask */
    public function allowForChat(AiConversation $conversation, array $ask): void
    {
        $conversation->update(['allowed' => [...($conversation->allowed ?? []), $ask]]);
    }

    public function deleteOlderThan(int $days): int
    {
        return $this->delete(AiConversation::query()->where('updated_at', '<', now()->subDays($days)));
    }

    public function deleteFor(User $user): int
    {
        return $this->delete(AiConversation::query()->where('user_id', $user->id));
    }

    public function deleteAll(): int
    {
        return $this->delete(AiConversation::query());
    }

    /** @param Builder<AiConversation> $query */
    private function delete(Builder $query): int
    {
        // The messages go with them (foreign key).
        return (int) $query->delete();
    }
}
