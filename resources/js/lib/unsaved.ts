/**
 * Whether something was typed on this page and not saved. Forms here do not report it themselves,
 * so what a field held when the person came to it is remembered, and compared when it is asked.
 */
type Field = HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement;

const before = new WeakMap<Field, string>();
const touched = new Set<Field>();
let watching = false;

function field(target: EventTarget | null): Field | null {
    return (target instanceof HTMLInputElement ||
        target instanceof HTMLTextAreaElement ||
        target instanceof HTMLSelectElement) &&
        !target.closest('#assistant')
        ? target
        : null;
}

const held = (f: Field) =>
    f instanceof HTMLInputElement && ['checkbox', 'radio'].includes(f.type)
        ? String(f.checked)
        : f.value;

/** Safe to call more than once. */
export function watchUnsaved() {
    if (watching) return;
    watching = true;

    // A press comes before the change it makes, also for fields that never get the focus.
    for (const type of ['focusin', 'pointerdown', 'keydown']) {
        document.addEventListener(
            type,
            (event) => {
                const f = field(event.target);
                if (f && !before.has(f)) before.set(f, held(f));
            },
            true,
        );
    }

    document.addEventListener(
        'input',
        (event) => {
            const f = field(event.target);
            if (f && event.isTrusted) touched.add(f);
        },
        true,
    );
}

export function hasUnsaved(): boolean {
    for (const f of touched) {
        if (!f.isConnected) touched.delete(f);
        else if (held(f) !== (before.get(f) ?? '')) return true;
    }

    return false;
}
