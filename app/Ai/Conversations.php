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
            $characters += mb_strlen($message->content);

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

        return array_map(fn (AiMessage $m) => $m->role === 'user' ? new UserMessage($m->content) : new AssistantMessage($m->content), $kept);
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
