import { Link } from '@inertiajs/react';
import { Check, Copy } from 'lucide-react';
import { useState } from 'react';
import { useT } from '@/hooks/use-t';
import { parseMarkdown } from '@/lib/markdown';
import type { Block, Inline } from '@/lib/markdown';

function Text({ parts }: { parts: Inline[] }) {
    return parts.map((part, i) => {
        switch (part.type) {
            case 'text':
                return <span key={i}>{part.text}</span>;
            case 'code':
                return (
                    <code
                        key={i}
                        className="rounded bg-base-200 px-1 py-0.5 font-mono text-[0.9em] break-words"
                    >
                        {part.text}
                    </code>
                );
            case 'strong':
                return (
                    <strong key={i} className="font-semibold">
                        <Text parts={part.children} />
                    </strong>
                );
            case 'em':
                return (
                    <em key={i}>
                        <Text parts={part.children} />
                    </em>
                );
            case 'link':
                return part.internal ? (
                    <Link
                        key={i}
                        href={part.href}
                        className="link break-words link-primary"
                    >
                        <Text parts={part.children} />
                    </Link>
                ) : (
                    <a
                        key={i}
                        href={part.href}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="link break-words link-primary"
                    >
                        <Text parts={part.children} />
                    </a>
                );
        }
    });
}

function Code({ text }: { text: string }) {
    const { t } = useT();
    const [copied, setCopied] = useState(false);

    const copy = () => {
        void navigator.clipboard?.writeText(text).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        });
    };

    return (
        <div className="relative">
            <pre className="overflow-x-auto rounded-field bg-base-200 p-3 pr-10 font-mono text-xs leading-5">
                <code>{text}</code>
            </pre>
            <button
                type="button"
                onClick={copy}
                aria-label={copied ? t('Copied') : t('Copy')}
                className="btn absolute top-1 right-1 btn-circle btn-text btn-xs"
            >
                {copied ? (
                    <Check className="size-3.5" aria-hidden />
                ) : (
                    <Copy className="size-3.5" aria-hidden />
                )}
            </button>
        </div>
    );
}

function Blocks({ blocks }: { blocks: Block[] }) {
    return blocks.map((block, i) => {
        switch (block.type) {
            case 'heading':
                return (
                    <p key={i} className="font-semibold">
                        <Text parts={block.children} />
                    </p>
                );
            case 'paragraph':
                return (
                    <p key={i} className="break-words whitespace-pre-line">
                        <Text parts={block.children} />
                    </p>
                );
            case 'quote':
                return (
                    <blockquote
                        key={i}
                        className="border-l-2 border-base-300 pl-3 whitespace-pre-line text-base-content/70"
                    >
                        <Text parts={block.children} />
                    </blockquote>
                );
            case 'code':
                return <Code key={i} text={block.text} />;
            case 'rule':
                return <hr key={i} className="border-base-300" />;
            case 'list': {
                const items = block.items.map((item, j) => (
                    <li key={j} className="space-y-2 pl-1">
                        <Blocks blocks={item} />
                    </li>
                ));

                return block.ordered ? (
                    <ol
                        key={i}
                        start={block.start}
                        className="list-decimal space-y-1.5 pl-5"
                    >
                        {items}
                    </ol>
                ) : (
                    <ul key={i} className="list-disc space-y-1.5 pl-5">
                        {items}
                    </ul>
                );
            }
            case 'table':
                return (
                    <div key={i} className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead>
                                <tr>
                                    {block.head.map((cell, j) => (
                                        <th
                                            key={j}
                                            className="border-b border-base-300 py-1.5 pr-3 font-semibold"
                                        >
                                            <Text parts={cell} />
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {block.rows.map((row, j) => (
                                    <tr key={j}>
                                        {row.map((cell, k) => (
                                            <td
                                                key={k}
                                                className="border-b border-base-300 py-1.5 pr-3 align-top"
                                            >
                                                <Text parts={cell} />
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                );
        }
    });
}

/** What the assistant wrote. See `lib/markdown.ts` for what is let through. */
export function Markdown({ text }: { text: string }) {
    return (
        <div className="min-w-0 space-y-3 text-sm leading-6">
            <Blocks blocks={parseMarkdown(text)} />
        </div>
    );
}
