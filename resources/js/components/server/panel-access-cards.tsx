import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import PanelAccessController from '@/actions/App/Http/Controllers/PanelAccessController';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Trans } from '@/lib/trans';
import { useConfirmedAction } from '@/hooks/use-confirmed-action';
import { useT } from '@/hooks/use-t';

export type PanelAccess = {
    domain: string | null;
    username: string | null;
    addresses: string[];
    your_address: string;
    /** `your_address` is one of Cloudflare's servers, not the visitor. */
    through_cloudflare: boolean;
};

/** Both cards change what nginx does for the panel's own domain, so both ask for the password first. */
function useSave() {
    const confirmed = useConfirmedAction();
    const [busy, setBusy] = useState(false);

    const save = (
        action: { url: string },
        data: Record<string, string | boolean>,
        onSuccess?: () => void,
    ) =>
        void confirmed.run(() =>
            router.put(action.url, data, {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess,
            }),
        );

    return { save, busy, modal: confirmed.modal };
}

export function PanelAccessCards({ access }: { access: PanelAccess }) {
    const { t } = useT();
    const { errors } = usePage().props;

    return (
        <>
            {errors.access && <Alert variant="error">{errors.access}</Alert>}
            {access.domain === null && (
                <Alert variant="info">
                    {t(
                        'The panel has no domain yet. What you set here applies once it has one.',
                    )}
                </Alert>
            )}
            <div className="grid gap-6 xl:grid-cols-2">
                <LoginCard access={access} />
                <AddressCard access={access} />
            </div>
        </>
    );
}

function LoginCard({ access }: { access: PanelAccess }) {
    const { t } = useT();
    const { errors } = usePage().props;
    const { save, busy, modal } = useSave();
    const on = access.username !== null;
    const [username, setUsername] = useState(access.username ?? '');
    const [password, setPassword] = useState('');
    const [confirmation, setConfirmation] = useState('');

    const submit = (event: FormEvent) => {
        event.preventDefault();
        save(
            PanelAccessController.login(),
            {
                enabled: true,
                username,
                password,
                password_confirmation: confirmation,
            },
            () => {
                setPassword('');
                setConfirmation('');
            },
        );
    };

    return (
        <Card
            title={t('Password in front of the panel')}
            description={t(
                "nginx asks for a user name and password before anything of the panel's domain is shown. The panel's own sign-in stays.",
            )}
        >
            <form onSubmit={submit} className="space-y-4">
                <Input
                    label={t('User name')}
                    value={username}
                    onChange={(e) => setUsername(e.target.value)}
                    error={errors.username}
                    required
                    maxLength={32}
                />
                <Input
                    label={on ? t('New password') : t('Password')}
                    type="password"
                    autoComplete="new-password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    error={errors.password}
                    hint={
                        on
                            ? t('Leave it empty to keep the current one.')
                            : t('At least 12 characters.')
                    }
                    required={!on}
                />
                <Input
                    label={t('Repeat the password')}
                    type="password"
                    autoComplete="new-password"
                    value={confirmation}
                    onChange={(e) => setConfirmation(e.target.value)}
                    required={password !== ''}
                />
                <div className="flex flex-wrap gap-2">
                    <Button type="submit" loading={busy}>
                        {on ? t('Save') : t('Switch on')}
                    </Button>
                    {on && (
                        <Button
                            variant="soft"
                            disabled={busy}
                            onClick={() =>
                                save(PanelAccessController.login(), {
                                    enabled: false,
                                })
                            }
                        >
                            {t('Switch off')}
                        </Button>
                    )}
                </div>
            </form>
            <p className="text-sm text-base-content/70">
                <Trans
                    text="The API keeps working with its tokens, and webhooks are not asked. Forgotten the password? Run <c>sudo commypanel access:reset password</c> on the server."
                    components={{ c: <code /> }}
                />
            </p>
            {modal}
        </Card>
    );
}

function AddressCard({ access }: { access: PanelAccess }) {
    const { t } = useT();
    const { errors } = usePage().props;
    const { save, busy, modal } = useSave();
    const [text, setText] = useState(access.addresses.join('\n'));

    const mine = access.your_address;
    const listed = text.split(/[\s,]+/).includes(mine);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        save(PanelAccessController.addresses(), { addresses: text });
    };

    return (
        <Card
            data-guide="server.panel_access"
            title={t('Allowed addresses')}
            description={t(
                'Only these addresses can open the panel on its domain and the database tools there. Leave the list empty to allow every address.',
            )}
        >
            {access.through_cloudflare && (
                <Alert variant="warning">
                    {t(
                        'You reach the panel through Cloudflare. The server sees :ip, which is Cloudflare\'s address and not yours, so this list cannot tell visitors apart. Switch the panel\'s DNS record to "DNS only" (grey cloud) first, or restrict access in Cloudflare instead.',
                        { ip: mine },
                    )}
                </Alert>
            )}
            <form onSubmit={submit} className="space-y-4">
                <div className="w-full">
                    <label
                        className="mb-1 label-text block px-0!"
                        htmlFor="panel-addresses"
                    >
                        {t('IP addresses and networks, one per line')}
                    </label>
                    <textarea
                        id="panel-addresses"
                        className={`textarea min-h-28 w-full font-mono ${errors.addresses ? 'is-invalid' : ''}`}
                        placeholder={'203.0.113.7\n198.51.100.0/24'}
                        spellCheck={false}
                        autoComplete="off"
                        value={text}
                        onChange={(e) => setText(e.target.value)}
                        aria-invalid={errors.addresses ? true : undefined}
                    />
                    {errors.addresses && (
                        <p className="mt-1 text-sm text-error" role="alert">
                            {errors.addresses}
                        </p>
                    )}
                    {!access.through_cloudflare && (
                        <p className="mt-1 text-sm text-base-content/70">
                            {t('The server sees you as :ip.', { ip: mine })}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button type="submit" loading={busy}>
                        {t('Save')}
                    </Button>
                    {!listed && !access.through_cloudflare && (
                        <Button
                            variant="soft"
                            onClick={() =>
                                setText(
                                    `${text.trim()}${text.trim() === '' ? '' : '\n'}${mine}`,
                                )
                            }
                        >
                            {t('Add my address (:ip)', { ip: mine })}
                        </Button>
                    )}
                </div>
            </form>
            <p className="text-sm text-base-content/70">
                <Trans
                    text="The panel's address by IP stays open to everyone; close its port in your firewall if you do not want that. Locked out, for example after your address changed? Run <c>sudo commypanel access:reset addresses</c> on the server."
                    components={{ c: <code /> }}
                />
            </p>
            <p className="text-sm text-base-content/70">
                {t(
                    "Webhooks are always let through. If the domain goes through a proxy such as Cloudflare, nginx sees the proxy's addresses, not your own.",
                )}
            </p>
            {modal}
        </Card>
    );
}
