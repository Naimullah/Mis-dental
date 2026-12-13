import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const labels: Record<string, string> = {
    active: 'Active',
    expired: 'Expired',
    revoked: 'Revoked',
    registration: 'Registration',
    verified_visit: 'Verified visit',
    manual_approval: 'Manual approval',
    referral: 'Referral',
    care: 'Care',
    follow_up: 'Follow-up',
};
const selectClass = 'min-h-9 rounded-md border bg-background px-2';

type Grant = {
    id: number;
    branch_id: number;
    branch: string;
    basis: string;
    purpose: string;
    status: string;
    grantedBy: number;
    grantedAt: string;
    expiresAt: string | null;
    revokedBy: number | null;
    revokedAt: string | null;
    canRevoke: boolean;
};

type Props = {
    base: string;
    profile: string;
    patientId: number;
    destinations: { id: number; name: string }[];
    purposes: Record<string, string[]>;
    canRevokeById: boolean;
    filters: { q?: string; status?: string; sort?: string };
    grants: {
        data: Grant[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    errors?: Record<string, string>;
};

export default function BranchAccess({
    base,
    profile,
    patientId,
    destinations,
    purposes,
    canRevokeById,
    filters,
    grants,
    errors = {},
}: Props) {
    const { t, direction } = useTrans();
    const [busy, setBusy] = useState(false);
    const [basis, setBasis] = useState('');
    const [branch, setBranch] = useState('');
    const [purpose, setPurpose] = useState('');
    const [confirmId, setConfirmId] = useState<string | null>(null);
    const [localError, setLocalError] = useState('');
    const [success, setSuccess] = useState('');
    const options = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setLocalError('');
            setSuccess('');
        },
        onFinish: () => setBusy(false),
        onHttpException: (response: { status: number }) => {
            setLocalError(
                t(
                    response.status === 403
                        ? 'Access denied'
                        : 'The grant request could not be completed.',
                ),
            );
            return false;
        },
        onNetworkError: () => {
            setLocalError(t('The grant request could not be completed.'));
            return false;
        },
    };

    function create(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const expiry = new FormData(form).get('expires_at');
        const date =
            typeof expiry === 'string' && expiry ? new Date(expiry) : null;
        if (date && Number.isNaN(date.getTime())) {
            setLocalError(
                t('Enter a valid grant expiry with a UTC offset and seconds.'),
            );
            return;
        }
        router.post(
            base,
            {
                patient_id: patientId,
                branch_id: branch,
                grant_basis: basis,
                purpose,
                expires_at:
                    date?.toISOString().replace(/\.\d{3}Z$/, 'Z') ?? null,
            },
            {
                ...options,
                onSuccess: () => {
                    form.reset();
                    setBasis('');
                    setBranch('');
                    setPurpose('');
                    setSuccess(t('Branch access granted.'));
                },
            },
        );
    }

    function revoke() {
        if (confirmId === null) return;
        router.patch(
            `${base}/${confirmId}`,
            {},
            {
                ...options,
                onError: () => setConfirmId(null),
                onHttpException: (response) => {
                    setConfirmId(null);
                    return options.onHttpException(response);
                },
                onNetworkError: () => {
                    setConfirmId(null);
                    return options.onNetworkError();
                },
                onSuccess: () => {
                    setConfirmId(null);
                    setSuccess(t('Branch access revoked.'));
                },
            },
        );
    }

    return (
        <main className="space-y-6 p-4 md:p-6" dir={direction} aria-busy={busy}>
            <Head title={t('Patient branch access')} />
            <Link className="underline" href={profile}>
                {t('Patient profile')}
            </Link>
            <Heading title={t('Patient branch access')} />
            {busy && <p role="status">{t('Loading…')}</p>}
            {success && <p role="status">{success}</p>}
            {(localError || Object.keys(errors).length > 0) && (
                <div role="alert">
                    <InputError message={localError} />
                    {Object.entries(errors).map(([field, message]) => (
                        <InputError key={field} message={message} />
                    ))}
                </div>
            )}
            {destinations.length > 0 && (
                <form
                    id="new-grant"
                    className="space-y-3 rounded-lg border p-4"
                    onSubmit={create}
                >
                    <h2 className="font-semibold">
                        {t('Create branch grant')}
                    </h2>
                    <fieldset
                        disabled={busy}
                        className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4"
                    >
                        <label className="grid gap-1">
                            {t('Destination branch')}
                            <select
                                className={selectClass}
                                required
                                value={branch}
                                onChange={(event) =>
                                    setBranch(event.target.value)
                                }
                            >
                                <option value="">{t('Select branch')}</option>
                                {destinations.map((item) => (
                                    <option key={item.id} value={item.id}>
                                        {item.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="grid gap-1">
                            {t('Grant basis')}
                            <select
                                className={selectClass}
                                required
                                value={basis}
                                onChange={(event) => {
                                    setBasis(event.target.value);
                                    setPurpose('');
                                }}
                            >
                                <option value="">
                                    {t('Select grant basis')}
                                </option>
                                {Object.keys(purposes).map((key) => (
                                    <option key={key} value={key}>
                                        {t(labels[key])}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="grid gap-1">
                            {t('Grant purpose')}
                            <select
                                className={selectClass}
                                required
                                disabled={!basis}
                                value={purpose}
                                onChange={(event) =>
                                    setPurpose(event.target.value)
                                }
                            >
                                <option value="">
                                    {t('Select grant purpose')}
                                </option>
                                {purposes[basis]?.map((key) => (
                                    <option key={key} value={key}>
                                        {t(labels[key])}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="grid gap-1">
                            {t('Grant expiry (local time)')}
                            <Input
                                name="expires_at"
                                type="datetime-local"
                                required={Boolean(
                                    basis && basis !== 'registration',
                                )}
                            />
                        </label>
                    </fieldset>
                    <Button disabled={busy} type="submit">
                        {t('Grant branch access')}
                    </Button>
                </form>
            )}
            <section className="space-y-3">
                <h2 className="font-semibold">{t('Grant history')}</h2>
                <form
                    className="flex flex-wrap items-end gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const values = Object.fromEntries(
                            new FormData(event.currentTarget),
                        );
                        router.get(base, values, {
                            ...options,
                            preserveState: true,
                        });
                    }}
                >
                    <label className="grid gap-1">
                        {t('Grant ID')}
                        <Input
                            type="number"
                            min="1"
                            name="q"
                            defaultValue={filters.q}
                        />
                    </label>
                    <label className="grid gap-1">
                        {t('Status')}
                        <select
                            className={selectClass}
                            name="status"
                            defaultValue={filters.status ?? ''}
                        >
                            <option value="">{t('All')}</option>
                            {['active', 'expired', 'revoked'].map((status) => (
                                <option key={status} value={status}>
                                    {t(labels[status])}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="grid gap-1">
                        {t('Sort by')}
                        <select
                            className={selectClass}
                            name="sort"
                            defaultValue={filters.sort ?? 'desc'}
                        >
                            <option value="desc">{t('Newest first')}</option>
                            <option value="asc">{t('Oldest first')}</option>
                        </select>
                    </label>
                    <Button disabled={busy} type="submit">
                        {t('Search')}
                    </Button>
                </form>
                {grants.data.length === 0 ? (
                    <p>{t('No branch grants found.')}</p>
                ) : (
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full text-start text-sm">
                            <thead>
                                <tr className="border-b">
                                    {[
                                        'Grant ID',
                                        'Destination branch',
                                        'Grant basis',
                                        'Status',
                                        'Grant history',
                                        'Actions',
                                    ].map((label) => (
                                        <th
                                            key={label}
                                            scope="col"
                                            className="p-3 text-start"
                                        >
                                            {t(label)}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {grants.data.map((grant) => (
                                    <tr
                                        className="border-b align-top last:border-0"
                                        key={grant.id}
                                    >
                                        <td className="p-3">
                                            <bdi>{grant.id}</bdi>
                                        </td>
                                        <td className="p-3">{grant.branch}</td>
                                        <td className="p-3">
                                            {t(labels[grant.basis])}
                                            <br />
                                            {t(labels[grant.purpose])}
                                        </td>
                                        <td className="p-3">
                                            {t(labels[grant.status])}
                                        </td>
                                        <td className="space-y-1 p-3">
                                            <div>
                                                {t('Granted by')}{' '}
                                                <bdi>
                                                    {grant.grantedBy} ·{' '}
                                                    {grant.grantedAt}
                                                </bdi>
                                            </div>
                                            {grant.expiresAt && (
                                                <div>
                                                    {t('Expires at')}{' '}
                                                    <bdi>{grant.expiresAt}</bdi>
                                                </div>
                                            )}
                                            {grant.revokedAt && (
                                                <div>
                                                    {t('Revoked by')}{' '}
                                                    <bdi>
                                                        {grant.revokedBy} ·{' '}
                                                        {grant.revokedAt}
                                                    </bdi>
                                                </div>
                                            )}
                                        </td>
                                        <td className="space-y-2 p-3">
                                            {grant.canRevoke && (
                                                <Button
                                                    variant="outline"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        setConfirmId(
                                                            String(grant.id),
                                                        )
                                                    }
                                                >
                                                    {t('Revoke')}
                                                </Button>
                                            )}
                                            {grant.status !== 'active' &&
                                                purposes[grant.basis] &&
                                                destinations.some(
                                                    (destination) =>
                                                        destination.id ===
                                                        grant.branch_id,
                                                ) && (
                                                    <Button
                                                        asChild
                                                        variant="outline"
                                                    >
                                                        <a
                                                            href="#new-grant"
                                                            onClick={() => {
                                                                setBranch(
                                                                    String(
                                                                        grant.branch_id,
                                                                    ),
                                                                );
                                                                setBasis(
                                                                    grant.basis,
                                                                );
                                                                setPurpose(
                                                                    grant.purpose,
                                                                );
                                                            }}
                                                        >
                                                            {t(
                                                                'Create fresh grant',
                                                            )}
                                                        </a>
                                                    </Button>
                                                )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <nav className="flex gap-3" aria-label={t('Pagination')}>
                    {grants.prev_page_url && (
                        <Link href={grants.prev_page_url}>{t('Previous')}</Link>
                    )}
                    {grants.next_page_url && (
                        <Link href={grants.next_page_url}>{t('Next')}</Link>
                    )}
                </nav>
            </section>
            {canRevokeById && (
                <form
                    className="flex items-end gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const grant = new FormData(event.currentTarget).get(
                            'grant',
                        );
                        if (
                            typeof grant === 'string' &&
                            /^[1-9][0-9]*$/.test(grant)
                        ) {
                            setConfirmId(grant);
                        }
                    }}
                >
                    <label className="grid gap-1">
                        {t('Grant ID')}
                        <Input name="grant" type="number" min="1" required />
                    </label>
                    <Button type="submit" variant="outline" disabled={busy}>
                        {t('Revoke by grant ID')}
                    </Button>
                </form>
            )}
            <Dialog
                open={confirmId !== null}
                onOpenChange={(open) => {
                    if (!open && !busy) setConfirmId(null);
                }}
            >
                <DialogContent dir={direction}>
                    <DialogHeader>
                        <DialogTitle>{t('Confirm revocation')}</DialogTitle>
                        <DialogDescription>
                            {t('Revoke this patient branch grant?')}{' '}
                            <bdi>#{confirmId}</bdi>
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            variant="destructive"
                            disabled={busy}
                            onClick={revoke}
                        >
                            {t('Confirm revocation')}
                        </Button>
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => setConfirmId(null)}
                        >
                            {t('Cancel')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </main>
    );
}
