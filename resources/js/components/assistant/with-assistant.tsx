import type { App } from '@inertiajs/react';
import { cloneElement } from 'react';
import type { ComponentProps, ReactElement } from 'react';
import { AssistantHost } from '@/components/assistant/assistant-host';

type AppProps = ComponentProps<typeof App>;

/**
 * Puts the assistant next to the page instead of inside it. Every page has its own layout, so a
 * chat in there would start again with each visit.
 */
export function withAssistant(app: ReactElement): ReactElement {
    return cloneElement(app as ReactElement<AppProps>, {
        children: ({ renderPage }) => (
            <>
                {renderPage()}
                <AssistantHost />
            </>
        ),
    });
}
