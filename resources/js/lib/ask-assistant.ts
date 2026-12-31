import AssistantController from '@/actions/App/Http/Controllers/AssistantController';
import { t } from '@/lib/i18n';
import { jsonHeaders } from '@/lib/post-json';
import type { AiAsk, AiDecision, AiLook, GuideStep } from '@/types';

export type AnswerEvent =
    | { type: 'start'; conversation: { id: string; title: string } }
    | { type: 'text'; text: string }
    | ({ type: 'look' } & AiLook)
    | { type: 'show'; step: GuideStep }
    | { type: 'ask'; ask: AiAsk }
    | { type: 'error'; message: string; kept: boolean }
    | { type: 'end'; cut_short: boolean };

type Question = {
    question?: string;
    /** What was decided about the last thing it asked to read. */
    decision?: AiDecision;
    /** A deployment whose log may be read for this answer. */
    explain?: { app: string; deployment: number };
    model: string;
    conversation: string | null;
    page: string;
};

/** Asks, and calls `on` with every piece of the answer as it arrives. Throws with a text to show. */
export async function askAssistant(
    question: Question,
    signal: AbortSignal,
    on: (event: AnswerEvent) => void,
): Promise<void> {
    const response = await fetch(AssistantController.ask().url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: jsonHeaders(),
        body: JSON.stringify(question),
        signal,
    });

    if (!response.ok || !response.body) {
        const body = (await response.json().catch(() => null)) as {
            message?: string;
        } | null;

        throw new Error(
            [401, 419].includes(response.status)
                ? t('You are signed out. Reload the page and sign in again.')
                : [422, 429].includes(response.status) && body?.message
                  ? body.message
                  : t('Request failed (:status)', { status: response.status }),
        );
    }

    const reader = response.body
        .pipeThrough(new TextDecoderStream())
        .getReader();
    let waiting = '';
    let ended = false;

    for (;;) {
        const { done, value } = await reader.read();
        if (done) break;

        waiting += value;
        const events = waiting.split('\n\n');
        waiting = events.pop() ?? '';

        for (const event of events) {
            if (!event.startsWith('data: ')) continue;

            const parsed = JSON.parse(event.slice(6)) as AnswerEvent;
            ended ||= parsed.type === 'end';
            on(parsed);
        }
    }

    if (!ended) {
        throw new Error(t('The connection was lost before the answer ended.'));
    }
}
