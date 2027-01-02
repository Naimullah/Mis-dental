import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type State = 'scheduled' | 'current' | 'grace' | 'read_only' | 'expired' | 'cancelled';
type Term = {
    id: number;
    plan: { code: string; name: string };
    starts_at: string;
    expires_at: string;
    grace_until: string | null;
    auto_renew: boolean;
    state: State;
};
type Filters = {
    q: string | null;
    status: string | null;
    sort: string;
    direction: string;
};
const labels: Record<State, string> = {
    scheduled: 'Scheduled',
    current: 'Current',
    grace: 'In grace period',
    read_only: 'Read only',
    expired: 'Expired',
    cancelled: 'Cancelled',
};
const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

export default function ClinicSubscriptions({
    clinic,
    clinicSubscriptionsUrl: url,
    filters,
    terms,
    coverage,
    plans,
    canManage,
    canViewEvents = false,
    canViewPayments = false,
}: {
    clinic: { id: number; name: string };
    clinicSubscriptionsUrl: string;
    filters: Filters;
    terms: {
        data: Term[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    coverage: Term | null;
    plans: { id: number; name: string; code: string }[];
    canManage: boolean;
    canViewEvents?: boolean;
    canViewPayments?: boolean;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [busy, setBusy] = useState(false);
    const [changeError, setChangeError] = useState('');
    const [cancelling, setCancelling] = useState<number | null>(null);
    const [reason, setReason] = useState('');
    const form = useForm({
        plan_id: '',
        starts_at: '',
        expires_at: '',
        grace_until: '',
        auto_renew: false,
        replace_id: '',
        reason: '',
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({
            ...values,
            replace_id:
                values.replace_id === '' ? null : Number(values.replace_id),
            grace_until: values.grace_until || null,
            reason: values.reason || null,
        }));
        form.post(url, { preserveScroll: true, onSuccess: () => form.reset() });
    }

    function update(term: Term, action: 'cancel' | 'renewal') {
        setBusy(true);
        setChangeError('');
        router.patch(
            url + '/' + term.id + '/' + action,
            action === 'renewal'
                ? { auto_renew: !term.auto_renew }
                : { reason },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setChangeError(Object.values(errors).join(' ')),
                onSuccess: () => {
                    setCancelling(null);
                    setReason('');
                },
                onFinish: () => setBusy(false),
            },
        );
    }

    function date(value: string | null) {
        return value ? <bdi>{value.slice(0, 16).replace('T', ' ')}</bdi> : '—';
    }

    return (
        <section dir={direction} className="module-index">
            <Head title={t('Clinic subscriptions')} />
            <Heading
                title={t('Clinic subscriptions')}
                description={clinic.name}
            />
            <p>
                {coverage ? (
                    <>
                        <bdi>{coverage.plan.name}</bdi> ·{' '}
                        {t(labels[coverage.state])}
                    </>
                ) : (
                    t('No subscription has started.')
                )}
            </p>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query);
                }}
            >
                <label>
                    {t('Search plans')}
                    <Input
                        value={query.q ?? ''}
                        maxLength={100}
                        onChange={(event) =>
                            setQuery({ ...query, q: event.target.value })
                        }
                    />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        className={selectStyle}
                        value={query.status ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, status: event.target.value })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        <option value="trial">{t('Trial')}</option>
                        <option value="active">{t('Active')}</option>
                        <option value="grace">{t('Grace')}</option>
                        <option value="read_only">{t('Read only')}</option>
                        <option value="expired">{t('Expired')}</option>
                        <option value="cancelled">{t('Cancelled')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="starts_at">{t('Starts at')}</option>
                        <option value="expires_at">{t('Expires at')}</option>
                        <option value="created_at">{t('Created at')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort order')}
                    <select
                        className={selectStyle}
                        value={query.direction}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                direction: event.target.value,
                            })
                        }
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <Button variant="outline">{t('Apply filters')}</Button>
            </form>
            {canManage && plans.length > 0 && (
                <form
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={submit}
                >
                    <h2 className="font-medium">{t('Assign subscription')}</h2>
                    <p className="text-sm text-muted-foreground">
                        {t('Enter dates and times in UTC.')}
                    </p>
                    <label className="grid gap-1">
                        {t('Subscription plan')}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.plan_id}
                            onChange={(event) =>
                                form.setData('plan_id', event.target.value)
                            }
                        >
                            <option value="">
                                {t('Choose an active subscription plan.')}
                            </option>
                            {plans.map((plan) => (
                                <option key={plan.id} value={plan.id}>
                                    {plan.name} ({plan.code})
                                </option>
                            ))}
                        </select>
                    </label>
                    {(
                        [
                            ['starts_at', 'Starts at'],
                            ['expires_at', 'Expires at'],
                            ['grace_until', 'Grace until'],
                        ] as const
                    ).map(([key, label]) => (
                        <label key={key} className="grid gap-1">
                            {t(label)}
                            <Input
                                type="datetime-local"
                                dir="ltr"
                                required={key !== 'grace_until'}
                                value={form.data[key]}
                                onChange={(event) =>
                                    form.setData(key, event.target.value)
                                }
                            />
                        </label>
                    ))}
                    {coverage?.state === 'current' && (
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                checked={form.data.replace_id !== ''}
                                onChange={(event) =>
                                    form.setData(
                                        'replace_id',
                                        event.target.checked
                                            ? String(coverage.id)
                                            : '',
                                    )
                                }
                            />
                            {t('End the current term when this one starts')}
                        </label>
                    )}
                    {form.data.replace_id !== '' && (
                        <label className="grid gap-1">
                            {t('Reason')}
                            <Input
                                required
                                dir="auto"
                                maxLength={500}
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData('reason', event.target.value)
                                }
                            />
                        </label>
                    )}
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.auto_renew}
                            onChange={(event) =>
                                form.setData('auto_renew', event.target.checked)
                            }
                        />
                        {t('Request renewal')}
                    </label>
                    <InputError
                        message={Object.values(form.errors).join(' ')}
                    />
                    <Button disabled={form.processing}>{t('Save')}</Button>
                    {form.recentlySuccessful && (
                        <p role="status">{t('Saved.')}</p>
                    )}
                </form>
            )}
            {canManage && plans.length === 0 && (
                <p>{t('No active subscription plans are available.')}</p>
            )}
            <InputError message={changeError} />
            <div className="overflow-x-auto">
                <table className="w-full text-start text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                'Subscription plan',
                                'Starts at',
                                'Expires at',
                                'Grace until',
                                'Status',
                                'Renewal preference',
                            ].map((label) => (
                                <th
                                    key={label}
                                    scope="col"
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
                            {canManage && (
                                <th scope="col" className="p-3 text-start">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {terms.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>{row.plan.name}</bdi>
                                    {canViewPayments && (
                                        <Link
                                            className="block font-normal underline underline-offset-2"
                                            href={`${url}/${row.id}/payments`}
                                        >
                                            {t('Subscription payments')}
                                        </Link>
                                    )}
                                    {canViewEvents && (
                                        <Link
                                            className="block font-normal underline underline-offset-2"
                                            href={`${url}/${row.id}/events`}
                                        >
                                            {t('Subscription history')}
                                        </Link>
                                    )}
                                </th>
                                <td className="p-3">{date(row.starts_at)}</td>
                                <td className="p-3">{date(row.expires_at)}</td>
                                <td className="p-3">{date(row.grace_until)}</td>
                                <td className="p-3">{t(labels[row.state])}</td>
                                <td className="p-3">
                                    {t(row.auto_renew ? 'Enabled' : 'Disabled')}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            {['current', 'scheduled'].includes(
                                                row.state,
                                            ) && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        update(row, 'renewal')
                                                    }
                                                >
                                                    {t(
                                                        row.auto_renew
                                                            ? 'Turn renewal off'
                                                            : 'Request renewal',
                                                    )}
                                                </Button>
                                            )}
                                            {row.state === 'scheduled' &&
                                                (cancelling === row.id ? (
                                                    <form
                                                        className="flex flex-wrap gap-2"
                                                        onSubmit={(event) => {
                                                            event.preventDefault();
                                                            update(
                                                                row,
                                                                'cancel',
                                                            );
                                                        }}
                                                    >
                                                        <Input
                                                            required
                                                            dir="auto"
                                                            maxLength={500}
                                                            aria-label={t(
                                                                'Reason',
                                                            )}
                                                            placeholder={t(
                                                                'Reason',
                                                            )}
                                                            value={reason}
                                                            onChange={(event) =>
                                                                setReason(
                                                                    event.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                        <Button
                                                            size="sm"
                                                            disabled={busy}
                                                        >
                                                            {t(
                                                                'Confirm cancellation',
                                                            )}
                                                        </Button>
                                                    </form>
                                                ) : (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => {
                                                            setReason('');
                                                            setCancelling(
                                                                row.id,
                                                            );
                                                        }}
                                                    >
                                                        {t('Cancel term')}
                                                    </Button>
                                                ))}
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {terms.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 7 : 6} className="p-3">
                                    {t('No subscription terms found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {(terms.prev_page_url || terms.next_page_url) && (
                <nav aria-label={t('Pagination')} className="flex gap-3">
                    {terms.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={terms.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    {terms.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={terms.next_page_url}>{t('Next')}</Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
