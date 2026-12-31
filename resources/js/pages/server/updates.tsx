import { router } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import ServerUpdatesController from '@/actions/App/Http/Controllers/ServerUpdatesController';
import { ServerLayout } from '@/components/server/server-layout';
import { StateMark } from '@/components/server/state-mark';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { CommandBox } from '@/components/ui/command-box';
import { useProgress } from '@/hooks/use-progress';
import { useT } from '@/hooks/use-t';
import { timeAgo } from '@/lib/format';
import { useCan } from '@/lib/permissions';

type Pending = {
    name: string;
    installed: string;
    candidate: string;
    component: 'nginx' | 'php' | 'docker';
    kind: 'security' | 'vendor' | 'update';
};

type Snapshot = {
    checked_at: number;
    unreachable: boolean;
    supported: boolean;
    lists_refreshed_at: number | null;
    packages: Pending[];
    restarts: string[];
    error: string | null;
};

type Props = {
    error: string | null;
    snapshot: Snapshot | null;
    checking: boolean;
};

const iso = (seconds: number) => new Date(seconds * 1000).toISOString();

/** The package lists are refreshed about daily; a few days old means newer updates may not show. */
const STALE_DAYS = 3;

export default function Updates({ error, snapshot, checking }: Props) {
    const { t, tn } = useT();
    const can = useCan();
    // The time of the answer a person asked to replace: we wait until it changes.
    const [asked, setAsked] = useState<number | null>(null);
    const waiting =
        checking || (asked !== null && snapshot?.checked_at === asked);

    useProgress({ active: waiting, only: ['snapshot', 'checking'] });

    const ask = () =>
        router.post(
            ServerUpdatesController.check(),
            {},
            {
                preserveScroll: true,
                onSuccess: () => setAsked(snapshot?.checked_at ?? 0),
            },
        );

    const packages = snapshot?.packages ?? [];
    const restarts = snapshot?.restarts ?? [];
    const security = packages.filter((p) => p.kind === 'security').length;
    const staleLists =
        snapshot?.lists_refreshed_at != null &&
        Date.now() / 1000 - snapshot.lists_refreshed_at > STALE_DAYS * 86400;
    const hasWork = packages.length > 0 || restarts.length > 0;

    const kindLabel = (kind: Pending['kind']) =>
        kind === 'security'
            ? t('Security')
            : kind === 'vendor'
              ? t('Other repository')
              : t('Update');
    const kindClass = (kind: Pending['kind']) =>
        kind === 'security'
            ? 'badge-error'
            : kind === 'vendor'
              ? 'badge-info'
              : 'badge-neutral';

    return (
        <ServerLayout active="updates" error={error}>
            <Card
                data-guide="server.updates"
                title={t('Updates for nginx, PHP and Docker')}
                description={t(
                    'CommyPanel only looks. It never installs an update or restarts a service for you.',
                )}
                actions={
                    can('server.manage') && (
                        <Button
                            variant="soft"
                            size="sm"
                            loading={waiting}
                            onClick={ask}
                        >
                            <RefreshCw className="size-4" aria-hidden />
                            {t('Check again')}
                        </Button>
                    )
                }
            >
                {snapshot === null ? (
                    <p className="text-sm text-base-content/70">
                        {t('Looking for updates...')}
                    </p>
                ) : (
                    <div className="space-y-4">
                        {snapshot.unreachable && (
                            <Alert variant="warning">
                                {t(
                                    'The CommyPanel agent could not be asked just now. This is the last answer it gave.',
                                )}
                            </Alert>
                        )}
                        {!snapshot.supported && (
                            <Alert variant="info">
                                {t(
                                    'Update checks need apt, which this server does not have. Only the restart check below works here.',
                                )}
                            </Alert>
                        )}
                        {snapshot.error && (
                            <Alert variant="warning">{snapshot.error}</Alert>
                        )}
                        {staleLists && snapshot.lists_refreshed_at && (
                            <Alert variant="warning">
                                {t(
                                    'The system last refreshed its package lists :when, so newer updates may not show here. Run sudo apt-get update on the server.',
                                    {
                                        when: timeAgo(
                                            iso(snapshot.lists_refreshed_at),
                                        ),
                                    },
                                )}
                            </Alert>
                        )}

                        {snapshot.supported && !snapshot.error && (
                            <StateMark
                                tone={
                                    security > 0
                                        ? 'bad'
                                        : packages.length > 0
                                          ? 'unknown'
                                          : 'good'
                                }
                                label={
                                    packages.length === 0
                                        ? t('Everything is up to date')
                                        : security > 0
                                          ? tn(
                                                'one::count security update is waiting|other::count security updates are waiting',
                                                security,
                                            )
                                          : tn(
                                                'one::count update is waiting|other::count updates are waiting',
                                                packages.length,
                                            )
                                }
                            />
                        )}

                        {packages.length > 0 && (
                            <div className="overflow-x-auto">
                                <table className="table text-sm">
                                    <thead>
                                        <tr>
                                            <th>{t('Package')}</th>
                                            <th>{t('Installed')}</th>
                                            <th>{t('Available')}</th>
                                            <th>{t('Source')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {packages.map((p) => (
                                            <tr key={p.name}>
                                                <td className="font-medium">
                                                    {p.name}
                                                </td>
                                                <td className="font-mono text-xs">
                                                    {p.installed}
                                                </td>
                                                <td className="font-mono text-xs">
                                                    {p.candidate}
                                                </td>
                                                <td>
                                                    <span
                                                        className={`badge-soft badge ${kindClass(p.kind)}`}
                                                    >
                                                        {kindLabel(p.kind)}
                                                    </span>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        <p className="text-xs text-base-content/60">
                            {snapshot.lists_refreshed_at
                                ? t(
                                      'Checked :checked. The system refreshed its package lists :lists.',
                                      {
                                          checked: timeAgo(
                                              iso(snapshot.checked_at),
                                          ),
                                          lists: timeAgo(
                                              iso(snapshot.lists_refreshed_at),
                                          ),
                                      },
                                  )
                                : t('Checked :checked.', {
                                      checked: timeAgo(
                                          iso(snapshot.checked_at),
                                      ),
                                  })}
                        </p>
                    </div>
                )}
            </Card>

            {restarts.length > 0 && (
                <Card
                    title={t('Restart needed')}
                    description={t(
                        'An update replaced the program on disk, but the running service still uses the old one. A reload is not enough: it has to be restarted.',
                    )}
                >
                    <div className="space-y-3">
                        {restarts.map((service) => (
                            <div key={service} className="space-y-1">
                                <CommandBox
                                    command={`sudo systemctl restart ${service}`}
                                />
                                {service === 'docker' && (
                                    <p className="text-xs text-warning">
                                        {t(
                                            'Restarting Docker stops the containers unless Docker has live-restore switched on, so your apps are down for a moment.',
                                        )}
                                    </p>
                                )}
                            </div>
                        ))}
                    </div>
                </Card>
            )}

            {hasWork && (
                <Card
                    title={t('How to update')}
                    description={t('Run this on the server when it suits you.')}
                >
                    <div className="space-y-3">
                        {packages.length > 0 && (
                            <CommandBox command="sudo apt-get update && sudo apt-get upgrade" />
                        )}
                        <p className="text-sm text-base-content/70">
                            {t(
                                'To hear about new updates in a chat or by webhook, switch on the update events for a channel under Settings > Notifications.',
                            )}
                        </p>
                    </div>
                </Card>
            )}
        </ServerLayout>
    );
}
