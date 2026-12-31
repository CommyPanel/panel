import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { useT } from '@/hooks/use-t';

/** Lies over the chat, which stays as it is below, until something is chosen or the person goes back. */
export function Overlay({
    title,
    onBack,
    children,
}: {
    title: string;
    onBack: () => void;
    children: ReactNode;
}) {
    const { t } = useT();

    return (
        <section
            aria-label={title}
            className="absolute inset-0 z-10 flex flex-col bg-base-100"
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    // Back to the chat, not out of the assistant.
                    event.stopPropagation();
                    onBack();
                }
            }}
        >
            <header className="flex h-16 shrink-0 items-center gap-2 border-b border-base-300 px-3">
                <button
                    type="button"
                    autoFocus
                    className="btn btn-square btn-text btn-sm"
                    aria-label={t('Back to the chat')}
                    title={t('Back to the chat')}
                    onClick={onBack}
                >
                    <ArrowLeft className="size-5" aria-hidden />
                </button>
                <h2 className="min-w-0 truncate font-semibold">{title}</h2>
            </header>
            <div className="flex-1 overflow-y-auto p-3">{children}</div>
        </section>
    );
}
