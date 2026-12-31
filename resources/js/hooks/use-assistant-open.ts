import { usePage } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

const KEY = 'commypanel-assistant-open';
const listeners = new Set<() => void>();
let open: boolean | null = null;

function read(): boolean {
    if (open === null) {
        try {
            open = sessionStorage.getItem(KEY) === '1';
        } catch {
            open = false;
        }
    }

    return open;
}

export function setAssistantOpen(value: boolean) {
    open = value;

    try {
        sessionStorage.setItem(KEY, value ? '1' : '0');
    } catch {
        // It only lasts until the page is loaded again.
    }

    listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void) {
    listeners.add(listener);

    return () => {
        listeners.delete(listener);
    };
}

/**
 * Whether the assistant is open. It is kept outside of the pages, because every page draws its own
 * layout: the button and the room for the chat belong to the page, the chat does not.
 */
export function useAssistantOpen(): [boolean, (value: boolean) => void] {
    const available = usePage().props.assistant === true;
    const value = useSyncExternalStore(subscribe, read, () => false);

    return [available && value, setAssistantOpen];
}
