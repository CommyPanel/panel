<?php

namespace App\Ai;

use App\Alerts\AlertFailed;
use App\Alerts\WebhookGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Asks a provider which models a key may use, which is also the test of the key. The answer is
 * untrusted: only names that look like model names are kept, and only so many.
 */
class ModelCatalog
{
    public const MODEL_NAME = '/^[A-Za-z0-9][A-Za-z0-9._:\/@+-]{0,149}$/D';

    private const MOST = 1000;

    /** OpenAI lists everything it has, without saying what can hold a conversation. */
    private const NOT_CHAT = '/embed|whisper|tts|dall-e|image|moderation|realtime|audio|transcribe|sora|davinci|babbage|instruct|rerank/i';

    public function __construct(private readonly WebhookGuard $guard) {}

    /**
     * The models, in the provider's order for the ones that sort by date and by name otherwise.
     * Empty when the address answers but has no list, which some compatible servers do not have.
     *
     * @return list<array{id: string, label: string}>
     *
     * @throws AiProviderFailed
     */
    public function fetch(AiProviderKind $kind, string $url, #[\SensitiveParameter] ?string $key): array
    {
        $url = rtrim($url, '/');

        // OpenRouter shows its models to everybody, so the list does not say whether the key works.
        if ($kind === AiProviderKind::OpenRouter) {
            $this->check($this->get($kind, $url.'/key', $key));
        }

        $response = $this->get($kind, $url.'/models'.match ($kind) {
            AiProviderKind::Anthropic => '?limit=1000',
            AiProviderKind::Gemini => '?pageSize=1000',
            default => '',
        }, $key);

        if ($kind === AiProviderKind::Compatible && in_array($response->status(), [404, 405, 501], true)) {
            return [];
        }

        $this->check($response);

        $rows = $response->json($kind === AiProviderKind::Gemini ? 'models' : 'data');

        if (! is_array($rows)) {
            if ($kind === AiProviderKind::Compatible && is_array($response->json())) {
                return [];
            }

            throw new AiProviderFailed(__('The provider\'s answer was not understood. Check the address.'));
        }

        $models = [];

        foreach ($rows as $row) {
            if (is_array($row) && ($model = $this->model($kind, $row)) !== null) {
                $models[$model['id']] = $model;
            }

            if (count($models) >= self::MOST) {
                break;
            }
        }

        $models = array_values($models);

        // Anthropic lists the newest first already.
        if ($kind !== AiProviderKind::Anthropic) {
            usort($models, fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']));
        }

        return $models;
    }

    /**
     * @param  array<mixed>  $row
     * @return array{id: string, label: string}|null
     */
    private function model(AiProviderKind $kind, array $row): ?array
    {
        $id = $kind === AiProviderKind::Gemini ? Str::after((string) $this->text($row['name'] ?? null), 'models/') : $this->text($row['id'] ?? null);

        if ($id === null || preg_match(self::MODEL_NAME, $id) !== 1) {
            return null;
        }

        // The assistant works through tools, so a model that cannot hold a conversation or call them is no use.
        $usable = match ($kind) {
            AiProviderKind::OpenAi => preg_match(self::NOT_CHAT, $id) !== 1,
            AiProviderKind::Gemini => in_array('generateContent', (array) ($row['supportedGenerationMethods'] ?? []), true) && preg_match(self::NOT_CHAT, $id) !== 1,
            AiProviderKind::Mistral => (bool) data_get($row, 'capabilities.completion_chat', true) && (bool) data_get($row, 'capabilities.function_calling', true),
            // Its ":batch" variants answer later, not in a conversation.
            AiProviderKind::OpenRouter => in_array('tools', (array) ($row['supported_parameters'] ?? []), true) && ! str_ends_with($id, ':batch'),
            default => true,
        };

        if (! $usable) {
            return null;
        }

        $label = $this->text($row[match ($kind) {
            AiProviderKind::Anthropic => 'display_name',
            AiProviderKind::Gemini => 'displayName',
            default => 'name',
        }] ?? null);
        $label = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $label ?? ''));

        return ['id' => $id, 'label' => $label === '' ? $id : Str::limit($label, 100)];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @throws AiProviderFailed
     */
    private function get(AiProviderKind $kind, string $url, #[\SensitiveParameter] ?string $key): Response
    {
        try {
            return Http::withoutRedirecting()
                ->connectTimeout(10)
                ->timeout(20)
                ->withOptions(['curl' => [CURLOPT_RESOLVE => [$this->guard->pin($url)]]])
                ->withHeaders(['User-Agent' => 'CommyPanel/'.config('commypanel.version', 'dev'), ...$kind->headers($key)])
                ->acceptJson()
                ->get($url);
        } catch (AlertFailed) {
            throw new AiProviderFailed(__('The address was not found, or it points at this server, which is not allowed.'));
        } catch (ConnectionException) {
            throw new AiProviderFailed(__('The provider could not be reached. Check the address and try again.'));
        }
    }

    /**
     * @throws AiProviderFailed
     */
    private function check(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        // Gemini answers 400 to a key it does not know.
        throw new AiProviderFailed(match (true) {
            in_array($response->status(), [401, 403], true), $response->json('error.details.0.reason') === 'API_KEY_INVALID' => __('The provider did not accept this key.'),
            $response->status() === 429 => __('The provider says there were too many requests or the credit is used up.'),
            default => __('The provider answered with an error (HTTP :status).', ['status' => $response->status()]),
        });
    }
}
