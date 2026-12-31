import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

type Approval = {
    id: number;
    source_country_code: string;
    destination_country_code: string;
    purpose: string;
    legal_basis_ref: string;
    approval_status: 'pending' | 'approved' | 'denied' | 'revoked';
    requester_name: string;
    approver_name: string | null;
    valid_from: string;
    valid_to: string;
    is_expired: boolean;
    is_own: boolean;
    created_at: string;
};
type Filters = {
    q: string;
    status: string;
    validity: string;
    source: string;
    destination: string;
    sort: string;
    dir: string;
    per_page: number;
};
type Country = { iso2: string; english_name: string; is_active: boolean };

const selectClass = 'h-9 rounded-md border bg-background px-2';
const statusLabels = {
    pending: 'Pending',
    approved: 'Approved',
    denied: 'Denied',
    revoked: 'Revoked',
} as const;
const sortable = [
    ['valid_from', 'Valid from'],
    ['valid_to', 'Valid to'],
    ['approval_status', 'Status'],
    ['created_at', 'Created at'],
] as const;

export default function CrossBorderApprovalsIndex({
    clinic,
    approvalsUrl: url,
    approvals,
    filters,
    statuses,
    countries,
    canSubmit,
    canDecide,
    isOpen,
}: {
    clinic: { id: number; name: string };
    approvalsUrl: string;
    approvals: Paginated<Approval>;
    filters: Filters;
    statuses: Approval['approval_status'][];
    countries: Country[];
    canSubmit: boolean;
    canDecide: boolean;
    isOpen: boolean;
}) {
    const { t, direction } = useTrans();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;

    const [loading, setLoading] = useState(false);
    const visit = {
        onStart: () => setLoading(true),
        onFinish: () => setLoading(false),
    };

    function sortBy(column: string) {
        router.get(
            url,
            {
                ...filters,
                sort: column,
                dir:
                    filters.sort === column && filters.dir === 'asc'
                        ? 'desc'
                        : 'asc',
            },
            visit,
        );
    }

    function decide(
        row: Approval,
        decision: 'approved' | 'denied' | 'revoked',
    ) {
        if (window.confirm(t('Confirm this decision?'))) {
            router.patch(
                `${url}/${row.id}/decision`,
                { decision },
                { preserveScroll: true },
            );
        }
    }

    return (
        <div dir={direction} className="module-index">
            <Head title={t('Cross-border approvals')} />
            <Heading
                title={t('Cross-border approvals')}
                description={clinic.name}
            />
            <p role="note" className="rounded-md border p-3 text-sm">
                {t(
                    'An approval records a decision. It does not enable any data sharing.',
                )}{' '}
                {t('Times are in UTC.')}
            </p>
            {canSubmit && isOpen && (
                <RequestForm url={url} countries={countries} />
            )}
            <InputError message={errors.decision} />
            <form
                action={url}
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(
                        url,
                        Object.fromEntries(new FormData(event.currentTarget)),
                        visit,
                    );
                }}
            >
                <label className="grid gap-1">
                    {t('Search by purpose or legal basis')}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        name="status"
                        defaultValue={filters.status}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        {statuses.map((status) => (
                            <option key={status} value={status}>
                                {t(statusLabels[status])}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Validity')}
                    <select
                        name="validity"
                        defaultValue={filters.validity}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        <option value="upcoming">{t('Upcoming')}</option>
                        <option value="current">{t('Current')}</option>
                        <option value="expired">{t('Expired')}</option>
                    </select>
                </label>
                {(
                    [
                        ['source', 'Source country'],
                        ['destination', 'Destination country'],
                    ] as const
                ).map(([name, label]) => (
                    <label key={name} className="grid gap-1">
                        {t(label)}
                        <select
                            name={name}
                            defaultValue={filters[name]}
                            className={selectClass}
                        >
                            <option value="">{t('All')}</option>
                            {countries.map((country) => (
                                <option key={country.iso2} value={country.iso2}>
                                    {country.english_name}
                                </option>
                            ))}
                        </select>
                    </label>
                ))}
                <label className="grid gap-1">
                    {t('Rows per page')}
                    <select
                        name="per_page"
                        defaultValue={filters.per_page}
                        className={selectClass}
                    >
                        {[10, 20, 50, 100].map((size) => (
                            <option key={size} value={size}>
                                {size}
                            </option>
                        ))}
                    </select>
                </label>
                <input type="hidden" name="sort" value={filters.sort} />
                <input type="hidden" name="dir" value={filters.dir} />
                <Button type="submit">{t('Apply filters')}</Button>
            </form>
            {loading && <p role="status">{t('Loading…')}</p>}
            <div className="overflow-x-auto" aria-busy={loading}>
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                'Source country',
                                'Destination country',
                                'Purpose',
                                'Legal basis reference',
                            ].map((label) => (
                                <th
                                    scope="col"
                                    key={label}
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
                            {sortable.map(([column, label]) => (
                                <th
                                    scope="col"
                                    key={column}
                                    className="p-3 text-start"
                                    aria-sort={
                                        filters.sort === column
                                            ? filters.dir === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : 'none'
                                    }
                                >
                                    <button
                                        type="button"
                                        className="font-medium underline-offset-2 hover:underline"
                                        onClick={() => sortBy(column)}
                                    >
                                        {t(label)}
                                    </button>
                                </th>
                            ))}
                            <th scope="col" className="p-3 text-start">
                                {t('Requested by')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Approved by')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Actions')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {approvals.data.map((row) => (
                            <tr key={row.id} className="border-t align-top">
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.source_country_code}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.destination_country_code}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.purpose}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.legal_basis_ref}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.valid_from}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.valid_to}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(statusLabels[row.approval_status])}
                                    {row.is_expired && (
                                        <div className="text-destructive">
                                            {t('Expired')}
                                        </div>
                                    )}
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.created_at}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.requester_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.approver_name ?? '—'}</bdi>
                                </td>
                                <td className="p-3">
                                    {canDecide &&
                                        row.approval_status === 'pending' &&
                                        (row.is_own ? (
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'Another person must decide your request.',
                                                )}
                                            </span>
                                        ) : (
                                            <div className="flex flex-wrap gap-2">
                                                {isOpen && !row.is_expired && (
                                                    <Button
                                                        size="sm"
                                                        onClick={() =>
                                                            decide(
                                                                row,
                                                                'approved',
                                                            )
                                                        }
                                                    >
                                                        {t('Approve')}
                                                    </Button>
                                                )}
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        decide(row, 'denied')
                                                    }
                                                >
                                                    {t('Deny')}
                                                </Button>
                                            </div>
                                        ))}
                                    {canDecide &&
                                        row.approval_status === 'approved' &&
                                        !row.is_own && (
                                            <Button
                                                variant="destructive"
                                                size="sm"
                                                onClick={() =>
                                                    decide(row, 'revoked')
                                                }
                                            >
                                                {t('Revoke')}
                                            </Button>
                                        )}
                                </td>
                            </tr>
                        ))}
                        {approvals.data.length === 0 && (
                            <tr>
                                <td className="p-3" colSpan={11}>
                                    {t('No cross-border requests found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav
                className="flex flex-wrap items-center gap-3"
                aria-label={t('Pagination')}
            >
                <span>
                    {t('Page :page of :total', {
                        page: approvals.current_page,
                        total: approvals.last_page,
                    })}
                </span>
                {approvals.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link href={approvals.prev_page_url} {...visit}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {approvals.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={approvals.next_page_url} {...visit}>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
        </div>
    );
}

function RequestForm({
    url,
    countries,
}: {
    url: string;
    countries: Country[];
}) {
    const { t } = useTrans();
    const form = useForm({
        source_country_code: '',
        destination_country_code: '',
        purpose: '',
        legal_basis_ref: '',
        valid_from: '',
        valid_to: '',
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <details className="rounded-md border p-3">
            <summary className="cursor-pointer font-medium">
                {t('New request')}
            </summary>
            <form
                className="mt-3 grid gap-3 md:grid-cols-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!form.processing) {
                        form.post(url, {
                            preserveScroll: true,
                            onSuccess: () => form.reset(),
                        });
                    }
                }}
            >
                {(
                    [
                        ['source_country_code', 'Source country'],
                        ['destination_country_code', 'Destination country'],
                    ] as const
                ).map(([field, label]) => (
                    <div key={field}>
                        <label className="grid gap-1">
                            {t(label)}
                            <select
                                required
                                className={selectClass}
                                value={form.data[field]}
                                onChange={(event) =>
                                    form.setData(
                                        field,
                                        event.currentTarget.value,
                                    )
                                }
                            >
                                <option value="">—</option>
                                {countries
                                    .filter((country) => country.is_active)
                                    .map((country) => (
                                        <option
                                            key={country.iso2}
                                            value={country.iso2}
                                        >
                                            {country.english_name}
                                        </option>
                                    ))}
                            </select>
                        </label>
                        <InputError message={errors[field]} />
                    </div>
                ))}
                {(
                    [
                        ['purpose', 'Purpose', 500],
                        ['legal_basis_ref', 'Legal basis reference', 160],
                    ] as const
                ).map(([field, label, limit]) => (
                    <div key={field}>
                        <label className="grid gap-1">
                            {t(label)}
                            <Input
                                required
                                dir="auto"
                                maxLength={limit}
                                value={form.data[field]}
                                onChange={(event) =>
                                    form.setData(
                                        field,
                                        event.currentTarget.value,
                                    )
                                }
                            />
                        </label>
                        <InputError message={errors[field]} />
                    </div>
                ))}
                {(
                    [
                        ['valid_from', 'Valid from'],
                        ['valid_to', 'Valid to'],
                    ] as const
                ).map(([field, label]) => (
                    <div key={field}>
                        <label className="grid gap-1">
                            {t(label)}
                            <Input
                                required
                                type="datetime-local"
                                dir="ltr"
                                value={form.data[field]}
                                onChange={(event) =>
                                    form.setData(
                                        field,
                                        event.currentTarget.value,
                                    )
                                }
                            />
                        </label>
                        <InputError message={errors[field]} />
                    </div>
                ))}
                <p className="text-sm text-muted-foreground">
                    {t('Do not enter patient details.')}
                </p>
                <Button type="submit" disabled={form.processing}>
                    {t('Submit request')}
                </Button>
            </form>
        </details>
    );
}
