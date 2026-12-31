import { usePage } from '@inertiajs/react';
import {
    ArrowUp,
    BookOpen,
    ChevronDown,
    History,
    MousePointerClick,
    Search,
    Sparkles,
    Square,
    SquarePen,
    Trash2,
    X,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent, KeyboardEvent } from 'react';
import AssistantController from '@/actions/App/Http/Controllers/AssistantController';
import { Consent, Decided } from '@/components/assistant/consent';
import { GuideHost } from '@/components/assistant/guide-host';
import { Markdown } from '@/components/assistant/markdown';
import { ModelPicker } from '@/components/assistant/model-picker';
import { Overlay } from '@/components/assistant/overlay';
import { ResizeHandle } from '@/components/assistant/resize-handle';
import { Alert } from '@/components/ui/alert';
import { useAssistantOpen } from '@/hooks/use-assistant-open';
import { useT } from '@/hooks/use-t';
import { askAssistant } from '@/lib/ask-assistant';
import { explainTaken, explainWanted, useExplain } from '@/lib/explain';
import { timeAgo } from '@/lib/format';
import { addStep, startGuide } from '@/lib/guide';
import { jsonHeaders } from '@/lib/post-json';
import { cn } from '@/lib/utils';
import type {
    AiChatMessage,
    AiConversationRow,
    AiDecision,
    AiLook,
    AiModelChoice,
    GuideStep,
} from '@/types';

const MODEL_KEY = 'commypanel-assistant-model';
const CONVERSATION_KEY = 'commypanel-assistant-conversation';

function remember(storage: 'local' | 'session', key: string, value: string) {
    try {
        (storage === 'local' ? localStorage : sessionStorage).setItem(
            key,
            value,
        );
    } catch {
        // Only a convenience.
    }
}

function recall(storage: 'local' | 'session', key: string): string {
    try {
        return (
            (storage === 'local' ? localStorage : sessionStorage).getItem(
                key,
            ) ?? ''
        );
    } catch {
        return '';
    }
}

async function getJson<T>(url: string): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: jsonHeaders(),
    });

    if (!response.ok) throw new Error(String(response.status));

    return (await response.json()) as T;
}

type Overview = {
    models: AiModelChoice[];
    default_model: string | null;
    conversations: AiConversationRow[];
};

/** What was looked at, in words. */
function LookText({ look: { tool, about } }: { look: AiLook }) {
    const { t } = useT();

    switch (tool) {
        case 'search_docs':
            return t('Searched the documentation for “:query”', {
                query: about,
            });
        case 'list_apps':
            return t('Looked at the apps');
        case 'show_app':
            return t('Looked at the app :app', { app: about });
        case 'app_health':
            return t('Looked at how :app is doing', { app: about });
        case 'variable_names':
            return t('Looked at the names of the variables of :app', {
                app: about,
            });
        case 'list_domains':
            return t('Looked at the domains');
        case 'list_databases':
            return t('Looked at the databases');
        case 'server_state':
            return t('Looked at the server');
        case 'list_backups':
            return t('Looked at the backups');
        case 'read_build_log':
            return t('Read the log of the deployment :deployment', {
                deployment: about,
            });
        case 'read_app_log':
            return t('Read the log of :app', { app: about });
        case 'list_code':
            return t('Looked at the files in the code of :app', { app: about });
        case 'search_code':
            return t('Searched the code for “:text”', { text: about });
        case 'list_volume_files':
            return t('Looked at the files in the volumes of :app', {
                app: about,
            });
        case 'read_code':
        case 'read_volume_file':
            return t('Read the file :file', { file: about });
        default:
            return tool;
    }
}

/** Shown one by one while it works, and as one line once there is an answer to read. */
function LookedAt({ looks, working }: { looks: AiLook[]; working: boolean }) {
    const { tn } = useT();
    const [open, setOpen] = useState(false);
    const folds = !working && looks.length > 1;

    return (
        <div className="space-y-2 text-xs text-base-content/60">
            {folds && (
                <button
                    type="button"
                    aria-expanded={open}
                    className="flex cursor-pointer items-center gap-2 hover:text-base-content"
                    onClick={() => setOpen(!open)}
                >
                    <Search className="size-3.5 shrink-0" aria-hidden />
                    {tn(
                        'one:Looked at :count thing|other:Looked at :count things',
                        looks.length,
                    )}
                    <ChevronDown
                        className={cn(
                            'size-3.5 shrink-0 transition-transform',
                            open && 'rotate-180',
                        )}
                        aria-hidden
                    />
                </button>
            )}
            {(!folds || open) && (
                <ul className={cn('space-y-1', folds && 'pl-5.5')}>
                    {looks.map((look, i) => (
                        <li key={i} className="flex items-start gap-2">
                            {!folds &&
                                (look.tool === 'search_docs' ? (
                                    <BookOpen
                                        className="mt-0.5 size-3.5 shrink-0"
                                        aria-hidden
                                    />
                                ) : (
                                    <Search
                                        className="mt-0.5 size-3.5 shrink-0"
                                        aria-hidden
                                    />
                                ))}
                            <span className="min-w-0 break-words">
                                <LookText look={look} />
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/** The places an answer pointed to, to see them again. */
function Places({ id, steps }: { id: string; steps: GuideStep[] }) {
    const { t } = useT();

    return (
        <ul className="flex flex-wrap gap-2">
            {steps.map((step, i) => (
                <li key={i} className="max-w-full min-w-0">
                    <button
                        type="button"
                        className="btn max-w-full btn-soft btn-xs btn-primary"
                        aria-label={t('Show :name on the page', {
                            name: step.label,
                        })}
                        title={t('Show it on the page')}
                        onClick={() => startGuide(id, steps, i)}
                    >
                        <MousePointerClick
                            className="size-3.5 shrink-0"
                            aria-hidden
                        />
                        <span className="truncate">
                            {steps.length > 1
                                ? `${i + 1}. ${step.label}`
                                : step.label}
                        </span>
                    </button>
                </li>
            ))}
        </ul>
    );
}

const lookups = (m: AiChatMessage) =>
    m.looked_at.filter((l) => !l.step && !l.ask);
const decided = (m: AiChatMessage) =>
    m.looked_at.find((l) => l.tool === 'decision')?.about;
const places = (m: AiChatMessage) =>
    m.looked_at.flatMap((l) => (l.step ? [l.step] : []));

function Chat({ onClose }: { onClose: () => void }) {
    const { t } = useT();
    const [overview, setOverview] = useState<Overview | null>(null);
    const [model, setModel] = useState('');
    const [conversation, setConversation] = useState<string | null>(null);
    const [messages, setMessages] = useState<AiChatMessage[]>([]);
    const [question, setQuestion] = useState('');
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const [view, setView] = useState<'chat' | 'chats' | 'models'>('chat');
    const running = useRef<AbortController | null>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLTextAreaElement>(null);
    // Follows the answer down, until the person scrolls up to read.
    const following = useRef(true);

    const load = () =>
        getJson<Overview>(AssistantController.index().url).then((data) => {
            setOverview(data);
            // The chosen one may have been taken off the list in the meantime.
            setModel((now) =>
                now === '' || data.models.some((m) => m.value === now)
                    ? now
                    : (data.default_model ?? ''),
            );

            return data;
        });

    const openConversation = (id: string) => {
        running.current?.abort();
        setView('chat');
        setProblem(null);

        return getJson<{ id: string; messages: AiChatMessage[] }>(
            AssistantController.show(id).url,
        ).then((data) => {
            following.current = true;
            setConversation(data.id);
            setMessages(data.messages);
            remember('session', CONVERSATION_KEY, data.id);
        });
    };

    useEffect(() => {
        load()
            .then((data) => {
                const saved = recall('local', MODEL_KEY);
                setModel(
                    data.models.some((m) => m.value === saved)
                        ? saved
                        : (data.default_model ?? ''),
                );

                const last = recall('session', CONVERSATION_KEY);

                if (
                    last &&
                    !explainWanted() &&
                    data.conversations.some((c) => c.id === last)
                ) {
                    return openConversation(last);
                }
            })
            .catch(() => setProblem(t('The assistant could not be loaded.')));
        input.current?.focus();

        return () => running.current?.abort();
        // Once, when the chat is opened for the first time.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        const box = scroller.current;
        if (box && following.current) box.scrollTop = box.scrollHeight;
    }, [messages, problem]);

    // Whatever was lying over the chat is gone: on with typing.
    const covered = useRef(false);
    useEffect(() => {
        if (view === 'chat' && covered.current) input.current?.focus();
        covered.current = view !== 'chat';
    }, [view]);

    const startNew = () => {
        running.current?.abort();
        setConversation(null);
        setMessages([]);
        setProblem(null);
        setView('chat');
        remember('session', CONVERSATION_KEY, '');
        input.current?.focus();
    };

    const remove = async (id: string) => {
        const response = await fetch(AssistantController.destroy(id).url, {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: jsonHeaders(),
        });

        if (!response.ok) {
            setView('chat');
            setProblem(
                t('Request failed (:status)', { status: response.status }),
            );
            return;
        }

        if (id === conversation) {
            running.current?.abort();
            setConversation(null);
            setMessages([]);
            remember('session', CONVERSATION_KEY, '');
        }

        await load().catch(() => {});
    };

    const ask = async (
        text: string,
        more: {
            decision?: AiDecision;
            explain?: { app: string; deployment: number };
            /** Not in the chat that is open. */
            fresh?: boolean;
        } = {},
    ) => {
        const asked = text.trim();
        const { decision } = more;
        const chat = more.fresh ? null : conversation;
        if ((asked === '' && !decision) || model === '') return;
        if (busy && !more.fresh) return;

        const controller = new AbortController();
        const answerId = `answer-${Date.now()}`;
        let wrote = false;

        // Pieces that arrive after another conversation was opened belong to nobody any more.
        const change = (edit: (answer: AiChatMessage) => AiChatMessage) => {
            if (controller.signal.aborted) return;
            setMessages((all) =>
                all.map((m) => (m.id === answerId ? edit(m) : m)),
            );
        };
        // A question without an answer goes back into the box.
        const undo = () => {
            setMessages((all) =>
                all.filter(
                    (m) => m.id !== answerId && m.id !== `q-${answerId}`,
                ),
            );
            if (!more.explain) {
                setQuestion((now) => (now === '' ? asked : now));
            }
        };

        running.current?.abort();
        running.current = controller;
        following.current = true;
        setBusy(true);
        setProblem(null);
        if (!decision && !more.explain) setQuestion('');
        if (more.fresh) {
            setConversation(null);
            setView('chat');
        }
        setMessages((all) => [
            ...(more.fresh ? [] : all),
            {
                id: `q-${answerId}`,
                role: 'user',
                content: asked,
                looked_at: decision
                    ? [{ tool: 'decision', about: decision }]
                    : [],
                cut_short: false,
            },
            {
                id: answerId,
                role: 'assistant',
                content: '',
                looked_at: [],
                cut_short: false,
            },
        ]);

        try {
            await askAssistant(
                {
                    ...(decision ? { decision } : { question: asked }),
                    ...(more.explain ? { explain: more.explain } : {}),
                    model,
                    conversation: chat,
                    page: window.location.pathname,
                },
                controller.signal,
                (event) => {
                    if (controller.signal.aborted) return;

                    if (event.type === 'start') {
                        setConversation(event.conversation.id);
                        remember(
                            'session',
                            CONVERSATION_KEY,
                            event.conversation.id,
                        );
                    } else if (event.type === 'text') {
                        wrote = true;
                        change((m) => ({
                            ...m,
                            content: m.content + event.text,
                        }));
                    } else if (event.type === 'look') {
                        change((m) => ({
                            ...m,
                            looked_at: [
                                ...m.looked_at,
                                { tool: event.tool, about: event.about },
                            ],
                        }));
                    } else if (event.type === 'show') {
                        change((m) => ({
                            ...m,
                            looked_at: [
                                ...m.looked_at,
                                {
                                    tool: 'show',
                                    about: event.step.label,
                                    step: event.step,
                                },
                            ],
                        }));
                        addStep(answerId, event.step);
                    } else if (event.type === 'ask') {
                        change((m) => ({
                            ...m,
                            looked_at: [
                                ...m.looked_at,
                                {
                                    tool: 'ask',
                                    about: event.ask.app,
                                    ask: event.ask,
                                },
                            ],
                        }));
                    } else if (event.type === 'error') {
                        setProblem(event.message);

                        if (!event.kept) {
                            undo();
                            if (chat === null) setConversation(null);
                        }
                    } else {
                        change((m) => ({ ...m, cut_short: event.cut_short }));
                    }
                },
            );
        } catch (error) {
            // Stopped by hand: `stop` has dealt with what is shown.
            if (!controller.signal.aborted) {
                setProblem(
                    error instanceof Error && error.name === 'Error'
                        ? error.message
                        : t('The connection was lost before the answer ended.'),
                );

                if (wrote) {
                    change((m) => ({ ...m, cut_short: true }));
                } else {
                    undo();
                    if (chat === null) setConversation(null);
                }
            }
        } finally {
            if (running.current === controller) {
                running.current = null;
                setBusy(false);
            }

            void load().catch(() => {});
        }
    };

    const stop = () => {
        const last = messages[messages.length - 1];
        running.current?.abort();
        running.current = null;
        setBusy(false);

        if (last?.role === 'assistant' && last.content === '') {
            const asked = messages[messages.length - 2];
            setMessages(messages.slice(0, -2));
            if (asked && !decided(asked) && question === '') {
                setQuestion(asked.content);
            }
            // Its first question had no answer, so the server does not keep the conversation.
            if (messages.length === 2) setConversation(null);
        } else {
            setMessages(
                messages.map((m) =>
                    m === last ? { ...m, cut_short: true } : m,
                ),
            );
        }
        input.current?.focus();
    };

    // The button on a failed deployment: a chat of its own, as soon as there is a model to ask.
    const explaining = useExplain();
    useEffect(() => {
        if (!explaining || model === '') return;
        explainTaken();
        void ask(
            t('Why did deployment #:number of :app fail, and what can I do?', {
                number: explaining.deployment,
                app: explaining.name,
            }),
            {
                fresh: true,
                explain: {
                    app: explaining.app,
                    deployment: explaining.deployment,
                },
            },
        );
        // Only when one is wanted: `ask` is a new function with every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [explaining, model]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        void ask(question);
    };

    const onKey = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (
            event.key === 'Enter' &&
            !event.shiftKey &&
            !event.nativeEvent.isComposing
        ) {
            event.preventDefault();
            void ask(question);
        }
    };

    const chosen = overview?.models.find((m) => m.value === model);
    const last = messages[messages.length - 1];
    const suggestions = [
        t('How do I connect a domain to an app?'),
        t('Is everything on this server all right?'),
        t('Did any deployment fail lately, and why?'),
        t('Show me where to turn on two-factor authentication.'),
    ];

    return (
        <>
            <div
                className="flex min-h-0 flex-1 flex-col"
                inert={view !== 'chat'}
            >
                <header className="flex h-16 shrink-0 items-center gap-1 border-b border-base-300 px-4">
                    <h2 className="flex min-w-0 flex-1 items-center gap-2 font-semibold">
                        <Sparkles
                            className="size-5 shrink-0 text-primary"
                            aria-hidden
                        />
                        <span className="truncate">{t('Assistant')}</span>
                    </h2>
                    <button
                        type="button"
                        className="btn btn-square btn-text btn-sm"
                        aria-label={t('New chat')}
                        title={t('New chat')}
                        onClick={startNew}
                    >
                        <SquarePen className="size-5" aria-hidden />
                    </button>
                    <button
                        type="button"
                        className="btn btn-square btn-text btn-sm"
                        aria-label={t('Earlier chats')}
                        title={t('Earlier chats')}
                        onClick={() => setView('chats')}
                    >
                        <History className="size-5" aria-hidden />
                    </button>
                    <button
                        type="button"
                        className="btn btn-square btn-text btn-sm"
                        aria-label={t('Close the assistant')}
                        onClick={onClose}
                    >
                        <X className="size-5" aria-hidden />
                    </button>
                </header>

                <div
                    ref={scroller}
                    className="flex-1 space-y-5 overflow-y-auto p-4"
                    onScroll={(event) => {
                        const box = event.currentTarget;
                        following.current =
                            box.scrollHeight -
                                box.scrollTop -
                                box.clientHeight <
                            60;
                    }}
                >
                    {messages.length === 0 && (
                        <div className="space-y-4">
                            <p className="text-sm text-base-content/70">
                                {t(
                                    'Ask how something works, what is going on here, or where to find something: it can take you there. It sees what you may see, except files and secrets, asks before it reads a log, and cannot change anything.',
                                )}
                            </p>
                            <ul className="space-y-2">
                                {suggestions.map((text) => (
                                    <li key={text}>
                                        <button
                                            type="button"
                                            className="w-full cursor-pointer rounded-field border border-base-300 px-3 py-2 text-left text-sm hover:bg-base-200 disabled:cursor-default"
                                            disabled={model === ''}
                                            onClick={() => void ask(text)}
                                        >
                                            {text}
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                    {messages.map((m) =>
                        decided(m) ? (
                            <Decided key={m.id} decision={decided(m) ?? ''} />
                        ) : m.role === 'user' ? (
                            <div key={m.id} className="flex justify-end">
                                <p className="max-w-[85%] rounded-box bg-primary/10 px-3 py-2 text-sm leading-6 break-words whitespace-pre-wrap">
                                    <span className="sr-only">
                                        {t('You:')}{' '}
                                    </span>
                                    {m.content}
                                </p>
                            </div>
                        ) : (
                            <div key={m.id} className="space-y-3">
                                <span className="sr-only">
                                    {t('Assistant:')}
                                </span>
                                {lookups(m).length > 0 && (
                                    <LookedAt
                                        looks={lookups(m)}
                                        working={
                                            busy &&
                                            m === last &&
                                            m.content === ''
                                        }
                                    />
                                )}
                                {m.content !== '' && (
                                    <Markdown text={m.content} />
                                )}
                                {places(m).length > 0 && (
                                    <Places
                                        id={String(m.id)}
                                        steps={places(m)}
                                    />
                                )}
                                {m === last &&
                                    m.looked_at.map(
                                        (l, i) =>
                                            l.ask && (
                                                <Consent
                                                    key={i}
                                                    ask={l.ask}
                                                    provider={
                                                        chosen?.provider ?? ''
                                                    }
                                                    disabled={
                                                        busy || model === ''
                                                    }
                                                    onDecide={(decision) =>
                                                        void ask('', {
                                                            decision,
                                                        })
                                                    }
                                                />
                                            ),
                                    )}
                                {busy && m === last && m.content === '' && (
                                    <span
                                        className="loading loading-sm loading-dots text-base-content/60"
                                        aria-hidden
                                    />
                                )}
                                {m.cut_short && (
                                    <p className="text-xs text-base-content/60">
                                        {t('This answer was cut short.')}
                                    </p>
                                )}
                            </div>
                        ),
                    )}
                    {problem && <Alert variant="error">{problem}</Alert>}
                </div>

                {/* Read out once when it changes, not with every word. */}
                <p className="sr-only" role="status">
                    {busy
                        ? t('The assistant is writing.')
                        : last?.role === 'assistant'
                          ? last.looked_at.some((l) => l.ask)
                              ? t('The assistant asks for permission')
                              : t('The answer is ready.')
                          : ''}
                </p>

                <form
                    onSubmit={submit}
                    className="shrink-0 space-y-2 border-t border-base-300 p-3"
                >
                    <div className="rounded-box border border-base-content/30 bg-base-100 transition-colors focus-within:border-primary focus-within:ring-1 focus-within:ring-primary">
                        <textarea
                            ref={input}
                            rows={3}
                            maxLength={8000}
                            aria-label={t('Your question')}
                            placeholder={t('Ask a question')}
                            className="block field-sizing-content max-h-72 min-h-24 w-full resize-none bg-transparent px-4 pt-3 pb-1 text-base leading-6 outline-none placeholder:text-base-content/60 sm:text-sm sm:leading-6"
                            value={question}
                            onChange={(e) => setQuestion(e.target.value)}
                            onKeyDown={onKey}
                        />
                        <div className="flex items-center justify-between gap-2 p-2">
                            <button
                                type="button"
                                className="badge-soft badge max-w-full min-w-0 cursor-pointer gap-1 hover:text-primary disabled:cursor-default"
                                aria-label={t(
                                    'Model: :model. Choose another one',
                                    {
                                        model: chosen?.label ?? '',
                                    },
                                )}
                                title={t('Choose a model')}
                                disabled={!overview}
                                onClick={() => setView('models')}
                            >
                                <span className="truncate">
                                    {chosen?.label ?? t('Choose a model')}
                                </span>
                                <ChevronDown
                                    className="size-3.5 shrink-0"
                                    aria-hidden
                                />
                            </button>
                            {busy ? (
                                <button
                                    type="button"
                                    className="btn btn-square shrink-0 btn-soft btn-sm"
                                    aria-label={t('Stop')}
                                    title={t('Stop')}
                                    onClick={stop}
                                >
                                    <Square className="size-4" aria-hidden />
                                </button>
                            ) : (
                                <button
                                    type="submit"
                                    className="btn btn-square shrink-0 btn-sm btn-primary"
                                    aria-label={t('Send')}
                                    title={t('Send')}
                                    disabled={
                                        question.trim() === '' || model === ''
                                    }
                                >
                                    <ArrowUp className="size-5" aria-hidden />
                                </button>
                            )}
                        </div>
                    </div>
                    {chosen && (
                        <p className="px-1 text-xs text-base-content/60">
                            {t(
                                'Answers can be wrong. What you write and what it looks up are sent to :provider.',
                                { provider: chosen.provider },
                            )}
                        </p>
                    )}
                </form>
            </div>
            {view === 'chats' && (
                <Overlay
                    title={t('Earlier chats')}
                    onBack={() => setView('chat')}
                >
                    {overview?.conversations.length ? (
                        <ul className="space-y-1">
                            {overview.conversations.map((c) => (
                                <li
                                    key={c.id}
                                    className={cn(
                                        'flex items-center gap-1 rounded-field hover:bg-base-200',
                                        c.id === conversation && 'bg-base-200',
                                    )}
                                >
                                    <button
                                        type="button"
                                        className="min-w-0 flex-1 cursor-pointer px-3 py-2 text-left"
                                        onClick={() =>
                                            void openConversation(c.id).catch(
                                                () =>
                                                    setProblem(
                                                        t(
                                                            'This chat could not be opened.',
                                                        ),
                                                    ),
                                            )
                                        }
                                    >
                                        <span className="block truncate text-sm">
                                            {c.title}
                                        </span>
                                        {c.updated_at && (
                                            <span className="block text-xs text-base-content/60">
                                                {timeAgo(c.updated_at)}
                                            </span>
                                        )}
                                    </button>
                                    <button
                                        type="button"
                                        className="btn mr-1 btn-square btn-text btn-sm"
                                        aria-label={t('Delete “:title”', {
                                            title: c.title,
                                        })}
                                        onClick={() => void remove(c.id)}
                                    >
                                        <Trash2
                                            className="size-4"
                                            aria-hidden
                                        />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="p-3 text-sm text-base-content/70">
                            {t('No earlier chats.')}
                        </p>
                    )}
                </Overlay>
            )}
            {view === 'models' && (
                <ModelPicker
                    models={overview?.models ?? []}
                    chosen={model}
                    onBack={() => setView('chat')}
                    onChoose={(value) => {
                        setModel(value);
                        remember('local', MODEL_KEY, value);
                        setView('chat');
                    }}
                />
            )}
        </>
    );
}

/** The assistant's place on the right. It stays as it is while the person moves between pages. */
export function AssistantHost() {
    const { t } = useT();
    const { auth, assistant } = usePage().props;
    const [open, setOpen] = useAssistantOpen();
    const [started, setStarted] = useState(false);
    const userId = auth?.user?.id;

    // Closing it only hides it: an answer goes on being written.
    if (open && !started) setStarted(true);

    useEffect(() => {
        document.documentElement.dataset.assistant = open ? 'open' : 'closed';
    }, [open]);

    if (!assistant || userId === undefined || !started) return null;

    const close = () => {
        setOpen(false);
        document.getElementById('assistant-button')?.focus();
    };

    return (
        <>
            <aside
                id="assistant"
                aria-label={t('Assistant')}
                hidden={!open}
                onKeyDown={(event) => event.key === 'Escape' && close()}
                className={cn(
                    'fixed inset-y-0 right-0 z-30 w-full flex-col border-l border-base-300 bg-base-100 shadow-xl sm:w-(--assistant-width) xl:shadow-none',
                    open ? 'flex' : 'hidden',
                )}
            >
                <ResizeHandle />
                <Chat key={userId} onClose={close} />
            </aside>
            <GuideHost />
        </>
    );
}
