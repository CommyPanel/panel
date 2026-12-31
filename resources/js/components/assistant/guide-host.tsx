import { ArrowRight, Sparkles, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { setAssistantOpen } from '@/hooks/use-assistant-open';
import { useT } from '@/hooks/use-t';
import { fortify } from '@/lib/fortify';
import {
    endGuide,
    goAnyway,
    isOpen,
    nextStep,
    setPhase,
    useGuide,
} from '@/lib/guide';
import { watchUnsaved } from '@/lib/unsaved';
import { cn } from '@/lib/utils';
import type { GuideStep } from '@/types';

type Box = { top: number; left: number; width: number; height: number };

const LOOK_EVERY = 100;
/** A page can load its parts after it is there. */
const FIND_WITHIN = 6000;
const ARRIVE_WITHIN = 15000;
/** Room between the element and the ring, and between the ring and the note. */
const GAP = 6;
const HEADER = 64;
const NOTE_WIDTH = 320;

function find(step: GuideStep): HTMLElement | null {
    const all = document.querySelectorAll<HTMLElement>(
        `[data-guide="${CSS.escape(step.target)}"]`,
    );

    return [...all].find((el) => el.getClientRects().length > 0) ?? null;
}

/** Where the chat begins, or the edge of the window without it. */
function rightEdge(): number {
    const chat = document.getElementById('assistant');

    return chat && chat.getClientRects().length > 0
        ? chat.getBoundingClientRect().left
        : document.documentElement.clientWidth;
}

/** On a narrow screen the chat lies over the page: it makes way when it hides the element. */
function uncover(el: HTMLElement) {
    const edge = rightEdge();

    if (
        edge < document.documentElement.clientWidth &&
        (el.getBoundingClientRect().right > edge + 1 ||
            edge < NOTE_WIDTH + 2 * GAP)
    ) {
        setAssistantOpen(false);
    }
}

function scrollTo(el: HTMLElement) {
    const box = el.getBoundingClientRect();
    const room = window.innerHeight - HEADER;
    // The top of something tall, the middle of the screen for the rest.
    const top =
        box.height > room * 0.6
            ? HEADER + 24
            : HEADER + (room - box.height) / 2;

    window.scrollBy({
        top: box.top - top,
        behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches
            ? 'auto'
            : 'smooth',
    });
}

function focusOn(el: HTMLElement | null) {
    const focusable = 'button, a[href], input, select, textarea';
    const first = el?.matches(focusable)
        ? el
        : el?.querySelector<HTMLElement>(focusable);

    first?.focus({ preventScroll: true });
}

/** The ring around what the assistant points to, with its note beside it. */
export function GuideHost() {
    const { t } = useT();
    const guide = useGuide();
    const step = guide?.steps[guide.at] ?? null;
    const phase = guide?.phase;
    const element = useRef<HTMLElement | null>(null);
    const note = useRef<HTMLDivElement>(null);
    const [box, setBox] = useState<Box | null>(null);
    const [place, setPlace] = useState<{ top: number; left: number } | null>(
        null,
    );

    useEffect(watchUnsaved, []);

    // On the way: wait for the page, then for the element.
    useEffect(() => {
        if (phase !== 'going' || !step) return;

        let travelled = 0;
        let looked = 0;
        const timer = setInterval(() => {
            // Some pages ask for the password first, and go on by themselves after that.
            if (window.location.pathname === fortify.confirmPassword) return;

            if (!isOpen(step)) {
                travelled += LOOK_EVERY;
                if (travelled > ARRIVE_WITHIN) setPhase('missing');

                return;
            }

            const el = find(step);
            looked += LOOK_EVERY;

            if (el) {
                element.current = el;
                uncover(el);
                scrollTo(el);
                setPhase('here');
            } else if (looked > FIND_WITHIN) {
                setPhase('missing');
            }
        }, LOOK_EVERY);

        return () => clearInterval(timer);
    }, [phase, step]);

    // There: stay on the element while the page scrolls, loads and refreshes itself.
    useEffect(() => {
        if (phase !== 'here' || !step) return;

        let frame = 0;
        let goneSince = 0;
        const follow = () => {
            frame = requestAnimationFrame(follow);

            if (!isOpen(step)) {
                setPhase('passed');

                return;
            }

            if (!element.current?.getClientRects().length) {
                element.current = find(step);
            }

            if (!element.current) {
                goneSince ||= performance.now();
                if (performance.now() - goneSince > 2000) setPhase('missing');

                return;
            }

            goneSince = 0;
            const r = element.current.getBoundingClientRect();
            setBox((old) =>
                old &&
                old.top === r.top &&
                old.left === r.left &&
                old.width === r.width &&
                old.height === r.height
                    ? old
                    : {
                          top: r.top,
                          left: r.left,
                          width: r.width,
                          height: r.height,
                      },
            );
        };
        follow();

        // Parts of the page that load late can push it out of sight.
        const again = setTimeout(() => {
            const r = element.current?.getBoundingClientRect();
            if (
                element.current &&
                r &&
                (r.top > window.innerHeight - 40 || r.bottom < HEADER)
            ) {
                scrollTo(element.current);
            }
        }, 900);

        const onClick = (event: MouseEvent) => {
            if (element.current?.contains(event.target as Node)) {
                setPhase('passed');
            }
        };
        document.addEventListener('click', onClick, true);

        return () => {
            cancelAnimationFrame(frame);
            clearTimeout(again);
            document.removeEventListener('click', onClick, true);
            setBox(null);
        };
    }, [phase, step]);

    const last = guide !== null && guide.at === guide.steps.length - 1;
    const visible =
        guide !== null && phase !== 'going' && !(phase === 'passed' && last);
    const catches = visible && phase !== 'passed';

    // Before anything else hears it: Escape would close the assistant too.
    useEffect(() => {
        if (!catches) return;

        const onKey = (event: KeyboardEvent) => {
            if (event.key !== 'Escape') return;
            event.stopPropagation();
            endGuide();
        };
        document.addEventListener('keydown', onKey, true);

        return () => document.removeEventListener('keydown', onKey, true);
    }, [catches]);

    // Below the element, above it, or in the corner when it fills the screen.
    useLayoutEffect(() => {
        const height = note.current?.offsetHeight;

        if (!visible || height === undefined) {
            setPlace(null);

            return;
        }

        const edge = rightEdge();
        const width = Math.min(NOTE_WIDTH, edge - 24);
        const below = box ? box.top + box.height + 2 * GAP : 0;
        const above = box ? box.top - 2 * GAP - height : 0;
        const beside =
            box !== null &&
            (below + height <= window.innerHeight - 12 || above >= HEADER + 8);

        setPlace(
            box && beside
                ? {
                      top:
                          below + height <= window.innerHeight - 12
                              ? Math.max(below, HEADER + 8)
                              : Math.min(
                                    above,
                                    window.innerHeight - height - 12,
                                ),
                      left: Math.max(12, Math.min(box.left, edge - width - 12)),
                  }
                : {
                      top: window.innerHeight - height - 24,
                      left: Math.max(12, edge - width - 24),
                  },
        );
    }, [visible, box, guide]);

    return (
        <>
            {/* Always there, so a screen reader notices when it gets a text. */}
            <p className="sr-only" role="status">
                {phase === 'here' && step
                    ? t('Marked on the page: :name. :note', {
                          name: step.label,
                          note: step.note,
                      })
                    : ''}
            </p>
            {phase === 'here' && box && (
                <div
                    aria-hidden
                    data-guide-ring
                    className="guide-ring pointer-events-none fixed z-10 rounded-box border-2 border-primary"
                    style={{
                        top: box.top - GAP,
                        left: box.left - GAP,
                        width: box.width + 2 * GAP,
                        height: box.height + 2 * GAP,
                    }}
                />
            )}
            {visible && step && (
                <div
                    ref={note}
                    role="group"
                    aria-label={t('Shown by the assistant')}
                    className={cn(
                        'fixed z-40 w-80 max-w-[calc(100vw-1.5rem)] space-y-3 rounded-box border border-primary bg-base-100 p-4 text-sm shadow-lg',
                        !place && 'invisible',
                    )}
                    style={place ?? { top: 0, left: 0 }}
                >
                    <div className="flex items-start gap-2">
                        <Sparkles
                            className="mt-0.5 size-4 shrink-0 text-primary"
                            aria-hidden
                        />
                        <p className="min-w-0 flex-1 font-semibold break-words">
                            {phase === 'passed'
                                ? t('Next: :name', {
                                      name: guide.steps[guide.at + 1].label,
                                  })
                                : step.label}
                        </p>
                        <button
                            type="button"
                            className="btn -mt-1.5 -mr-2 btn-square btn-text btn-sm"
                            aria-label={t('Close')}
                            onClick={endGuide}
                        >
                            <X className="size-4" aria-hidden />
                        </button>
                    </div>
                    {phase === 'ask' && (
                        <p className="text-base-content/70">
                            {t(
                                'This is on another page. What you typed here and have not saved would be lost.',
                            )}
                        </p>
                    )}
                    {phase === 'missing' && (
                        <p className="text-base-content/70">
                            {t('This is not on the page right now.')}
                        </p>
                    )}
                    {phase !== 'passed' && step.note !== '' && (
                        <p className="break-words">{step.note}</p>
                    )}
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-xs text-base-content/60">
                            {guide.steps.length > 1 &&
                                t('Step :number of :count', {
                                    number:
                                        guide.at + (phase === 'passed' ? 2 : 1),
                                    count: guide.steps.length,
                                })}
                        </span>
                        {phase === 'ask' ? (
                            <button
                                type="button"
                                className="btn btn-sm btn-primary"
                                onClick={goAnyway}
                            >
                                {t('Take me there')}
                            </button>
                        ) : last ? (
                            <button
                                type="button"
                                className="btn btn-soft btn-sm"
                                onClick={() => {
                                    endGuide();
                                    focusOn(element.current);
                                }}
                            >
                                {t('Done')}
                            </button>
                        ) : (
                            <button
                                type="button"
                                className="btn btn-sm btn-primary"
                                onClick={nextStep}
                            >
                                {t('Next')}
                                <ArrowRight className="size-4" aria-hidden />
                            </button>
                        )}
                    </div>
                </div>
            )}
        </>
    );
}
