import { useEffect, useState } from 'react';
import type { KeyboardEvent, PointerEvent } from 'react';
import { useT } from '@/hooks/use-t';

const KEY = 'commypanel-assistant-width';
const REM = 16;
const STEP = 2 * REM;
const root = () => document.documentElement;

/** The same limits as `--assistant-width` in app.css, which has the last word when the window changes. */
function limits() {
    const beside = window.matchMedia('(min-width: 80rem)').matches;
    const room = beside
        ? window.innerWidth - 46 * REM
        : window.innerWidth * 0.9;

    return { min: 22 * REM, max: Math.max(22 * REM, Math.min(50 * REM, room)) };
}

function apply(width: number | null): number {
    if (width === null) {
        root().style.removeProperty('--assistant-wanted');
        return 26 * REM;
    }

    const { min, max } = limits();
    const fits = Math.round(Math.min(max, Math.max(min, width)));
    root().style.setProperty('--assistant-wanted', `${fits}px`);

    return fits;
}

function save(width: number | null) {
    try {
        if (width === null) localStorage.removeItem(KEY);
        else localStorage.setItem(KEY, String(width));
    } catch {
        // It only lasts until the page is loaded again.
    }
}

/** Kept in the browser, as wide as it was left: a smaller window narrows it only while it is small. */
function restore() {
    try {
        const saved = Number(localStorage.getItem(KEY));
        if (saved > 0) {
            root().style.setProperty('--assistant-wanted', `${saved}px`);
        }
    } catch {
        // The usual width.
    }
}

// Before anything is drawn, so the assistant does not open at one width and jump to another.
if (typeof document !== 'undefined') restore();

/** The left edge of the assistant: drag it, use the arrow keys, or double-click for the usual width. */
export function ResizeHandle() {
    const { t } = useT();
    const [width, setWidth] = useState(26 * REM);
    const measure = () =>
        document.getElementById('assistant')?.getBoundingClientRect().width ??
        26 * REM;

    useEffect(() => {
        const update = () => setWidth(Math.round(measure()));
        update();
        window.addEventListener('resize', update);

        return () => {
            window.removeEventListener('resize', update);
            delete root().dataset.assistantResizing;
        };
    }, []);

    const change = (wanted: number | null) => {
        const fits = apply(wanted);
        setWidth(fits);
        save(wanted === null ? null : fits);
    };

    const start = (event: PointerEvent<HTMLDivElement>) => {
        if (event.button !== 0) return;
        event.preventDefault();
        event.currentTarget.focus();
        event.currentTarget.setPointerCapture(event.pointerId);
        root().dataset.assistantResizing = '';
    };

    const move = (event: PointerEvent<HTMLDivElement>) => {
        if (event.currentTarget.hasPointerCapture(event.pointerId)) {
            setWidth(apply(root().clientWidth - event.clientX));
        }
    };

    const end = () => {
        if (root().dataset.assistantResizing === undefined) return;
        delete root().dataset.assistantResizing;
        // A plain click moved nothing.
        if (root().style.getPropertyValue('--assistant-wanted') !== '') {
            save(Math.round(measure()));
        }
    };

    const onKey = (event: KeyboardEvent) => {
        const { min, max } = limits();
        const wanted = {
            ArrowLeft: measure() + STEP,
            ArrowRight: measure() - STEP,
            Home: min,
            End: max,
        }[event.key];

        if (wanted === undefined) return;
        event.preventDefault();
        change(wanted);
    };

    const { min, max } = limits();

    return (
        <div
            role="separator"
            tabIndex={0}
            aria-orientation="vertical"
            aria-label={t('Width of the assistant')}
            aria-valuenow={width}
            aria-valuemin={min}
            aria-valuemax={Math.round(max)}
            title={t('Drag to change the width')}
            onPointerDown={start}
            onPointerMove={move}
            onLostPointerCapture={end}
            onDoubleClick={() => change(null)}
            onKeyDown={onKey}
            className="group absolute inset-y-0 -left-1.5 z-20 hidden w-3 cursor-col-resize touch-none justify-center outline-none sm:flex"
        >
            <span className="w-0.5 transition-colors group-hover:bg-primary/60 group-focus-visible:bg-primary group-active:bg-primary" />
        </div>
    );
}
