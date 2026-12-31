<?php

namespace App\Ai;

use App\Models\AiProvider;
use App\Models\Setting;

/**
 * Whether the assistant is on, which models people may choose and how much may be used. Limits are
 * in tokens, because providers do not all say what a request cost; null means no limit.
 */
class AiSettings
{
    private const KEY = 'ai.settings';

    public const KEEP_DAYS = 30;

    public const PANEL_TOKENS = 5_000_000;

    public const PERSON_TOKENS = 1_000_000;

    /**
     * @return array{enabled: bool, default_model: string|null, panel_tokens: int|null, person_tokens: int|null, keep_days: int}
     */
    public function toArray(): array
    {
        $stored = json_decode((string) Setting::read(self::KEY), true);
        $d = is_array($stored) ? $stored : [];

        return [
            'enabled' => (bool) ($d['enabled'] ?? false),
            'default_model' => $this->defaultModel($d['default_model'] ?? null),
            'panel_tokens' => array_key_exists('panel_tokens', $d) ? $d['panel_tokens'] : self::PANEL_TOKENS,
            'person_tokens' => array_key_exists('person_tokens', $d) ? $d['person_tokens'] : self::PERSON_TOKENS,
            'keep_days' => (int) ($d['keep_days'] ?? self::KEEP_DAYS),
        ];
    }

    /**
     * @param  array{enabled: bool, default_model: string|null, panel_tokens: int|null, person_tokens: int|null, keep_days: int}  $settings
     */
    public function save(array $settings): void
    {
        Setting::write(self::KEY, (string) json_encode($settings));
    }

    /** Switched on, and with a model to answer. */
    public function available(): bool
    {
        return $this->toArray()['enabled'] && $this->models() !== [];
    }

    /**
     * The models people may choose. The value names the provider too: two can have the same model.
     *
     * @return list<array{value: string, label: string, provider: string}>
     */
    public function models(): array
    {
        $out = [];

        foreach (AiProvider::query()->orderBy('id')->get() as $provider) {
            $labels = array_column($provider->models, 'label', 'id');

            foreach ($provider->offered as $id) {
                $out[] = ['value' => $provider->id.':'.$id, 'label' => $labels[$id] ?? $id, 'provider' => $provider->name];
            }
        }

        return $out;
    }

    /** The chosen one while it is still offered, else the first. */
    private function defaultModel(mixed $stored): ?string
    {
        $values = array_column($this->models(), 'value');

        return in_array($stored, $values, true) ? $stored : ($values[0] ?? null);
    }
}
