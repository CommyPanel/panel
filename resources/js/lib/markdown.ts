import pages from './pages.json' with { type: 'json' };

/**
 * The part of Markdown the assistant writes, as data. There is no HTML in it anywhere: what is not
 * recognised stays text, so an answer can never put markup, a script or a picture into the page.
 */

export type Inline =
    | { type: 'text'; text: string }
    | { type: 'code'; text: string }
    | { type: 'strong' | 'em'; children: Inline[] }
    | { type: 'link'; href: string; internal: boolean; children: Inline[] };

export type Block =
    | { type: 'paragraph' | 'quote'; children: Inline[] }
    | { type: 'heading'; children: Inline[] }
    | { type: 'code'; text: string }
    | { type: 'rule' }
    | { type: 'list'; ordered: boolean; start: number; items: Block[][] }
    | { type: 'table'; head: Inline[][]; rows: Inline[][][] };

const DOCS = 'https://commypanel.github.io/docs/';

const PAGES = pages.map(
    (page) =>
        new RegExp(
            `^${page.replace('{name}', '[a-z0-9][a-z0-9-]*').replace('{number}', '\\d+')}$`,
        ),
);

/**
 * The page of the panel an address means. Models put addresses together that do not exist, such as
 * /apps/shop/env: then it is the page above it, or null when there is none.
 */
function panelPage(href: string): string | null {
    const [, path, rest] =
        /^(\/(?!\/)[A-Za-z0-9/_.-]*)((?:\?tab=[a-z]+)?(?:#[\w-]*)?)$/.exec(
            href,
        ) ?? [];

    if (path === undefined || path.includes('..')) {
        return null;
    }

    let page = path.replace(/\/$/, '');

    if (PAGES.some((known) => known.test(page))) {
        return page + rest;
    }

    while (page !== '') {
        page = page.replace(/[/.][^/.]*$/, '');

        if (PAGES.some((known) => known.test(page))) {
            return page;
        }
    }

    return null;
}

/**
 * Only the panel's own pages and the documentation are links. Any other address stays visible as
 * text: a log or a file the assistant read could talk it into linking somewhere harmful, with
 * something it saw in the address.
 */
export function safeLink(
    href: string,
): { href: string; internal: boolean } | null {
    const page = panelPage(href);

    if (page !== null) {
        return { href: page, internal: true };
    }

    if (
        href.startsWith(DOCS) &&
        /^[A-Za-z0-9/_.-]*(#[\p{L}\p{N}_-]*)?$/u.test(
            href.slice(DOCS.length),
        ) &&
        !href.includes('..')
    ) {
        return { href, internal: false };
    }

    return null;
}

const INLINE =
    /(`+)([\s\S]+?)\1(?!`)|!?\[([^\]]*)\]\(\s*<?([^\s)>]*)>?(?:\s+"[^"]*")?\s*\)|\*\*([\s\S]+?)\*\*|(?<![\w*])\*(?![\s*])([^*\n]+?)\*(?![\w*])|(?<!\w)_(?!\s)([^_\n]+?)_(?!\w)|https?:\/\/[^\s<>()"'`]+|(?<![\w/.:~-])\/(?:apps|databases|domains|server|settings|users|roles)(?:\/[\w.-]+)*(?:\?tab=[a-z]+)?(?![\w/])/;

/** A link cannot hold another one: a label that is an address itself stays text. */
const withoutLinks = (parts: Inline[]): Inline[] =>
    parts.flatMap((part) =>
        part.type === 'link'
            ? withoutLinks(part.children)
            : part.type === 'strong' || part.type === 'em'
              ? [{ ...part, children: withoutLinks(part.children) }]
              : [part],
    );

export function parseInline(text: string, depth = 0): Inline[] {
    const out: Inline[] = [];
    let rest = text;

    while (rest !== '') {
        const match = depth > 5 ? null : INLINE.exec(rest);

        if (match === null) {
            out.push({ type: 'text', text: rest });
            break;
        }

        if (match.index > 0) {
            out.push({ type: 'text', text: rest.slice(0, match.index) });
        }

        const whole = match[0];

        if (match[1] !== undefined) {
            out.push({ type: 'code', text: match[2].trim() || match[2] });
        } else if (match[4] !== undefined) {
            const label = match[3];
            // Models make up a host for the panel: "[/apps](https://panel.local/apps)" goes where it says.
            const named = safeLink(label);
            const link = whole.startsWith('!')
                ? null
                : (safeLink(match[4]) ?? (named?.internal ? named : null));

            if (link) {
                out.push({
                    type: 'link',
                    ...link,
                    children: withoutLinks(
                        parseInline(label || match[4], depth + 1),
                    ),
                });
            } else {
                // The label alone would hide that it was a link, and where to.
                out.push({
                    type: 'text',
                    text:
                        label === '' || label === match[4]
                            ? match[4]
                            : `${label} (${match[4]})`,
                });
            }
        } else if (match[5] !== undefined) {
            out.push({
                type: 'strong',
                children: parseInline(match[5], depth + 1),
            });
        } else if (match[6] !== undefined || match[7] !== undefined) {
            out.push({
                type: 'em',
                children: parseInline(match[6] ?? match[7], depth + 1),
            });
        } else {
            const address = whole.replace(/[.,;:!?]+$/, '');
            const link = safeLink(address);

            out.push(
                link
                    ? {
                          type: 'link',
                          ...link,
                          children: [{ type: 'text', text: address }],
                      }
                    : { type: 'text', text: address },
            );
            rest = rest.slice(match.index + address.length);
            continue;
        }

        rest = rest.slice(match.index + whole.length);
    }

    return out;
}

const FENCE = /^\s*(`{3,}|~{3,})/;
const HEADING = /^#{1,6}\s+(.+?)\s*#*$/;
const RULE = /^\s*(-{3,}|\*{3,}|_{3,})\s*$/;
const ITEM = /^(\s*)([-*+]|\d{1,9}[.)])\s+(.*)$/;
const DIVIDER = /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/;

const indentOf = (line: string) => line.length - line.trimStart().length;

const cells = (line: string) =>
    line
        .trim()
        .replace(/^\||\|$/g, '')
        .split(/(?<!\\)\|/)
        .map((cell) => parseInline(cell.trim().replaceAll('\\|', '|')));

/** Works on an unfinished answer too: a code block or a list simply ends where the text does. */
export function parseMarkdown(text: string, depth = 0): Block[] {
    const lines = text.replaceAll('\r\n', '\n').replaceAll('\t', '    ');

    return parseLines(lines.split('\n'), depth);
}

function parseLines(lines: string[], depth: number): Block[] {
    const blocks: Block[] = [];
    let i = 0;

    while (i < lines.length) {
        const line = lines[i];

        if (line.trim() === '') {
            i++;
            continue;
        }

        const fence = FENCE.exec(line);

        if (fence) {
            const code: string[] = [];
            const indent = indentOf(line);
            i++;

            while (i < lines.length && !lines[i].trim().startsWith(fence[1])) {
                code.push(lines[i].slice(Math.min(indent, indentOf(lines[i]))));
                i++;
            }

            i++;
            blocks.push({ type: 'code', text: code.join('\n') });
            continue;
        }

        const heading = HEADING.exec(line);

        if (heading) {
            blocks.push({ type: 'heading', children: parseInline(heading[1]) });
            i++;
            continue;
        }

        if (RULE.test(line)) {
            blocks.push({ type: 'rule' });
            i++;
            continue;
        }

        if (
            line.includes('|') &&
            i + 1 < lines.length &&
            lines[i + 1].includes('-') &&
            lines[i + 1].includes('|') &&
            DIVIDER.test(lines[i + 1])
        ) {
            const head = cells(line);
            const rows: Inline[][][] = [];
            i += 2;

            while (i < lines.length && lines[i].includes('|')) {
                rows.push(cells(lines[i]));
                i++;
            }

            blocks.push({ type: 'table', head, rows });
            continue;
        }

        if (line.trimStart().startsWith('>')) {
            const quote: string[] = [];

            while (i < lines.length && lines[i].trimStart().startsWith('>')) {
                quote.push(lines[i].trimStart().replace(/^>\s?/, ''));
                i++;
            }

            blocks.push({
                type: 'quote',
                children: parseInline(quote.join('\n')),
            });
            continue;
        }

        const first = ITEM.exec(line);

        if (first && depth < 5) {
            const indent = first[1].length;
            const ordered = /\d/.test(first[2]);
            const items: Block[][] = [];

            while (i < lines.length) {
                const item = ITEM.exec(lines[i]);

                if (
                    !item ||
                    item[1].length > indent + 1 ||
                    item[1].length < indent ||
                    /\d/.test(item[2]) !== ordered
                ) {
                    break;
                }

                const inner = [item[3]];
                i++;

                // Everything further to the right belongs to the item, and so does a line that
                // simply goes on.
                while (i < lines.length) {
                    const next = lines[i];

                    if (next.trim() === '') {
                        const after = lines[i + 1];

                        if (
                            after === undefined ||
                            after.trim() === '' ||
                            indentOf(after) <= indent
                        ) {
                            break;
                        }

                        inner.push('');
                    } else if (indentOf(next) > indent) {
                        inner.push(
                            next.slice(
                                Math.min(
                                    indentOf(next),
                                    indent + item[2].length + 1,
                                ),
                            ),
                        );
                    } else if (
                        ITEM.test(next) ||
                        FENCE.test(next) ||
                        HEADING.test(next) ||
                        inner[inner.length - 1] === ''
                    ) {
                        break;
                    } else {
                        inner.push(next);
                    }

                    i++;
                }

                items.push(parseLines(inner, depth + 1));

                // A blank line between two items does not end the list.
                if (
                    lines[i]?.trim() === '' &&
                    ITEM.exec(lines[i + 1] ?? '')?.[1].length === indent
                ) {
                    i++;
                }
            }

            blocks.push({
                type: 'list',
                ordered,
                start: ordered ? parseInt(first[2], 10) : 1,
                items,
            });
            continue;
        }

        const paragraph = [line.trim()];
        i++;

        while (
            i < lines.length &&
            lines[i].trim() !== '' &&
            !FENCE.test(lines[i]) &&
            !HEADING.test(lines[i]) &&
            !RULE.test(lines[i]) &&
            !ITEM.test(lines[i]) &&
            !lines[i].trimStart().startsWith('>')
        ) {
            paragraph.push(lines[i].trim());
            i++;
        }

        blocks.push({
            type: 'paragraph',
            children: parseInline(paragraph.join('\n')),
        });
    }

    return blocks;
}
