import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type TwoFactorUrls = {
    enable: string;
    confirm: string;
    disable: string;
    qr: string;
    recovery: string;
};

export default function TwoFactorSettings({
    enabled,
    pending,
    urls,
}: {
    enabled: boolean;
    pending: boolean;
    urls: TwoFactorUrls;
}) {
    const { t } = useTrans();
    const change = useForm({});
    const confirm = useForm({ code: '' });
    const [qr, setQr] = useState('');
    const [codes, setCodes] = useState<string[]>([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const busy = change.processing || confirm.processing || loading;

    async function load(details: 'qr' | 'recovery') {
        setLoading(true);
        setError('');
        try {
            const response = await fetch(urls[details], {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (!response.ok) {
                throw new Error('Two-factor details request failed');
            }
            if (details === 'qr') {
                const data: { svg?: string } = await response.json();
                if (!data.svg) {
                    throw new Error('Two-factor setup is unavailable');
                }
                setQr(data.svg);
            } else {
                setCodes(await response.json());
            }
        } catch {
            setError(
                t(
                    'Unable to load two-factor details. Refresh the page and confirm your password again.',
                ),
            );
        } finally {
            setLoading(false);
        }
    }

    return (
        <section className="space-y-3 border-t pt-6">
            <Heading variant="small" title={t('Two-factor authentication')} />
            {!enabled && !pending && (
                <Button
                    type="button"
                    disabled={busy}
                    onClick={() =>
                        change.post(urls.enable, { preserveScroll: true })
                    }
                >
                    {t('Set up two-factor authentication')}
                </Button>
            )}
            {pending && (
                <>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Scan the QR code with your authenticator app, then enter its current code.',
                        )}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy}
                        onClick={() => void load('qr')}
                    >
                        {t('Show setup QR code')}
                    </Button>
                    {qr && (
                        <img
                            className="size-44 bg-white p-2"
                            src={`data:image/svg+xml,${encodeURIComponent(qr)}`}
                            alt={t('Authenticator setup QR code')}
                        />
                    )}
                    <form
                        className="space-y-2"
                        onSubmit={(event) => {
                            event.preventDefault();
                            confirm.post(urls.confirm, {
                                preserveScroll: true,
                                onSuccess: () => {
                                    setQr('');
                                    confirm.reset();
                                },
                            });
                        }}
                    >
                        <label className="grid max-w-64 gap-1 text-sm">
                            {t('Authenticator code')}
                            <Input
                                required
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                dir="ltr"
                                value={confirm.data.code}
                                onChange={(event) =>
                                    confirm.setData('code', event.target.value)
                                }
                            />
                        </label>
                        <InputError message={confirm.errors.code} />
                        <Button disabled={busy}>{t('Confirm setup')}</Button>
                    </form>
                </>
            )}
            {enabled && (
                <>
                    <p className="text-sm">
                        {t('Two-factor authentication is enabled.')}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() =>
                                codes.length
                                    ? setCodes([])
                                    : void load('recovery')
                            }
                        >
                            {codes.length
                                ? t('Hide recovery codes')
                                : t('Show recovery codes')}
                        </Button>
                        {codes.length > 0 && (
                            <Button
                                type="button"
                                variant="outline"
                                disabled={busy}
                                onClick={() => {
                                    if (
                                        window.confirm(
                                            t(
                                                'Replace the existing recovery codes?',
                                            ),
                                        )
                                    ) {
                                        setCodes([]);
                                        change.post(urls.recovery, {
                                            preserveScroll: true,
                                            onSuccess: () =>
                                                void load('recovery'),
                                        });
                                    }
                                }}
                            >
                                {t('Regenerate recovery codes')}
                            </Button>
                        )}
                    </div>
                    {codes.length > 0 && (
                        <ul
                            className="space-y-1 rounded-md border p-3 font-mono text-sm"
                            dir="ltr"
                        >
                            {codes.map((code) => (
                                <li key={code}>{code}</li>
                            ))}
                        </ul>
                    )}
                </>
            )}
            {(pending || enabled) && (
                <Button
                    type="button"
                    variant="outline"
                    disabled={busy}
                    onClick={() => {
                        if (
                            window.confirm(
                                t(
                                    enabled
                                        ? 'Disable two-factor authentication?'
                                        : 'Cancel two-factor setup?',
                                ),
                            )
                        ) {
                            change.delete(urls.disable, {
                                preserveScroll: true,
                                onSuccess: () => {
                                    setQr('');
                                    setCodes([]);
                                },
                            });
                        }
                    }}
                >
                    {t(
                        enabled
                            ? 'Disable two-factor authentication'
                            : 'Cancel setup',
                    )}
                </Button>
            )}
            <InputError message={error} />
            {Object.entries(
                change.errors as Record<string, string | undefined>,
            ).map(([field, message]) => (
                <InputError key={field} message={message} />
            ))}
        </section>
    );
}
