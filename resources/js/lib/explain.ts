import { useSyncExternalStore } from 'react';
import { setAssistantOpen } from '@/hooks/use-assistant-open';

/** A deployment the person wants explained. The button is on the page, the chat is beside it. */
export type Explain = { app: string; name: string; deployment: number };

let wanted: Explain | null = null;
const listeners = new Set<() => void>();

function set(next: Explain | null) {
    wanted = next;
    listeners.forEach((listener) => listener());
}

export function explain(deployment: Explain) {
    set(deployment);
    setAssistantOpen(true);
}

export const explainWanted = () => wanted !== null;

/** The chat has taken it. */
export function explainTaken() {
    set(null);
}

function subscribe(listener: () => void) {
    listeners.add(listener);

    return () => {
        listeners.delete(listener);
    };
}

export function useExplain(): Explain | null {
    return useSyncExternalStore(
        subscribe,
        () => wanted,
        () => null,
    );
}
