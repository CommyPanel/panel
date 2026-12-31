<?php

namespace App\Ai;

use App\Ai\Guide\Guide;
use App\Models\AiConversation;
use App\Models\AiProvider;
use App\Models\User;
use Generator;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;
use Throwable;

/**
 * Asks the model and hands on its answer piece by piece. Whatever ends it (the last word, an
 * error, Stop, a closed tab), what was written is kept, the tokens are counted and the place is
 * freed. A question that got no answer at all is not kept, so it can simply be asked again.
 */
class AnswerQuestion
{
    /** nginx and most proxies in front of it give up at two minutes. */
    private const SECONDS = 110;

    public function __construct(
        private readonly ProviderConnection $connection,
        private readonly Conversations $conversations,
        private readonly TokenUsage $usage,
    ) {}

    /**
     * @param  AnswerSlots  $slots  holding the place taken for this answer
     * @param  Consent  $consent  what it may read
     * @param  Decision|null  $decision  the question is the panel's, because this was decided
     * @return Generator<int, array<string, mixed>>
     */
    public function __invoke(AnswerSlots $slots, User $user, ?AiConversation $conversation, string $question, AiProvider $provider, string $model, ?string $page = null, Consent $consent = new Consent, ?Decision $decision = null): Generator
    {
        $text = '';
        $lookedAt = [];
        $problem = null;
        $finished = false;
        $tokens = null;
        $new = $conversation === null;
        $asked = null;
        $sent = mb_strlen($question);

        try {
            $history = $conversation === null ? [] : $this->conversations->history($conversation);
            $conversation ??= $this->conversations->start($user, $question);
            $asked = $conversation->messages()->create(['role' => 'user', 'content' => $question, 'looked_at' => match (true) {
                $decision !== null => [['tool' => 'decision', 'about' => $decision->value]],
                $consent->given() !== null => [['tool' => 'explain', 'about' => $consent->given()['app'], 'allowed' => $consent->given()]],
                default => null,
            }]);

            // Says at once that something is happening; a proxy must not wait for the first word.
            yield ['type' => 'start', 'conversation' => ['id' => $conversation->id, 'title' => $conversation->title]];

            $until = microtime(true) + self::SECONDS;
            $guide = new Guide;
            $assistant = new Assistant($user, $history, $provider->kind, $page, new Toolbox($guide, $consent));
            $sent += mb_strlen($assistant->instructions()) + array_sum(array_map(fn ($m) => mb_strlen((string) $m->content), $history));
            $offered = array_map(fn (object $tool) => method_exists($tool, 'name') ? $tool->name() : '', [...$assistant->tools()]);
            $newParagraph = false;

            foreach ($assistant->stream($question, provider: $this->connection->open($provider), model: $model, timeout: self::SECONDS) as $event) {
                if ($event instanceof TextDelta && $event->delta !== '') {
                    // What it says before and after looking something up are separate paragraphs.
                    $delta = $newParagraph && $text !== '' ? "\n\n".$event->delta : $event->delta;
                    $newParagraph = false;
                    $text .= $delta;

                    yield ['type' => 'text', 'text' => $delta];
                } elseif ($event instanceof ToolCall && (in_array($event->toolCall->name, Toolbox::TOLD_AFTER, true) || ! in_array($event->toolCall->name, $offered, true))) {
                    // Told once it is done, below: it can be refused. One it does not have never is.
                    $newParagraph = true;
                } elseif ($event instanceof ToolCall) {
                    $look = ['tool' => $event->toolCall->name, 'about' => $this->about($event->toolCall->arguments)];
                    $lookedAt[] = $look;
                    $newParagraph = true;

                    yield ['type' => 'look', ...$look];
                } elseif ($event instanceof ToolResult) {
                    $sent += is_string($event->toolResult->result) ? mb_strlen($event->toolResult->result) : 0;
                } elseif ($event instanceof StreamEnd) {
                    $tokens = $event->usage->totalTokens();
                    $finished = $event->reason !== 'length';
                }

                foreach ($guide->take() as $step) {
                    $lookedAt[] = ['tool' => 'show', 'about' => $step['label'], 'step' => $step];

                    yield ['type' => 'show', 'step' => $step];
                }

                foreach ($consent->takeReads() as $look) {
                    $lookedAt[] = $look;

                    yield ['type' => 'look', ...$look];
                }

                if ($consent->wanted() !== null) {
                    // It goes on when the person has decided, with a request of its own.
                    $lookedAt[] = ['tool' => 'ask', 'about' => $consent->wanted()['app'], 'ask' => $consent->wanted()];
                    $finished = true;

                    yield ['type' => 'ask', 'ask' => $consent->wanted()];

                    break;
                }

                if (connection_aborted() === 1 || $slots->lost()) {
                    break;
                }

                if (microtime(true) > $until) {
                    $problem = __('The answer took too long and was cut short.');

                    break;
                }
            }

            // Some models point and say nothing more: then the notes are the answer.
            if (trim($text) === '' && $problem === null && ($notes = array_filter(array_column(array_column($lookedAt, 'step'), 'note'))) !== []) {
                $text = implode("\n\n", $notes);

                yield ['type' => 'text', 'text' => $text];
            }

            if (trim($text) === '' && $problem === null && $consent->wanted() === null) {
                $problem = __('The model gave no answer. Ask again, or choose another model.');
            }
        } catch (Throwable $e) {
            $problem = $this->explain($e);
        } finally {
            $answer = null;

            if (trim($text) !== '' || ($finished && $consent->wanted() !== null)) {
                $answer = $conversation?->messages()->create([
                    'role' => 'assistant',
                    'content' => $text,
                    'looked_at' => $lookedAt === [] ? null : $lookedAt,
                    'model' => $model,
                    'cut_short' => ! $finished,
                ]);
            } else {
                $asked?->delete();

                if ($new) {
                    $conversation?->delete();
                }
            }

            // The count comes with the last word. Without it, about four characters are a token.
            $this->usage->add($user, $tokens ?? ($text === '' && $lookedAt === [] ? 0 : intdiv($sent + mb_strlen($text), 4)));
            $slots->release();
        }

        if ($problem !== null) {
            yield ['type' => 'error', 'message' => $problem, 'kept' => $answer !== null];
        }

        yield ['type' => 'end', 'cut_short' => $answer !== null && ! $finished];
    }

    /** @param array<string, mixed> $arguments */
    private function about(array $arguments): string
    {
        $first = array_values($arguments)[0] ?? '';

        return is_scalar($first) ? mb_substr((string) $first, 0, 120) : '';
    }

    /** What went wrong, in our words: a provider's own can hold parts of the request. */
    private function explain(Throwable $e): string
    {
        if ($e instanceof AiProviderFailed || $e->getPrevious() instanceof AiProviderFailed) {
            return $e instanceof AiProviderFailed ? $e->getMessage() : (string) $e->getPrevious()?->getMessage();
        }

        Log::warning('The assistant could not answer', ['exception' => $e::class, 'status' => $e->getCode(), 'at' => basename($e->getFile()).':'.$e->getLine()]);

        return match (true) {
            $e instanceof InvalidApiKeyException => __('The provider did not accept this key.'),
            $e instanceof InsufficientCreditsException => __('The credit at the provider is used up.'),
            $e instanceof RateLimitedException => __('The provider is getting too many requests. Try again in a moment.'),
            $e instanceof ProviderOverloadedException, $e instanceof ProviderConnectionException => __('The provider cannot be reached right now. Try again in a moment.'),
            default => __('The provider could not answer. Try again, or choose another model.'),
        };
    }
}
