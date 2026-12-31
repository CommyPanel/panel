import { usePage } from '@inertiajs/react';
import { Sparkles } from 'lucide-react';
import { useAssistantOpen } from '@/hooks/use-assistant-open';
import { useT } from '@/hooks/use-t';
import { cn } from '@/lib/utils';

/** In the top bar. Not there for people who may not use the assistant, or while it is off. */
export function AssistantButton() {
    const { t } = useT();
    const { assistant } = usePage().props;
    const [open, setOpen] = useAssistantOpen();

    if (!assistant) return null;

    return (
        <button
            type="button"
            id="assistant-button"
            aria-expanded={open}
            aria-controls="assistant"
            title={t('Assistant')}
            onClick={() => setOpen(!open)}
            className={cn(
                'btn btn-text btn-sm',
                open && 'bg-primary/10 text-primary',
            )}
        >
            <Sparkles className="size-5" aria-hidden />
            <span className="sr-only sm:not-sr-only">{t('Ask')}</span>
        </button>
    );
}
