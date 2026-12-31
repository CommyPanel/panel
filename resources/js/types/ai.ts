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

/** A place the assistant points to. The server makes the address; the note is the model's. */
export type GuideStep = {
    /** The `data-guide` of the element. */
    target: string;
    url: string;
    label: string;
    note: string;
};

export type AiLook = {
    tool: string;
    about: string;
    step?: GuideStep;
    ask?: AiAsk;
};

/** Something the assistant may only read after a yes. */
export type AiAsk = {
    kind: 'build_log' | 'app_log' | 'code' | 'volume_files';
    app: string;
    number: number | null;
};

export type AiDecision = 'once' | 'chat' | 'no';

export type AiChatMessage = {
    id: number | string;
    role: 'user' | 'assistant';
    content: string;
    looked_at: AiLook[];
    /** It ended before the answer was finished. */
    cut_short: boolean;
};

export type AiConversationRow = {
    id: string;
    title: string;
    updated_at: string | null;
};
