<?php

namespace App\Ai;

use App\Alerts\AlertFailed;
use App\Alerts\WebhookGuard;
use App\Models\AiProvider;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AiManager;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Hands a provider with its key to the AI package for this request only. Nothing is read from
 * config or the environment.
 */
class ProviderConnection
{
    /** How long a provider may say nothing. Models that think first can be silent for a while. */
    public const SILENCE = 100;

    public function __construct(private readonly AiManager $ai, private readonly WebhookGuard $guard) {}

    /**
     * The name to use the provider by.
     *
     * @throws AiProviderFailed
     */
    public function open(AiProvider $provider): string
    {
        $key = $provider->secret();

        if ($key === null && $provider->hasKey()) {
            throw new AiProviderFailed(__('The saved key cannot be read any more. Enter it again.'));
        }

        $this->guard($provider->address());

        return $this->ai->build([
            'name' => 'commypanel_'.$provider->id,
            'driver' => match ($provider->kind) {
                AiProviderKind::Compatible => 'openai-compatible',
                default => $provider->kind->value,
            },
            'key' => $key,
            'url' => $provider->address(),
            // OpenAI keeps answers for 30 days unless it is told not to.
            'store' => false,
        ])->name();
    }

    /**
     * The address is looked up and checked right before it is used, and an answer that points
     * somewhere else is refused, so the key and the conversation go nowhere but to the provider.
     *
     * A streamed answer cannot be tied to the address that was checked, as other calls are. A
     * name that changes to an address inside this network in between still gets nothing: the
     * certificate there would have to be valid for the provider's name, and that is always checked.
     *
     * @throws AiProviderFailed
     */
    private function guard(string $url): void
    {
        try {
            $this->guard->pin($url);
        } catch (AlertFailed) {
            throw new AiProviderFailed(__('The address was not found, or it points at this server, which is not allowed.'));
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        Http::globalMiddleware(fn (callable $next) => function (RequestInterface $request, array $options) use ($next, $host) {
            if (strtolower($request->getUri()->getHost()) !== $host) {
                return $next($request, $options);
            }

            return $next($request, [...$options, 'read_timeout' => self::SILENCE])->then(function (ResponseInterface $response) {
                if ($response->getStatusCode() >= 300 && $response->getStatusCode() < 400) {
                    throw new AiProviderFailed(__('The provider\'s answer was not understood. Check the address.'));
                }

                return $response;
            });
        });
    }
}
