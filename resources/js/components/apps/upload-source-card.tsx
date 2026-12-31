import { useForm } from '@inertiajs/react';
import { Download, Upload } from 'lucide-react';
import { useRef } from 'react';
import type { FormEvent } from 'react';
import AppSourceController from '@/actions/App/Http/Controllers/AppSourceController';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useConfirmedAction } from '@/hooks/use-confirmed-action';
import { useT } from '@/hooks/use-t';
import { formatBytes, formatDate } from '@/lib/format';

export type Uploads = {
    files: { name: string; size: number; created: number }[];
    keep: number;
};

/** Replace the project of an app created from an upload. */
export function UploadSourceCard({
    slug,
    uploads,
}: {
    slug: string;
    uploads: Uploads | null;
}) {
    const { t } = useT();
    const confirmed = useConfirmedAction();
    const input = useRef<HTMLInputElement>(null);
    const form = useForm<{ archive: File | null }>({ archive: null });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (!form.data.archive) return;
        form.post(AppSourceController.upload(slug).url, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                if (input.current) input.current.value = '';
            },
        });
    };

    return (
        <Card
            data-guide="app.source"
            title={t('Project files')}
            description={t(
                'This app runs the project you uploaded. Upload a .zip or .tar.gz to replace it, then press Deploy.',
            )}
        >
            <form onSubmit={submit} className="space-y-4">
                <div className="w-full">
                    <label
                        htmlFor="archive"
                        className="mb-1 label-text block px-0!"
                    >
                        {t('New project archive')}
                    </label>
                    <input
                        ref={input}
                        id="archive"
                        type="file"
                        accept=".zip,.tar.gz,.tgz,application/zip,application/gzip"
                        className="input w-full"
                        onChange={(e) =>
                            form.setData('archive', e.target.files?.[0] ?? null)
                        }
                    />
                    {form.errors.archive && (
                        <span className="mt-1 block text-sm text-error">
                            {form.errors.archive}
                        </span>
                    )}
                </div>
                {form.progress && (
                    <progress
                        className="progress w-full progress-primary"
                        value={form.progress.percentage}
                        max={100}
                    />
                )}
                <Button
                    type="submit"
                    disabled={!form.data.archive}
                    loading={form.processing}
                >
                    <Upload className="size-4" aria-hidden />
                    {t('Upload')}
                </Button>
            </form>
            {uploads !== null && uploads.files.length > 0 && (
                <div className="mt-6 min-w-0">
                    <h3 className="text-sm font-medium">
                        {t('Earlier uploads')}
                    </h3>
                    <p className="text-sm text-base-content/70">
                        {t(
                            'The newest :keep are kept on this server. To go back to one, download it and upload it again.',
                            { keep: uploads.keep },
                        )}
                    </p>
                    <ul className="mt-2 divide-y divide-base-300">
                        {uploads.files.map((file) => (
                            <li
                                key={file.name}
                                className="flex items-center justify-between gap-3 py-2 text-sm"
                            >
                                <span className="min-w-0">
                                    {formatDate(
                                        new Date(
                                            file.created * 1000,
                                        ).toISOString(),
                                    )}
                                    <span className="ml-2 text-base-content/60">
                                        {formatBytes(file.size)}
                                    </span>
                                </span>
                                <Button
                                    size="sm"
                                    variant="soft"
                                    aria-label={t('Download :name', {
                                        name: file.name,
                                    })}
                                    onClick={() =>
                                        void confirmed.run(() => {
                                            window.location.href =
                                                AppSourceController.download({
                                                    app: slug,
                                                    file: file.name,
                                                }).url;
                                        })
                                    }
                                >
                                    <Download className="size-4" aria-hidden />
                                    {t('Download')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {confirmed.modal}
        </Card>
    );
}
