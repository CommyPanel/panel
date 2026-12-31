import { Check, FileCode, FolderOpen, ScrollText, X } from 'lucide-react';
import { useT } from '@/hooks/use-t';
import type { AiAsk, AiDecision } from '@/types';

/** What the assistant wants to read, in words of the panel and not of the model. */
function Question({ ask, provider }: { ask: AiAsk; provider: string }) {
    const { t } = useT();

    const { app } = ask;

    switch (ask.kind) {
        case 'build_log':
            return t(
                'The assistant wants to read the log of deployment #:number of :app. What it reads is sent to :provider.',
                { number: ask.number ?? '', app, provider },
            );
        case 'code':
            return t(
                'The assistant wants to read the code of :app. What it reads is sent to :provider.',
                { app, provider },
            );
        case 'volume_files':
            return t(
                'The assistant wants to read files in the volumes of :app. What it reads is sent to :provider.',
                { app, provider },
            );
        default:
            return t(
                'The assistant wants to read the log of :app. What it reads is sent to :provider.',
                { app, provider },
            );
    }
}

/** What to think of before saying yes. */
function Caution({ kind }: { kind: AiAsk['kind'] }) {
    const { t } = useT();

    switch (kind) {
        case 'code':
            return t(
                'Files made to hold secrets, such as .env and private keys, are never read. Passwords and keys that are recognised in other files are hidden first.',
            );
        case 'volume_files':
            return t(
                'Files made to hold secrets are never read, and passwords and keys that are recognised are hidden first. Other private data, such as what visitors uploaded, can be among the files.',
            );
        default:
            return t(
                'Passwords and keys that are recognised are hidden first. A log can still hold other private data, such as names or addresses of visitors.',
            );
    }
}

export function Consent({
    ask,
    provider,
    disabled,
    onDecide,
}: {
    ask: AiAsk;
    provider: string;
    disabled: boolean;
    onDecide: (decision: AiDecision) => void;
}) {
    const { t } = useT();
    const Icon =
        ask.kind === 'code'
            ? FileCode
            : ask.kind === 'volume_files'
              ? FolderOpen
              : ScrollText;

    return (
        <div
            role="group"
            aria-label={t('The assistant asks for permission')}
            className="space-y-3 rounded-box border border-primary/60 p-3 text-sm"
        >
            <p className="flex items-start gap-2 font-medium">
                <Icon
                    className="mt-0.5 size-4 shrink-0 text-primary"
                    aria-hidden
                />
                <span className="min-w-0 break-words">
                    <Question ask={ask} provider={provider} />
                </span>
            </p>
            <p className="text-xs text-base-content/70">
                <Caution kind={ask.kind} />
            </p>
            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    className="btn btn-sm btn-primary"
                    disabled={disabled}
                    onClick={() => onDecide('once')}
                >
                    {t('Allow once')}
                </button>
                <button
                    type="button"
                    className="btn btn-soft btn-sm"
                    disabled={disabled}
                    title={
                        ask.kind === 'code'
                            ? t('All code of this app, in this chat')
                            : ask.kind === 'volume_files'
                              ? t('All volumes of this app, in this chat')
                              : t(
                                    'All logs of this kind of this app, in this chat',
                                )
                    }
                    onClick={() => onDecide('chat')}
                >
                    {t('Allow in this chat')}
                </button>
                <button
                    type="button"
                    className="btn btn-text btn-sm"
                    disabled={disabled}
                    onClick={() => onDecide('no')}
                >
                    {t('No')}
                </button>
            </div>
        </div>
    );
}

/** What was decided, as one line where it was decided. */
export function Decided({ decision }: { decision: string }) {
    const { t } = useT();
    const Icon = decision === 'no' ? X : Check;

    return (
        <p className="flex items-center justify-end gap-2 text-xs text-base-content/60">
            <Icon className="size-3.5 shrink-0" aria-hidden />
            {decision === 'no'
                ? t('You did not allow it')
                : decision === 'chat'
                  ? t('You allowed it in this chat')
                  : t('You allowed it once')}
        </p>
    );
}
