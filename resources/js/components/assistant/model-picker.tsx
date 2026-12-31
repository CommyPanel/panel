import { Check } from 'lucide-react';
import { useState } from 'react';
import { Overlay } from '@/components/assistant/overlay';
import { Input } from '@/components/ui/input';
import { useT } from '@/hooks/use-t';
import { cn } from '@/lib/utils';
import type { AiModelChoice } from '@/types';

/** From this many on, a list is slower than typing a part of the name. */
const MANY = 8;

export function ModelPicker({
    models,
    chosen,
    onChoose,
    onBack,
}: {
    models: AiModelChoice[];
    chosen: string;
    onChoose: (model: string) => void;
    onBack: () => void;
}) {
    const { t } = useT();
    const [search, setSearch] = useState('');
    const wanted = search.trim().toLowerCase();
    const found = models.filter((m) =>
        `${m.label} ${m.value} ${m.provider}`.toLowerCase().includes(wanted),
    );
    const providers = [...new Set(found.map((m) => m.provider))];

    return (
        <Overlay title={t('Choose a model')} onBack={onBack}>
            <div className="space-y-5">
                {models.length > MANY && (
                    <Input
                        type="search"
                        label={t('Find a model')}
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                )}
                {providers.map((provider) => (
                    <section key={provider} aria-label={provider}>
                        <h3 className="mb-1 px-3 text-xs font-medium text-base-content/60">
                            {provider}
                        </h3>
                        <ul className="space-y-1">
                            {found
                                .filter((m) => m.provider === provider)
                                .map((m) => {
                                    const id = m.value.slice(
                                        m.value.indexOf(':') + 1,
                                    );

                                    return (
                                        <li key={m.value}>
                                            <button
                                                type="button"
                                                aria-pressed={
                                                    m.value === chosen
                                                }
                                                onClick={() =>
                                                    onChoose(m.value)
                                                }
                                                className={cn(
                                                    'flex w-full cursor-pointer items-center gap-3 rounded-field px-3 py-2.5 text-left hover:bg-base-200',
                                                    m.value === chosen &&
                                                        'bg-primary/10 text-primary hover:bg-primary/15',
                                                )}
                                            >
                                                <span className="min-w-0 flex-1">
                                                    <span className="block text-sm font-medium break-words">
                                                        {m.label}
                                                    </span>
                                                    {id !== m.label && (
                                                        <span className="block text-xs break-all text-base-content/60">
                                                            {id}
                                                        </span>
                                                    )}
                                                </span>
                                                {m.value === chosen && (
                                                    <Check
                                                        className="size-4 shrink-0"
                                                        aria-hidden
                                                    />
                                                )}
                                            </button>
                                        </li>
                                    );
                                })}
                        </ul>
                    </section>
                ))}
                {found.length === 0 && (
                    <p className="p-3 text-sm text-base-content/70">
                        {t('No model has this name.')}
                    </p>
                )}
            </div>
        </Overlay>
    );
}
