import { router, useForm, usePage } from '@inertiajs/react';
import {
    ExternalLink,
    KeyRound,
    ListChecks,
    Pencil,
    Plus,
    RefreshCw,
    Sparkles,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AiSettingsController from '@/actions/App/Http/Controllers/AiSettingsController';
import { PageHeader } from '@/components/page-header';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ConfirmModal } from '@/components/ui/confirm-modal';
import { Input } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { Select } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useConfirmedAction } from '@/hooks/use-confirmed-action';
import { useT } from '@/hooks/use-t';
import AppLayout from '@/layouts/app-layout';
import { timeAgo } from '@/lib/format';
import type {
    AiKindOption,
    AiModelChoice,
    AiProviderRow,
    AiSettings,
} from '@/types';

/** Long lists (OpenRouter has hundreds) are narrowed by searching, not by scrolling. */
const SHOWN = 100;

function ProviderModal({
    provider,
    kinds,
    onClose,
    onCreated,
}: {
    provider: AiProviderRow | null;
    kinds: AiKindOption[];
    onClose: () => void;
    onCreated: (id: number) => void;
}) {
    const { t } = useT();
    const confirmed = useConfirmedAction();
    const form = useForm({
        kind: provider?.kind ?? kinds[0]?.value ?? '',
        name: provider?.name ?? kinds[0]?.label ?? '',
        url: provider?.url ?? '',
        key: '',
    });
    const kind = kinds.find((k) => k.value === form.data.kind);

    const choose = (value: string) => {
        const next = kinds.find((k) => k.value === value);
        // The name follows the provider until someone types their own.
        const untouched = kinds.some((k) => k.label === form.data.name);

        form.setData({
            ...form.data,
            kind: value,
            name:
                untouched || form.data.name === ''
                    ? (next?.label ?? '')
                    : form.data.name,
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        void confirmed.run(() => {
            if (provider) {
                form.put(AiSettingsController.updateProvider(provider.id).url, {
                    preserveScroll: true,
                    onSuccess: onClose,
                });
            } else {
                form.post(AiSettingsController.store().url, {
                    preserveScroll: true,
                    onSuccess: (page) => {
                        const rows = page.props
                            .providers as unknown as AiProviderRow[];
                        onCreated(Math.max(...rows.map((r) => r.id)));
                    },
                });
            }
        });
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={provider ? t('Edit provider') : t('Connect a provider')}
        >
            <form onSubmit={submit} className="space-y-4">
                {provider ? (
                    <p className="text-sm text-base-content/70">
                        {provider.kind_label}
                    </p>
                ) : (
                    <Select
                        label={t('Provider')}
                        value={form.data.kind}
                        onChange={(e) => choose(e.target.value)}
                        error={form.errors.kind}
                    >
                        {kinds.map((k) => (
                            <option key={k.value} value={k.value}>
                                {k.label}
                            </option>
                        ))}
                    </Select>
                )}
                <Input
                    label={t('Name')}
                    required
                    maxLength={60}
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                    error={form.errors.name}
                />
                {kind?.needs_url && (
                    <Input
                        label={t('Address')}
                        type="url"
                        required
                        spellCheck={false}
                        placeholder="https://ai.example.com/v1"
                        value={form.data.url}
                        onChange={(e) => form.setData('url', e.target.value)}
                        error={form.errors.url}
                        hint={t(
                            'The address of its API, usually ending in /v1. It must use https and cannot be this server itself.',
                        )}
                    />
                )}
                <Input
                    label={t('API key')}
                    type="password"
                    autoComplete="new-password"
                    spellCheck={false}
                    required={!provider && !kind?.needs_url}
                    value={form.data.key}
                    onChange={(e) => form.setData('key', e.target.value)}
                    error={form.errors.key}
                    hint={
                        provider?.has_key
                            ? t('A key is saved. Leave it empty to keep it.')
                            : t(
                                  'It is tested, stored encrypted on this server and never shown again.',
                              )
                    }
                />
                {kind?.key_page && (
                    <a
                        href={kind.key_page}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="link inline-flex items-center gap-1.5 text-sm link-primary"
                    >
                        {t('Make a key at the provider')}
                        <ExternalLink className="size-4" aria-hidden />
                    </a>
                )}
                <div className="flex flex-wrap justify-end gap-2">
                    <Button variant="ghost" onClick={onClose}>
                        {t('Cancel')}
                    </Button>
                    <Button type="submit" loading={form.processing}>
                        {provider ? t('Save') : t('Test and connect')}
                    </Button>
                </div>
            </form>
            {confirmed.modal}
        </Modal>
    );
}

function ModelsModal({
    provider,
    onClose,
}: {
    provider: AiProviderRow;
    onClose: () => void;
}) {
    const { t, tn } = useT();
    const confirmed = useConfirmedAction();
    const [search, setSearch] = useState('');
    const form = useForm<{ offered: string[] }>({ offered: provider.offered });
    const known = new Set(provider.models.map((m) => m.id));
    const typed = search.trim();
    const all = [
        // Chosen once, but not (or no longer) in the provider's list.
        ...[...new Set([...provider.offered, ...form.data.offered])]
            .filter((id) => !known.has(id))
            .map((id) => ({ id, label: id })),
        ...provider.models,
    ];
    const found = all.filter((m) =>
        `${m.label} ${m.id}`.toLowerCase().includes(typed.toLowerCase()),
    );
    const error = Object.values(form.errors)[0];

    const toggle = (id: string, on: boolean) =>
        form.setData(
            'offered',
            on
                ? [...form.data.offered, id]
                : form.data.offered.filter((o) => o !== id),
        );

    const save = () =>
        void confirmed.run(() =>
            form.put(AiSettingsController.models(provider.id).url, {
                preserveScroll: true,
                onSuccess: onClose,
            }),
        );

    return (
        <Modal
            open
            onClose={onClose}
            title={t('Models from :name', { name: provider.name })}
            size="lg"
            footer={
                <>
                    <Button variant="ghost" onClick={onClose}>
                        {t('Cancel')}
                    </Button>
                    <Button onClick={save} loading={form.processing}>
                        {t('Save')}
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                <p className="text-sm text-base-content/70">
                    {t(
                        'People can choose between the models you tick here. Larger models answer better and cost more.',
                    )}
                </p>
                <Input
                    label={t('Search, or type the name of a model')}
                    spellCheck={false}
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                />
                {error && <Alert variant="error">{error}</Alert>}
                <ul className="max-h-80 space-y-1 overflow-y-auto">
                    {found.slice(0, SHOWN).map((m) => (
                        <li key={m.id}>
                            <label className="flex cursor-pointer items-start gap-3 rounded-field p-2 hover:bg-base-200">
                                <input
                                    type="checkbox"
                                    className="checkbox mt-0.5 checkbox-primary"
                                    checked={form.data.offered.includes(m.id)}
                                    onChange={(e) =>
                                        toggle(m.id, e.target.checked)
                                    }
                                />
                                <span className="min-w-0 text-sm">
                                    <span className="block break-words">
                                        {m.label}
                                    </span>
                                    {m.label !== m.id && (
                                        <span className="block font-mono text-xs break-all text-base-content/60">
                                            {m.id}
                                        </span>
                                    )}
                                </span>
                            </label>
                        </li>
                    ))}
                </ul>
                {found.length > SHOWN && (
                    <p className="text-sm text-base-content/60">
                        {t('Showing the first :count. Search to find more.', {
                            count: SHOWN,
                        })}
                    </p>
                )}
                {typed !== '' && !all.some((m) => m.id === typed) && (
                    <Button
                        size="sm"
                        variant="soft"
                        onClick={() => {
                            toggle(typed, true);
                            setSearch('');
                        }}
                    >
                        <Plus className="size-4" aria-hidden />
                        {t('Add ":name"', { name: typed })}
                    </Button>
                )}
                {all.length === 0 && typed === '' && (
                    <p className="text-sm text-base-content/70">
                        {t(
                            'This provider did not list its models. Type the name of one and add it.',
                        )}
                    </p>
                )}
                <p className="text-sm text-base-content/70">
                    {tn(
                        'one::count model chosen|other::count models chosen',
                        form.data.offered.length,
                    )}
                </p>
            </div>
            {confirmed.modal}
        </Modal>
    );
}

function SettingsCard({
    settings,
    choices,
    used,
}: {
    settings: AiSettings;
    choices: AiModelChoice[];
    used: number;
}) {
    const { t, formatNumber } = useT();
    const confirmed = useConfirmedAction();
    const form = useForm({
        enabled: settings.enabled,
        default_model: settings.default_model ?? '',
        panel_tokens: settings.panel_tokens?.toString() ?? '',
        person_tokens: settings.person_tokens?.toString() ?? '',
        keep_days: settings.keep_days.toString(),
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        void confirmed.run(() =>
            form.put(AiSettingsController.update().url, {
                preserveScroll: true,
            }),
        );
    };

    return (
        <Card
            data-guide="assistant.limits"
            title={t('Use and limits')}
            description={t('Used this month: :tokens tokens', {
                tokens: formatNumber(used),
            })}
        >
            <form onSubmit={submit} className="space-y-4">
                <div className="flex items-center justify-between gap-3">
                    <span className="text-sm font-medium">
                        {t('Assistant switched on')}
                    </span>
                    <Switch
                        label={t('Assistant switched on')}
                        checked={form.data.enabled}
                        disabled={choices.length === 0 && !form.data.enabled}
                        onCheckedChange={(on) => form.setData('enabled', on)}
                    />
                </div>
                {form.errors.enabled && (
                    <p className="text-sm text-error">{form.errors.enabled}</p>
                )}
                {choices.length === 0 ? (
                    <p className="text-sm text-base-content/70">
                        {t(
                            'Connect a provider and choose at least one model first.',
                        )}
                    </p>
                ) : (
                    <Select
                        label={t('Model to start with')}
                        value={form.data.default_model}
                        onChange={(e) =>
                            form.setData('default_model', e.target.value)
                        }
                        error={form.errors.default_model}
                    >
                        {choices.map((c) => (
                            <option key={c.value} value={c.value}>
                                {c.label} ({c.provider})
                            </option>
                        ))}
                    </Select>
                )}
                <Input
                    label={t('Tokens per month, everyone together')}
                    type="number"
                    min={10000}
                    value={form.data.panel_tokens}
                    onChange={(e) =>
                        form.setData('panel_tokens', e.target.value)
                    }
                    error={form.errors.panel_tokens}
                    hint={t('Leave it empty for no limit.')}
                />
                <Input
                    label={t('Tokens per month, each person')}
                    type="number"
                    min={10000}
                    value={form.data.person_tokens}
                    onChange={(e) =>
                        form.setData('person_tokens', e.target.value)
                    }
                    error={form.errors.person_tokens}
                    hint={t(
                        'Leave it empty for no limit. A token is about four letters; a question with its answer often takes several thousand.',
                    )}
                />
                <Input
                    label={t('Days to keep conversations')}
                    type="number"
                    min={1}
                    max={365}
                    required
                    value={form.data.keep_days}
                    onChange={(e) => form.setData('keep_days', e.target.value)}
                    error={form.errors.keep_days}
                />
                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing}>
                        {t('Save')}
                    </Button>
                </div>
            </form>
            {confirmed.modal}
        </Card>
    );
}

export default function Assistant({
    settings,
    used_tokens,
    choices,
    providers,
    kinds,
    max_providers,
}: {
    settings: AiSettings;
    used_tokens: number;
    choices: AiModelChoice[];
    providers: AiProviderRow[];
    kinds: AiKindOption[];
    max_providers: number;
}) {
    const { t, tn } = useT();
    const { errors } = usePage().props;
    const confirmed = useConfirmedAction();
    const [editing, setEditing] = useState<AiProviderRow | 'new' | null>(null);
    const [choosing, setChoosing] = useState<number | null>(null);
    const [removing, setRemoving] = useState<AiProviderRow | null>(null);
    const [testing, setTesting] = useState<number | null>(null);
    const [clearing, setClearing] = useState(false);
    const full = providers.length >= max_providers;
    const chosen = providers.find((p) => p.id === choosing);

    const refresh = (provider: AiProviderRow) => {
        setTesting(provider.id);
        router.post(
            AiSettingsController.refresh(provider.id),
            {},
            { preserveScroll: true, onFinish: () => setTesting(null) },
        );
    };

    const remove = () => {
        const provider = removing;
        setRemoving(null);
        if (!provider) return;
        void confirmed.run(() =>
            router.delete(AiSettingsController.destroy(provider.id), {
                preserveScroll: true,
            }),
        );
    };

    return (
        <AppLayout title={t('Assistant')}>
            <PageHeader
                title={t('Assistant')}
                description={t(
                    'Connect an AI provider with your own key to ask questions about this server.',
                )}
            />
            <div className="grid items-start gap-6 xl:grid-cols-3">
                <div className="min-w-0 space-y-6 xl:col-span-2">
                    <Card
                        data-guide="assistant.providers"
                        title={t('Providers')}
                        description={t(
                            'Keys are stored encrypted on this server and never shown again.',
                        )}
                        actions={
                            <Button
                                onClick={() => setEditing('new')}
                                disabled={full}
                            >
                                <Plus className="size-4" aria-hidden />
                                {t('Connect a provider')}
                            </Button>
                        }
                    >
                        {errors.assistant && (
                            <Alert variant="error">{errors.assistant}</Alert>
                        )}
                        {full && (
                            <p className="text-sm text-base-content/70">
                                {t(
                                    'You can connect up to :max providers. Remove one first.',
                                    { max: max_providers },
                                )}
                            </p>
                        )}
                        {providers.length === 0 ? (
                            <div className="flex flex-col items-center gap-3 rounded-box border-2 border-dashed border-base-300 p-8 text-center">
                                <Sparkles
                                    className="size-8 text-base-content/60"
                                    aria-hidden
                                />
                                <p className="text-sm text-base-content/70">
                                    {t(
                                        'No provider is connected yet, so nothing is sent anywhere.',
                                    )}
                                </p>
                            </div>
                        ) : (
                            <ul className="space-y-3">
                                {providers.map((provider) => (
                                    <li
                                        key={provider.id}
                                        className="space-y-3 rounded-box border border-base-300 p-4"
                                    >
                                        <div className="flex items-start gap-3">
                                            <KeyRound
                                                className="mt-0.5 size-5 shrink-0 text-base-content/70"
                                                aria-hidden
                                            />
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate font-medium">
                                                    {provider.name}
                                                </p>
                                                <p className="truncate text-sm text-base-content/60">
                                                    {provider.url ??
                                                        provider.kind_label}
                                                </p>
                                                <p className="text-sm text-base-content/60">
                                                    {tn(
                                                        'one::count model chosen|other::count models chosen',
                                                        provider.offered.length,
                                                    )}
                                                    {provider.checked_at && (
                                                        <>
                                                            {' · '}
                                                            {t('Tested :ago', {
                                                                ago: timeAgo(
                                                                    provider.checked_at,
                                                                ),
                                                            })}
                                                        </>
                                                    )}
                                                </p>
                                            </div>
                                        </div>
                                        {!provider.key_readable && (
                                            <Alert variant="error">
                                                {t(
                                                    'The saved key cannot be read any more. Enter it again.',
                                                )}
                                            </Alert>
                                        )}
                                        <div className="flex flex-wrap justify-end gap-2">
                                            <Button
                                                size="sm"
                                                variant={
                                                    provider.offered.length ===
                                                    0
                                                        ? 'primary'
                                                        : 'soft'
                                                }
                                                onClick={() =>
                                                    setChoosing(provider.id)
                                                }
                                            >
                                                <ListChecks
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                                {t('Choose models')}
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="soft"
                                                loading={
                                                    testing === provider.id
                                                }
                                                onClick={() =>
                                                    refresh(provider)
                                                }
                                            >
                                                <RefreshCw
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                                {t('Test')}
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="soft"
                                                onClick={() =>
                                                    setEditing(provider)
                                                }
                                            >
                                                <Pencil
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                                {t('Edit')}
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                onClick={() =>
                                                    setRemoving(provider)
                                                }
                                            >
                                                <Trash2
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                                {t('Remove')}
                                            </Button>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>
                    <Card title={t('Good to know')}>
                        <ul className="list-disc space-y-2 pl-5 text-sm text-base-content/70">
                            <li>
                                {t(
                                    'Questions, and what is needed from the panel to answer them, are sent to the provider of the chosen model. Its own terms apply to that data.',
                                )}
                            </li>
                            <li>
                                {t(
                                    'That can be names and states of apps, domains, databases and backups, error messages, and how busy the server is, as far as the person asking may see them. Never passwords, keys or the values of variables.',
                                )}
                            </li>
                            <li>
                                {t(
                                    'Logs, code and files in volumes are read only after the person says yes, once or for one chat. Passwords and keys that are recognised are hidden first, but there can be other private data in them. Each time is in the audit log.',
                                )}
                            </li>
                            <li>
                                {t(
                                    'The provider bills you for what is used. Set a spending limit there too: the limits here count tokens, not money.',
                                )}
                            </li>
                            <li>
                                {t(
                                    'Use a key made only for this panel, so you can withdraw it without breaking anything else.',
                                )}
                            </li>
                        </ul>
                    </Card>
                </div>
                <div className="min-w-0 space-y-6">
                    <SettingsCard
                        // Starts again when the saved settings change, such as when the default model is gone.
                        key={JSON.stringify(settings)}
                        settings={settings}
                        choices={choices}
                        used={used_tokens}
                    />
                    <Card title={t('Conversations')}>
                        <p className="text-sm text-base-content/70">
                            {t(
                                "Each person sees only their own. They are stored encrypted, apart from the panel's backups.",
                            )}
                        </p>
                        <div className="flex justify-end">
                            <Button
                                variant="soft"
                                onClick={() => setClearing(true)}
                            >
                                <Trash2 className="size-4" aria-hidden />
                                {t('Delete all conversations')}
                            </Button>
                        </div>
                    </Card>
                </div>
            </div>
            {editing !== null && (
                <ProviderModal
                    key={editing === 'new' ? 'new' : editing.id}
                    provider={editing === 'new' ? null : editing}
                    kinds={kinds}
                    onClose={() => setEditing(null)}
                    onCreated={(id) => {
                        setEditing(null);
                        setChoosing(id);
                    }}
                />
            )}
            {chosen && (
                <ModelsModal
                    key={chosen.id}
                    provider={chosen}
                    onClose={() => setChoosing(null)}
                />
            )}
            <ConfirmModal
                open={removing !== null}
                title={t('Remove this provider?')}
                confirmLabel={t('Remove')}
                onConfirm={remove}
                onClose={() => setRemoving(null)}
            >
                {t(
                    'Its key is deleted from this server and its models can no longer be used. The key itself stays valid until you withdraw it at the provider.',
                )}
            </ConfirmModal>
            <ConfirmModal
                open={clearing}
                title={t('Delete all conversations?')}
                confirmLabel={t('Delete')}
                onConfirm={() => {
                    setClearing(false);
                    void confirmed.run(() =>
                        router.delete(
                            AiSettingsController.destroyConversations(),
                            { preserveScroll: true },
                        ),
                    );
                }}
                onClose={() => setClearing(false)}
            >
                {t(
                    'The conversations of everyone who uses the assistant are deleted. This cannot be undone.',
                )}
            </ConfirmModal>
            {confirmed.modal}
        </AppLayout>
    );
}
