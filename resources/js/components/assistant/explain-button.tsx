import { usePage } from '@inertiajs/react';
import { Sparkles } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useT } from '@/hooks/use-t';
import { explain } from '@/lib/explain';
import type { Explain } from '@/lib/explain';

/** Opens the assistant with a deployment that went wrong. Not there without the assistant. */
export function ExplainButton({ deployment }: { deployment: Explain }) {
    const { t } = useT();
    const { assistant } = usePage().props;

    if (!assistant) return null;

    return (
        <Button
            variant="soft"
            size="sm"
            title={t('Sends the log of this deployment to the AI provider')}
            onClick={() => explain(deployment)}
        >
            <Sparkles className="size-4" aria-hidden />
            {t('Explain this failure')}
        </Button>
    );
}
