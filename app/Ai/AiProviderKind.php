<?php

namespace App\Ai;

/** A service the assistant can use. */
enum AiProviderKind: string
{
    case Anthropic = 'anthropic';
    case OpenAi = 'openai';
    case Gemini = 'gemini';
    case Mistral = 'mistral';
    case OpenRouter = 'openrouter';
    /** Anything that speaks OpenAI's API, at an address the person gives. */
    case Compatible = 'compatible';

    public function label(): string
    {
        return match ($this) {
            self::Anthropic => 'Anthropic (Claude)',
            self::OpenAi => 'OpenAI (GPT)',
            self::Gemini => 'Google Gemini',
            self::Mistral => 'Mistral',
            self::OpenRouter => 'OpenRouter',
            self::Compatible => __('OpenAI-compatible address'),
        };
    }

    /** The fixed address of its API, or null when the person gives it. */
    public function url(): ?string
    {
        return match ($this) {
            self::Anthropic => 'https://api.anthropic.com/v1',
            self::OpenAi => 'https://api.openai.com/v1',
            self::Gemini => 'https://generativelanguage.googleapis.com/v1beta',
            self::Mistral => 'https://api.mistral.ai/v1',
            self::OpenRouter => 'https://openrouter.ai/api/v1',
            self::Compatible => null,
        };
    }

    /** Where a person makes a key. */
    public function keyPage(): ?string
    {
        return match ($this) {
            self::Anthropic => 'https://platform.claude.com/settings/keys',
            self::OpenAi => 'https://platform.openai.com/api-keys',
            self::Gemini => 'https://aistudio.google.com/apikey',
            self::Mistral => 'https://console.mistral.ai/api-keys',
            self::OpenRouter => 'https://openrouter.ai/settings/keys',
            self::Compatible => null,
        };
    }

    /**
     * How a request says who it is.
     *
     * @return array<string, string>
     */
    public function headers(#[\SensitiveParameter] ?string $key): array
    {
        if ($key === null || $key === '') {
            return [];
        }

        return match ($this) {
            self::Anthropic => ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'],
            self::Gemini => ['x-goog-api-key' => $key],
            default => ['Authorization' => 'Bearer '.$key],
        };
    }
}
