import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const typeLabels = {
    assigned: 'Assigned',
    transitioned: 'Transitioned',
    cancelled: 'Cancelled',
    renewal_changed: 'Renewal changed',
} as const;
// 'confirmed' is what history recorded before table 200.
const statusLabels: Record<string, string> = {
    trial: 'Trial',
    active: 'Active',
    grace: 'Grace',
    read_only: 'Read only',
    expired: 'Expired',
    cancelled: 'Cancelled',
    confirmed: 'Confirmed',
};
type SubscriptionEvent = {
    id: number;
    event_type: keyof typeof typeLabels;
    old_status: string | null;
    new_status: string;
    reason: string | null;
    occurred_at: string;
    actor_name: string;
};
type Filters = {
    type: string | null;
    from: string | null;
    to: string | null;
    sort: string;
    direction: string;
};

export default function SubscriptionEvents({
    clinic,
    plan,
    subscriptionsUrl,
    eventsUrl,
    filters,
    events,
}: {
    clinic: { id: number; name: string };
    plan: { code: string; name: string };
    subscriptionsUrl: string;
    eventsUrl: string;
    filters: Filters;
    events: {
        data: SubscriptionEvent[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [loading, setLoading] = useState(false);
    const visit = {
        onStart: () => setLoading(true),
        onFinish: () => setLoading(false),
    };
    // A status without a label is shown as stored rather than breaking the page.
    const status = (value: string) =>
        statusLabels[value] ? t(statusLabels[value]) : value;

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Subscription history')} />
            <Link
                className="underline underline-offset-2"
                href={subscriptionsUrl}
            >
                {t('Back to subscriptions')}
            </Link>
            <Heading
                title={t('Subscription history')}
                description={`${clinic.name} / ${plan.name} (${plan.code})`}
            />
            <p className="text-sm text-muted-foreground">
                {t('Times are in UTC.')}
            </p>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(eventsUrl, query, visit);
                }}
            >
                <label className="grid gap-1">
                    {t('Event')}
                    <select
                        className={selectStyle}
                        value={query.type ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, type: event.target.value })
                        }
                    >
                        <option value="">{t('All')}</option>
                        {Object.entries(typeLabels).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                {(
                    [
                        ['from', 'From date'],
                        ['to', 'To date'],
                    ] as const
                ).map(([name, label]) => (
                    <label key={name} className="grid gap-1">
                        {t(label)}
                        <Input
                            type="date"
                            dir="ltr"
                            value={query[name] ?? ''}
                            onChange={(event) =>
                                setQuery({
                                    ...query,
                                    [name]: event.target.value,
                                })
                            }
                        />
                    </label>
                ))}
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="occurred_at">{t('Occurred at')}</option>
                        <option value="event_type">{t('Event')}</option>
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
            {loading && <p role="status">{t('Loading…')}</p>}
            <div
                className="overflow-x-auto rounded-md border"
                aria-busy={loading}
            >
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                'Occurred at',
                                'Event',
                                'Previous status',
                                'New status',
                                'User',
                                'Reason',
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
                        {events.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <td className="p-3">
                                    <bdi dir="ltr">{row.occurred_at}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(typeLabels[row.event_type])}
                                </td>
                                <td className="p-3">
                                    {row.old_status
                                        ? status(row.old_status)
                                        : '—'}
                                </td>
                                <td className="p-3">
                                    {status(row.new_status)}
                                </td>
                                <td className="p-3">
                                    <bdi>{row.actor_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.reason ?? '—'}</bdi>
                                </td>
                            </tr>
                        ))}
                        {events.data.length === 0 && (
                            <tr>
                                <td colSpan={6} className="p-3">
                                    {t('No subscription events found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav aria-label={t('Pagination')} className="flex gap-3">
                {events.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={events.prev_page_url} {...visit}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {events.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={events.next_page_url} {...visit}>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
        </section>
    );
}
