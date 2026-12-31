<?php

namespace App\Http\Controllers;

use App\Ai\AiProviderFailed;
use App\Ai\AiProviderKind;
use App\Ai\AiSettings;
use App\Ai\Conversations;
use App\Ai\ModelCatalog;
use App\Ai\TokenUsage;
use App\Alerts\WebhookGuard;
use App\Audit\AuditLogger;
use App\Models\AiProvider;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Assistant. A provider's key is write-only: tested, stored encrypted and never shown again.
 */
class AiSettingsController extends Controller
{
    public function index(AiSettings $settings, TokenUsage $usage): Response
    {
        return Inertia::render('settings/assistant', [
            'used_tokens' => $usage->thisMonth(),
            'settings' => $settings->toArray(),
            'choices' => $settings->models(),
            'providers' => AiProvider::query()->orderBy('id')->get()->map(fn (AiProvider $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'kind' => $p->kind->value,
                'kind_label' => $p->kind->label(),
                'url' => $p->url,
                'has_key' => $p->hasKey(),
                'key_readable' => ! $p->hasKey() || $p->secret() !== null,
                'models' => $p->models,
                'offered' => $p->offered,
                'checked_at' => $p->checked_at?->toIso8601String(),
            ])->values(),
            'kinds' => array_map(fn (AiProviderKind $k) => [
                'value' => $k->value,
                'label' => $k->label(),
                'needs_url' => $k->url() === null,
                'key_page' => $k->keyPage(),
            ], AiProviderKind::cases()),
            'max_providers' => AiProvider::MAX,
        ]);
    }

    public function update(Request $request, AiSettings $settings, AuditLogger $audit): RedirectResponse
    {
        $models = array_column($settings->models(), 'value');
        $tokens = ['present', 'nullable', 'integer', 'min:10000', 'max:1000000000000'];
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'default_model' => ['nullable', 'string', Rule::in($models)],
            'panel_tokens' => $tokens,
            'person_tokens' => $tokens,
            'keep_days' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        if ($data['enabled'] && $models === []) {
            throw ValidationException::withMessages(['enabled' => __('Connect a provider and choose at least one model first.')]);
        }

        $new = [
            'enabled' => (bool) $data['enabled'],
            'default_model' => $data['default_model'] ?? null,
            'panel_tokens' => $data['panel_tokens'] === null ? null : (int) $data['panel_tokens'],
            'person_tokens' => $data['person_tokens'] === null ? null : (int) $data['person_tokens'],
            'keep_days' => (int) $data['keep_days'],
        ];
        $before = $settings->toArray();
        $settings->save($new);
        $audit->record('ai.settings_changed', $request->user(), ['before' => $before, 'after' => $settings->toArray()]);

        return back()->with('status', __('Saved.'));
    }

    public function store(Request $request, ModelCatalog $catalog, AuditLogger $audit): RedirectResponse
    {
        if (AiProvider::query()->count() >= AiProvider::MAX) {
            throw ValidationException::withMessages(['name' => __('You can connect up to :max providers. Remove one first.', ['max' => AiProvider::MAX])]);
        }

        $kind = AiProviderKind::tryFrom((string) $request->input('kind'))
            ?? throw ValidationException::withMessages(['kind' => __('Choose a provider.')]);
        $data = $this->validated($request, $kind, keyRequired: $kind !== AiProviderKind::Compatible);
        $url = $kind->url() === null ? rtrim((string) $data['url'], '/') : null;
        $key = ($data['key'] ?? '') === '' ? null : $data['key'];

        $provider = AiProvider::query()->create([
            'name' => $data['name'],
            'kind' => $kind,
            'url' => $url,
            'key' => $key,
            'models' => $this->fetch($catalog, $kind, $kind->url() ?? (string) $url, $key),
            'offered' => [],
            'checked_at' => now(),
        ]);

        $audit->record('ai.provider_saved', $request->user(), $this->summary($provider) + ['created' => true, 'key_changed' => $key !== null]);

        return back()->with('status', __('Connected. Now choose which models people may use.'));
    }

    public function updateProvider(Request $request, AiProvider $aiProvider, ModelCatalog $catalog, AuditLogger $audit): RedirectResponse
    {
        $kind = $aiProvider->kind;
        $data = $this->validated($request, $kind, keyRequired: false);
        $url = $kind->url() === null ? rtrim((string) $data['url'], '/') : null;
        $key = ($data['key'] ?? '') === '' ? null : $data['key'];

        // The saved key belongs to the saved address: it is not sent to another one, or changing the
        // address would be a way to read it.
        if ($key === null && $url !== $aiProvider->url && $aiProvider->hasKey()) {
            throw ValidationException::withMessages(['key' => __('Enter the key again: the address has changed.')]);
        }

        if ($key !== null || $url !== $aiProvider->url) {
            $aiProvider->fill([
                'url' => $url,
                'key' => $key,
                'models' => $this->fetch($catalog, $kind, $kind->url() ?? (string) $url, $key),
                'checked_at' => now(),
            ]);
        }

        $aiProvider->fill(['name' => $data['name']])->save();
        $audit->record('ai.provider_saved', $request->user(), $this->summary($aiProvider) + ['key_changed' => $key !== null]);

        return back()->with('status', __('Saved.'));
    }

    /** Ask the provider for its models again, which also tests the saved key. */
    public function refresh(AiProvider $aiProvider, ModelCatalog $catalog): RedirectResponse
    {
        $key = $aiProvider->secret();

        if ($key === null && $aiProvider->hasKey()) {
            return back()->withErrors(['assistant' => __('The saved key cannot be read any more. Enter it again.')]);
        }

        try {
            $models = $catalog->fetch($aiProvider->kind, $aiProvider->address(), $key);
        } catch (AiProviderFailed $e) {
            return back()->withErrors(['assistant' => $aiProvider->name.': '.$e->getMessage()]);
        }

        $aiProvider->fill(['models' => $models, 'checked_at' => now()])->save();

        return back()->with('status', __('The key works and the list of models is up to date.'));
    }

    /** Which models people may choose. A name the provider did not list can be given too: not every server has a list. */
    public function models(Request $request, AiProvider $aiProvider, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'offered' => ['present', 'array', 'max:50'],
            'offered.*' => ['string', 'distinct', 'regex:'.ModelCatalog::MODEL_NAME],
        ], ['offered.max' => __('Choose at most :max models.', ['max' => 50]), 'offered.*.regex' => __('That does not look like the name of a model.')]);

        $before = $aiProvider->offered;
        $aiProvider->fill(['offered' => array_values($data['offered'])])->save();
        $audit->record('ai.models_changed', $request->user(), ['name' => $aiProvider->name, 'before' => $before, 'after' => $aiProvider->offered]);

        return back()->with('status', __('Saved.'));
    }

    /** Everybody's, at once. What was used this month still counts. */
    public function destroyConversations(Request $request, Conversations $conversations, AuditLogger $audit): RedirectResponse
    {
        $audit->record('ai.conversations_deleted', $request->user(), ['conversations' => $conversations->deleteAll()]);

        return back()->with('status', __('All conversations were deleted.'));
    }

    public function destroy(Request $request, AiProvider $aiProvider, AuditLogger $audit): RedirectResponse
    {
        $summary = $this->summary($aiProvider);
        $aiProvider->delete();
        $audit->record('ai.provider_removed', $request->user(), $summary);

        return back()->with('status', __('Removed, with its key.'));
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    private function fetch(ModelCatalog $catalog, AiProviderKind $kind, string $url, #[\SensitiveParameter] ?string $key): array
    {
        try {
            return $catalog->fetch($kind, $url, $key);
        } catch (AiProviderFailed $e) {
            throw ValidationException::withMessages(['key' => $e->getMessage()]);
        }
    }

    /**
     * What goes in the audit log: never the key.
     *
     * @return array<string, mixed>
     */
    private function summary(AiProvider $provider): array
    {
        return ['name' => $provider->name, 'kind' => $provider->kind->value, 'host' => (string) parse_url($provider->address(), PHP_URL_HOST)];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, AiProviderKind $kind, bool $keyRequired): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:60'],
            // It goes into a header, so nothing but printable characters.
            'key' => [$keyRequired ? 'required' : 'nullable', 'string', 'max:500', 'regex:/^[\x21-\x7e]+$/D'],
            'url' => $kind->url() !== null ? ['exclude'] : ['required', 'string', 'max:300', function (string $attribute, mixed $value, Closure $fail): void {
                if (str_contains((string) $value, '?') || app(WebhookGuard::class)->problem((string) $value) !== null) {
                    $fail(__('Use a complete https address, such as https://ai.example.com/v1. It cannot be this server itself.'));
                }
            }],
        ], ['key.regex' => __('A key has no spaces or special characters.')]);
    }
}
