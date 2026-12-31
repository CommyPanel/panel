export type AiModel = { id: string; label: string };

export type AiProviderRow = {
    id: number;
    name: string;
    kind: string;
    kind_label: string;
    url: string | null;
    has_key: boolean;
    /** False when the key was saved with another APP_KEY and has to be entered again. */
    key_readable: boolean;
    models: AiModel[];
    offered: string[];
    checked_at: string | null;
};

export type AiKindOption = {
    value: string;
    label: string;
    needs_url: boolean;
    key_page: string | null;
};

export type AiModelChoice = { value: string; label: string; provider: string };

export type AiSettings = {
    enabled: boolean;
    default_model: string | null;
    /** Null means no limit. */
    panel_tokens: number | null;
    person_tokens: number | null;
    keep_days: number;
};
