import { Check, ScrollText, X } from 'lucide-react';
import { useT } from '@/hooks/use-t';
import type { AiAsk, AiDecision } from '@/types';

/** What the assistant wants to read, in words of the panel and not of the model. */
function Question({ ask, provider }: { ask: AiAsk; provider: string }) {
    const { t } = useT();

    return ask.kind === 'build_log'
        ? t(
              'The assistant wants to read the log of deployment #:number of :app. What it reads is sent to :provider.',
              { number: ask.number ?? '', app: ask.app, provider },
          )
        : t(
              'The assistant wants to read the log of :app. What it reads is sent to :provider.',
              { app: ask.app, provider },
          );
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

    return (
        <div
            role="group"
            aria-label={t('The assistant asks for permission')}
            className="space-y-3 rounded-box border border-primary/60 p-3 text-sm"
        >
            <p className="flex items-start gap-2 font-medium">
                <ScrollText
                    className="mt-0.5 size-4 shrink-0 text-primary"
                    aria-hidden
                />
                <span className="min-w-0 break-words">
                    <Question ask={ask} provider={provider} />
                </span>
            </p>
            <p className="text-xs text-base-content/70">
                {t(
                    'Passwords and keys that are recognised are hidden first. A log can still hold other private data, such as names or addresses of visitors.',
                )}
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
                    title={t('All logs of this kind of this app, in this chat')}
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
