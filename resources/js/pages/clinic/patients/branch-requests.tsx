import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import RequestTimeline from './request-timeline';

const labels: Record<string, string> = {
    referral: 'Referral',
    transfer: 'Transfer',
    consultation: 'Consultation',
    treatment: 'Treatment',
    second_opinion: 'Second opinion',
    continued_care: 'Continued care',
    draft: 'Draft',
    submitted: 'Submitted',
    accepted: 'Accepted',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
    in_progress: 'In progress',
    completed: 'Completed',
    expired: 'Expired',
    edit: 'Edit',
    submit: 'Submit request',
    accept: 'Accept',
    reject: 'Reject',
    start: 'Start',
    complete: 'Complete',
    cancel: 'Cancel request',
};
const selectClass = 'h-9 rounded-md border bg-background px-2';

type Row = {
    id: number;
    patient_no: string;
    patient_name: string;
    source: string;
    destination: string;
    destination_branch_id: number;
    incoming: boolean;
    request_type: string;
    purpose: string;
    reason: string | null;
    status: string;
    requested_by: string;
    reviewed_by: string | null;
    requested_at: string;
    expires_at: string | null;
    version: number;
    actions: string[];
};
type Filters = Partial<
    Record<
        | 'q'
        | 'status'
        | 'request_type'
        | 'direction'
        | 'sort'
        | 'dir'
        | 'per_page',
        string
    >
>;
type Props = {
    base: string;
    branchName: string;
    requests: {
        data: Row[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: Filters;
    destinations: { id: number; name: string }[];
    types: string[];
    purposes: string[];
    statuses: string[];
    canCreate: boolean;
    canViewEvents?: boolean;
    canSeeReason: boolean;
    sharingEnabled: boolean;
};

export default function BranchRequests({
    base,
    branchName,
    requests,
    filters,
    destinations,
    types,
    purposes,
    statuses,
    canCreate,
    canViewEvents,
    canSeeReason,
    sharingEnabled,
}: Props) {
    const { t, direction } = useTrans();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const [busy, setBusy] = useState(false);
    const [editing, setEditing] = useState<Row | null>(null);
    const [historyId, setHistoryId] = useState<number>();
    const visit = {
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
    };

    function act(row: Row, action: string) {
        if (action === 'edit') {
            setEditing(row);

            return;
        }

        if (window.confirm(t('Confirm this action?'))) {
            router.patch(
                `${base}/${row.id}/${action}`,
                { version: row.version },
                { preserveScroll: true, ...visit },
            );
        }
    }

    const select = (name: keyof Filters, label: string, options: string[]) => (
        <label className="grid gap-1">
            {t(label)}
            <select
                name={name}
                defaultValue={filters[name] ?? ''}
                className={selectClass}
            >
                <option value="">{t('All')}</option>
                {options.map((option) => (
                    <option key={option} value={option}>
                        {t(labels[option])}
                    </option>
                ))}
            </select>
        </label>
    );

    return (
        <div dir={direction} className="module-index">
            <Head title={t('Branch requests')} />
            <Heading title={t('Branch requests')} description={branchName} />
            {!sharingEnabled && (
                <p role="note" className="rounded-md border p-3 text-sm">
                    {t(
                        'Cross-branch patient access is turned off for this clinic.',
                    )}
                </p>
            )}
            <p className="text-sm text-muted-foreground">
                {t('Times are in UTC.')}
            </p>
            <InputError message={errors.request ?? errors.version} />
            {canCreate && !editing && (
                <details className="rounded-md border p-3">
                    <summary className="cursor-pointer font-medium">
                        {t('New request')}
                    </summary>
                    <RequestForm
                        url={base}
                        destinations={destinations}
                        types={types}
                        purposes={purposes}
                        canSeeReason={canSeeReason}
                    />
                </details>
            )}
            {editing && (
                <section className="rounded-md border p-3">
                    <h2 className="font-medium">
                        {t('Edit draft')}{' '}
                        <bdi dir="ltr">{editing.patient_no}</bdi>
                    </h2>
                    <RequestForm
                        key={editing.id}
                        url={`${base}/${editing.id}`}
                        row={editing}
                        destinations={destinations}
                        types={types}
                        purposes={purposes}
                        canSeeReason={canSeeReason}
                        onDone={() => setEditing(null)}
                    />
                </section>
            )}
            <form
                key={JSON.stringify(filters)}
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    const values = Object.fromEntries(
                        [...new FormData(event.currentTarget)].filter(
                            ([, value]) => value !== '',
                        ),
                    );
                    router.get(base, values, visit);
                }}
            >
                <label className="grid gap-1">
                    {t('Patient number')}
                    <Input
                        name="q"
                        type="search"
                        maxLength={40}
                        defaultValue={filters.q ?? ''}
                    />
                </label>
                {select('status', 'Status', statuses)}
                {select('request_type', 'Request type', types)}
                <label className="grid gap-1">
                    {t('Direction')}
                    <select
                        name="direction"
                        defaultValue={filters.direction ?? ''}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        <option value="incoming">{t('Incoming')}</option>
                        <option value="outgoing">{t('Outgoing')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        name="sort"
                        defaultValue={filters.sort ?? 'requested_at'}
                        className={selectClass}
                    >
                        <option value="requested_at">
                            {t('Requested at')}
                        </option>
                        <option value="status">{t('Status')}</option>
                        <option value="expires_at">{t('Expires at')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort direction')}
                    <select
                        name="dir"
                        defaultValue={filters.dir ?? 'desc'}
                        className={selectClass}
                    >
                        <option value="desc">{t('Descending')}</option>
                        <option value="asc">{t('Ascending')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Rows per page')}
                    <select
                        name="per_page"
                        defaultValue={filters.per_page ?? '20'}
                        className={selectClass}
                    >
                        {[10, 20, 50].map((size) => (
                            <option key={size} value={size}>
                                {size}
                            </option>
                        ))}
                    </select>
                </label>
                <Button type="submit">{t('Apply filters')}</Button>
            </form>
            {busy && <p role="status">{t('Loading…')}</p>}
            {canViewEvents && historyId && requests.data.some(row => row.id === historyId) && (
                <RequestTimeline
                    key={base + '/' + historyId + '/' + requests.data.find(row => row.id === historyId)?.status}
                    path={`${base}/${historyId}/events`}
                    requestId={historyId}
                    close={() => setHistoryId(undefined)}
                />
            )}
            <div className="overflow-x-auto" aria-busy={busy}>
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                'Patient',
                                'From branch',
                                'To branch',
                                'Request type',
                                'Purpose',
                                'Status',
                                'Requested at',
                                'Expires at',
                                'Actions',
                            ].map((label) => (
                                <th
                                    scope="col"
                                    key={label}
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {requests.data.map((row) => (
                            <tr key={row.id} className="border-t align-top">
                                <td className="p-3">
                                    <bdi dir="ltr">{row.patient_no}</bdi>{' '}
                                    <bdi>{row.patient_name}</bdi>
                                    {row.reason && (
                                        <p className="text-muted-foreground">
                                            <bdi>{row.reason}</bdi>
                                        </p>
                                    )}
                                </td>
                                <td className="p-3">
                                    <bdi>{row.source}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.destination}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(labels[row.request_type])}
                                </td>
                                <td className="p-3">
                                    {t(labels[row.purpose])}
                                </td>
                                <td className="p-3">{t(labels[row.status])}</td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.requested_at}</bdi>
                                    <div>
                                        <bdi>{row.requested_by}</bdi>
                                    </div>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.expires_at ?? '—'}</bdi>
                                </td>
                                <td className="p-3">
                                    <div className="flex flex-wrap gap-2">
                                        {canViewEvents && (
                                            <Button size="sm" variant="outline" disabled={busy}
                                                onClick={() => setHistoryId(row.id)}>
                                                {t('Request history')}
                                            </Button>
                                        )}
                                        {row.actions.map((action) => (
                                            <Button
                                                key={action}
                                                size="sm"
                                                variant={
                                                    action === 'reject' ||
                                                    action === 'cancel'
                                                        ? 'outline'
                                                        : 'default'
                                                }
                                                disabled={busy}
                                                onClick={() => act(row, action)}
                                            >
                                                {t(labels[action])}
                                            </Button>
                                        ))}
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {requests.data.length === 0 && (
                            <tr>
                                <td className="p-3" colSpan={9}>
                                    {t('No branch requests found.')}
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
                        page: requests.current_page,
                        total: requests.last_page,
                    })}
                </span>
                {requests.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link href={requests.prev_page_url} {...visit}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {requests.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={requests.next_page_url} {...visit}>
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
    row,
    destinations,
    types,
    purposes,
    canSeeReason,
    onDone,
}: {
    url: string;
    row?: Row;
    destinations: Props['destinations'];
    types: string[];
    purposes: string[];
    canSeeReason: boolean;
    onDone?: () => void;
}) {
    const { t } = useTrans();
    const form = useForm({
        patient_no: '',
        destination_branch_id: row ? String(row.destination_branch_id) : '',
        request_type: row?.request_type ?? 'referral',
        purpose: row?.purpose ?? 'consultation',
        reason: row?.reason ?? '',
        version: row?.version ?? 0,
    });
    const errors: Record<string, string | undefined> = form.errors;
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            onDone?.();
        },
    };
    const choose = (
        field: 'destination_branch_id' | 'request_type' | 'purpose',
        label: string,
        choices: [string, string][],
    ) => (
        <div>
            <label className="grid gap-1">
                {t(label)}
                <select
                    required
                    className={selectClass}
                    value={form.data[field]}
                    onChange={(event) =>
                        form.setData(field, event.currentTarget.value)
                    }
                >
                    <option value="">—</option>
                    {choices.map(([value, text]) => (
                        <option key={value} value={value}>
                            {text}
                        </option>
                    ))}
                </select>
            </label>
            <InputError message={errors[field]} />
        </div>
    );

    return (
        <form
            className="mt-3 grid gap-3 md:grid-cols-2"
            onSubmit={(event) => {
                event.preventDefault();

                if (form.processing) {
                    return;
                }

                // The server refuses fields that do not belong to the operation.
                form.transform(({ patient_no, version, reason, ...data }) => ({
                    ...data,
                    ...(row ? { version } : { patient_no }),
                    ...(canSeeReason ? { reason } : {}),
                }));

                if (row) {
                    form.put(url, options);
                } else {
                    form.post(url, options);
                }
            }}
        >
            {!row && (
                <div>
                    <label className="grid gap-1">
                        {t('Patient number')}
                        <Input
                            required
                            dir="ltr"
                            maxLength={40}
                            value={form.data.patient_no}
                            onChange={(event) =>
                                form.setData(
                                    'patient_no',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.patient_no} />
                </div>
            )}
            {choose(
                'destination_branch_id',
                'To branch',
                destinations.map(({ id, name }) => [String(id), name]),
            )}
            {choose(
                'request_type',
                'Request type',
                types.map((value) => [value, t(labels[value])]),
            )}
            {choose(
                'purpose',
                'Purpose',
                purposes.map((value) => [value, t(labels[value])]),
            )}
            {canSeeReason && (
                <div className="md:col-span-2">
                    <label className="grid gap-1">
                        {t('Reason (optional)')}
                        <textarea
                            dir="auto"
                            maxLength={2000}
                            rows={3}
                            className="rounded-md border bg-background p-2"
                            value={form.data.reason}
                            onChange={(event) =>
                                form.setData(
                                    'reason',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.reason} />
                </div>
            )}
            <div className="flex gap-2">
                <Button type="submit" disabled={form.processing}>
                    {t('Save draft')}
                </Button>
                {onDone && (
                    <Button type="button" variant="outline" onClick={onDone}>
                        {t('Close')}
                    </Button>
                )}
            </div>
        </form>
    );
}
