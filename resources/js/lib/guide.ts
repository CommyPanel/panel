import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';
import { hasUnsaved } from '@/lib/unsaved';
import type { GuideStep } from '@/types';

/**
 * Where the assistant is pointing. The steps of one answer are shown one at a time; the first is
 * gone to at once, the others when the person asks for the next.
 */
export type Guide = {
    /** The answer the steps belong to. */
    id: string;
    steps: GuideStep[];
    at: number;
    /**
     * ask: leaving the page would lose what was typed. going: on the way, or waiting for the
     * element. here: the ring is on it. missing: the page is there, the element is not.
     * passed: the person has used it or gone elsewhere; only the next step is still offered.
     */
    phase: 'ask' | 'going' | 'here' | 'missing' | 'passed';
};

let guide: Guide | null = null;
/** An answer whose steps were waved away while it was still being written. */
let dismissed: string | null = null;
const listeners = new Set<() => void>();

function set(next: Guide | null) {
    guide = next;
    listeners.forEach((listener) => listener());
}

export function useGuide(): Guide | null {
    return useSyncExternalStore(
        (listener) => {
            listeners.add(listener);

            return () => {
                listeners.delete(listener);
            };
        },
        () => guide,
        () => null,
    );
}

/** The server makes the addresses; anything but a path of the panel is not followed. */
const isPath = (url: string) => /^\/(?![/\\])/.test(url);

/** Whether the page a step is on is open. Without a tab in the step, any tab of it will do. */
export function isOpen(step: GuideStep): boolean {
    const wanted = new URL(step.url, window.location.origin);
    const tab = wanted.searchParams.get('tab');
    const now = new URLSearchParams(window.location.search).get('tab');

    return (
        wanted.pathname === window.location.pathname &&
        // The first tab of an app is not in the address.
        (tab === null || tab === (now ?? 'deployments'))
    );
}

function go(next: Guide, evenIfUnsaved = false) {
    const step = next.steps[next.at];
    if (!isPath(step.url)) return;

    if (isOpen(step)) {
        set({ ...next, phase: 'going' });
    } else if (!evenIfUnsaved && hasUnsaved()) {
        set({ ...next, phase: 'ask' });
    } else {
        set({ ...next, phase: 'going' });
        router.visit(step.url);
    }
}

/** A step that has just arrived with an answer. */
export function addStep(id: string, step: GuideStep) {
    if (dismissed === id) return;

    if (guide?.id === id) {
        set({ ...guide, steps: [...guide.steps, step] });
    } else {
        go({ id, steps: [step], at: 0, phase: 'going' });
    }
}

export function startGuide(id: string, steps: GuideStep[], at: number) {
    dismissed = null;
    go({ id, steps, at, phase: 'going' });
}

export function nextStep() {
    if (guide && guide.at < guide.steps.length - 1) {
        go({ ...guide, at: guide.at + 1 });
    }
}

/** "Take me there": the person knows that what they typed is lost. */
export function goAnyway() {
    if (guide) go(guide, true);
}

export function setPhase(phase: Guide['phase']) {
    if (guide && guide.phase !== phase) set({ ...guide, phase });
}

export function endGuide() {
    dismissed = guide?.id ?? null;
    set(null);
}
