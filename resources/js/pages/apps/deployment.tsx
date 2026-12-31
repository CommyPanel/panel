import { Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import AppController from '@/actions/App/Http/Controllers/AppController';
import { CommitRef } from '@/components/apps/commit-ref';
import { ExplainButton } from '@/components/assistant/explain-button';
import { PageHeader } from '@/components/page-header';
import { Alert } from '@/components/ui/alert';
import { DeploymentStages } from '@/components/apps/deployment-stages';
import {
    RolledBackNotice,
    RolloutPanel,
    WatchPanel,
} from '@/components/apps/safe-deploy-panels';
import { Card } from '@/components/ui/card';
import { StatusBadge } from '@/components/ui/status-badge';
import { useT } from '@/hooks/use-t';
import AppLayout from '@/layouts/app-layout';
import { formatDate } from '@/lib/format';
import type { DeploymentDetail, SafeDeployInfo } from '@/types';

type Props = {
    app: { slug: string; name: string };
    deployment: DeploymentDetail;
    safe: SafeDeployInfo;
};

// Fast enough that the log feels live; polling stops as soon as the deployment has finished.
const POLL_MS = 1000;
// A rollout or a watch changes every few seconds, not every second.
const SLOW_POLL_MS = 5000;

export default function Deployment({ app, deployment, safe }: Props) {
    const { t } = useT();
    const logRef = useRef<HTMLPreElement>(null);

    // Still being made, or live and being watched: keep the page up to date.
    const watching = deployment.watch?.state === 'watching';
    const interval = !deployment.finished
        ? deployment.status === 'rollout'
            ? SLOW_POLL_MS
            : POLL_MS
        : watching
          ? SLOW_POLL_MS
          : null;

    useEffect(() => {
        if (interval === null) return;

        const timer = setInterval(
            () => router.reload({ only: ['deployment', 'safe'] }),
            interval,
        );

        return () => clearInterval(timer);
    }, [interval]);

    useEffect(() => {
        const log = logRef.current;
        if (!log) return;

        // Follow the output unless the reader has scrolled up.
        const nearBottom =
            log.scrollHeight - log.scrollTop - log.clientHeight < 80;
        if (nearBottom) log.scrollTop = log.scrollHeight;
    }, [deployment.log]);

    const waitingText =
        deployment.status === 'queued'
            ? t('Waiting for a worker to pick this up...')
            : t('Working. Output appears here as soon as there is some...');

    const rows: [string, ReactNode][] = [
        [t('Started'), formatDate(deployment.created_at)],
        [t('Finished'), formatDate(deployment.finished_at)],
        [
            t('Commit'),
            deployment.commit ? (
                <CommitRef
                    commit={deployment.commit}
                    url={deployment.commit_url}
                />
            ) : (
                '-'
            ),
        ],
        [
            t('Mode'),
            deployment.strategy === 'stop_first'
                ? t('Stop the old version first')
                : t('Zero downtime'),
        ],
        [
            t('Type'),
            deployment.is_rollback
                ? t('Rollback')
                : deployment.is_apply
                  ? t('Apply changes')
                  : t('Deploy'),
        ],
    ];

    return (
        <AppLayout title={`${app.name} #${deployment.number}`}>
            <PageHeader
                title={`${app.name} #${deployment.number}`}
                badge={<StatusBadge status={deployment.status} />}
                actions={
                    <Link
                        href={AppController.show(app.slug)}
                        className="btn btn-text"
                    >
                        <ArrowLeft className="size-4" aria-hidden />
                        {t('Back to app')}
                    </Link>
                }
            />

            {deployment.status === 'failed' && (
                <Alert variant="error">
                    <div className="flex w-full flex-wrap items-center justify-between gap-3">
                        <span className="min-w-0 flex-1 basis-64 break-words">
                            {deployment.error ?? t('This deployment failed.')}
                        </span>
                        <ExplainButton
                            deployment={{
                                app: app.slug,
                                name: app.name,
                                deployment: deployment.number,
                            }}
                        />
                    </div>
                </Alert>
            )}
            {deployment.status === 'rolled_back' && (
                <RolledBackNotice slug={app.slug} deployment={deployment} />
            )}

            <div className="grid items-start gap-6 xl:grid-cols-3">
                <div className="min-w-0 xl:col-span-2">
                    <Card data-guide="app.deployment_log" title={t('Log')}>
                        <pre
                            ref={logRef}
                            aria-live="polite"
                            className="max-h-[36rem] min-h-48 w-full overflow-auto rounded-field border border-base-300 bg-base-200 p-4 font-mono text-xs leading-relaxed whitespace-pre-wrap"
                        >
                            {deployment.log || waitingText}
                        </pre>
                    </Card>
                </div>
                <div className="min-w-0 space-y-6">
                    {safe.rollout && (
                        <RolloutPanel
                            slug={app.slug}
                            rollout={safe.rollout}
                            traffic={safe.traffic}
                        />
                    )}
                    {deployment.watch && !safe.rollout && (
                        <WatchPanel
                            slug={app.slug}
                            deployment={deployment}
                            traffic={safe.traffic}
                            previous={safe.traffic?.previous_number ?? null}
                        />
                    )}
                    <Card title={t('Progress')}>
                        <DeploymentStages
                            stage={deployment.stage}
                            status={deployment.status}
                            isRollback={
                                deployment.is_rollback || deployment.is_apply
                            }
                            hasReleaseCommand={deployment.has_release_command}
                        />
                    </Card>
                    <Card title={t('Details')}>
                        <dl className="divide-y divide-base-300 text-sm">
                            {rows.map(([label, value]) => (
                                <div
                                    key={label}
                                    className="flex justify-between gap-4 py-2"
                                >
                                    <dt className="text-base-content/70">
                                        {label}
                                    </dt>
                                    <dd className="font-medium">{value}</dd>
                                </div>
                            ))}
                        </dl>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
