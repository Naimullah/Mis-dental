import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const states = { pending: 'Pending', posted: 'Posted', reversed: 'Reversed' };
const actions = {
    create: 'Add payment',
    edit: 'Edit payment',
    post: 'Post payment',
    reverse: 'Reverse payment',
};
const sorts = {
    paid_at: 'Payment time (UTC)',
    payment_no: 'Payment number',
    amount: 'Amount',
    status: 'Status',
};
const selectClass =
    'h-9 min-w-0 max-w-full rounded-md border bg-background px-2 text-sm';
type Payment = {
    id: number;
    financial_account_id: number;
    account: string;
    payment_no: string;
    amount: string;
    paid_at: string;
    journal_entry_id: number | null;
    status: keyof typeof states;
    edit: boolean;
    post: boolean;
    reverse: boolean;
};
type Filters = { q: string; status: string; sort: string; dir: string };
type Props = {
    clinic: { id: number; name: string };
    invoice: {
        id: number;
        supplier_invoice_no: string;
        currency_code: string;
        total_amount: string;
        paid: string;
        outstanding: string;
        minor_units: number;
    };
    accounts: { id: number; name: string; create: boolean; update: boolean }[];
    ledger: { id: number; name: string; code: string; account_class: string }[];
    filters: Filters;
    payments: Paginated<Payment>;
    create: boolean;
};
type Editor =
    | { action: 'create'; key: string; row?: never }
    | { action: 'edit' | 'post' | 'reverse'; row: Payment; key?: never };

export default function SupplierPayments({
    clinic,
    invoice,
    accounts,
    ledger,
    filters,
    payments,
    create,
}: Props) {
    const { direction, t } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const invoices = `/clinic/${clinic.id}/supplier-invoices`;
    const url = `${invoices}/${invoice.id}/payments`;
    const now = new Date().toISOString().slice(0, 19);
    const money = (amount: string) => {
        const [whole, fraction = ''] = amount.split('.');
        const digits = fraction
            .replace(/0+$/, '')
            .padEnd(invoice.minor_units, '0');
        return `${whole}${digits ? '.' + digits : ''} ${invoice.currency_code}`;
    };
    const open = (value: Editor | null) => {
        setErrors({});
        setEditor(value);
    };
    const options = {
        preserveScroll: true,
        onStart: () => {
            setErrors({});
            setLoading(true);
        },
        onFinish: () => setLoading(false),
        onError: (messages: Record<string, string>) => setErrors(messages),
        onSuccess: () => open(null),
    };
    const visit = (changes: Partial<Filters> & { page?: number }) =>
        router.get(url, { ...filters, ...changes }, options);

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!editor || loading) return;
        const data = new FormData(event.currentTarget);
        if (editor.action === 'create' || editor.action === 'edit') {
            const time = String(data.get('paid_at'));
            data.set('paid_at', time + (time.length === 16 ? ':00Z' : 'Z'));
            if (editor.action === 'create') {
                data.set('idempotency_key', editor.key);
                router.post(url, data, options);
            } else {
                router.put(
                    `${url}/${editor.row.id}`,
                    Object.fromEntries(data),
                    options,
                );
            }
        } else {
            router.patch(
                `${url}/${editor.row.id}/${editor.action}`,
                Object.fromEntries(data),
                options,
            );
        }
    }

    return (
        <div
            dir={direction}
            aria-busy={loading}
            className="module-index min-w-0 space-y-5 p-4 md:p-6"
        >
            <Head title={t('Supplier payments')} />
            <Link href={invoices} className="text-sm underline">
                {t('Supplier invoices')}
            </Link>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading
                    title={t('Supplier payments')}
                    description={clinic.name}
                />
                {create && !editor && (
                    <Button
                        disabled={loading}
                        onClick={() =>
                            open({ action: 'create', key: crypto.randomUUID() })
                        }
                    >
                        {t(actions.create)}
                    </Button>
                )}
            </div>
            <dl className="grid gap-3 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-4">
                {[
                    ['Invoice number', invoice.supplier_invoice_no],
                    ['Total amount', money(invoice.total_amount)],
                    ['Paid', money(invoice.paid)],
                    ['Outstanding', money(invoice.outstanding)],
                ].map(([label, value]) => (
                    <div className="min-w-0" key={label}>
                        <dt className="text-sm text-muted-foreground">
                            {t(label)}
                        </dt>
                        <dd className="font-medium break-all tabular-nums">
                            <bdi>{value}</bdi>
                        </dd>
                    </div>
                ))}
            </dl>
            {loading && <p role="status">{t('Loading…')}</p>}
            {Object.keys(errors).length > 0 && (
                <ul role="alert" className="text-sm text-destructive">
                    {Object.entries(errors).map(([field, message]) => (
                        <li key={field}>{message}</li>
                    ))}
                </ul>
            )}
            {editor && (
                <form
                    key={editor.key ?? editor.action + editor.row.id}
                    onSubmit={submit}
                    className="space-y-4 rounded-lg border p-4"
                >
                    <h2 className="font-semibold">
                        {t(actions[editor.action])}{' '}
                        {editor.row && (
                            <bdi>
                                {editor.row.payment_no} ·{' '}
                                {money(editor.row.amount)}
                            </bdi>
                        )}
                    </h2>
                    <fieldset
                        disabled={loading}
                        className="grid min-w-0 gap-4 text-sm sm:grid-cols-2 [&>label]:grid [&>label]:min-w-0 [&>label]:gap-1"
                    >
                        {editor.action === 'create' && (
                            <label>
                                {t('Payment number')}
                                <Input
                                    dir="auto"
                                    name="payment_no"
                                    maxLength={40}
                                    required
                                />
                            </label>
                        )}
                        {(editor.action === 'create' ||
                            editor.action === 'edit') && (
                            <>
                                <label>
                                    {t('Financial account')}
                                    <select
                                        className={selectClass}
                                        name="financial_account_id"
                                        required
                                        defaultValue={
                                            editor.row?.financial_account_id ??
                                            ''
                                        }
                                    >
                                        <option value="">
                                            {t('Select account')}
                                        </option>
                                        {accounts
                                            .filter((a) =>
                                                editor.action === 'create'
                                                    ? a.create
                                                    : a.update,
                                            )
                                            .map((a) => (
                                                <option value={a.id} key={a.id}>
                                                    {a.name}
                                                </option>
                                            ))}
                                    </select>
                                </label>
                                <label>
                                    {t('Amount')} ({invoice.currency_code})
                                    <Input
                                        name="amount"
                                        dir="ltr"
                                        inputMode="decimal"
                                        required
                                        defaultValue={
                                            editor.row?.amount ??
                                            invoice.outstanding
                                        }
                                    />
                                </label>
                                <label>
                                    {t('Payment time (UTC)')}
                                    <Input
                                        name="paid_at"
                                        dir="ltr"
                                        type="datetime-local"
                                        step="1"
                                        required
                                        defaultValue={
                                            editor.row?.paid_at.slice(0, 19) ??
                                            now
                                        }
                                    />
                                </label>
                            </>
                        )}
                        {editor.action === 'post' &&
                            (['debit', 'asset'] as const).map((kind) => (
                                <label key={kind}>
                                    {t(
                                        kind === 'debit'
                                            ? 'Expense or inventory account'
                                            : 'Paying asset account',
                                    )}
                                    <select
                                        className={selectClass}
                                        name={kind + '_account_id'}
                                        required
                                        defaultValue=""
                                    >
                                        <option value="">
                                            {t('Select account')}
                                        </option>
                                        {ledger
                                            .filter(
                                                (a) =>
                                                    kind === 'debit' ||
                                                    a.account_class === 'asset',
                                            )
                                            .map((a) => (
                                                <option key={a.id} value={a.id}>
                                                    {a.code} · {a.name}
                                                </option>
                                            ))}
                                    </select>
                                </label>
                            ))}
                        {editor.action === 'reverse' && (
                            <>
                                <label>
                                    {t('Reversal date')}
                                    <Input
                                        name="accounting_date"
                                        dir="ltr"
                                        type="date"
                                        min={editor.row.paid_at.slice(0, 10)}
                                        max={now.slice(0, 10)}
                                        defaultValue={now.slice(0, 10)}
                                        required
                                    />
                                </label>
                                <label>
                                    {t('Reason')}
                                    <Input
                                        name="reason"
                                        maxLength={250}
                                        dir="auto"
                                        required
                                    />
                                </label>
                            </>
                        )}
                    </fieldset>
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" disabled={loading}>
                            {t(
                                editor.action === 'edit' ||
                                    editor.action === 'create'
                                    ? 'Save'
                                    : actions[editor.action],
                            )}
                        </Button>
                        <Button
                            type="button"
                            disabled={loading}
                            variant="outline"
                            onClick={() => open(null)}
                        >
                            {t('Cancel')}
                        </Button>
                    </div>
                </form>
            )}
            <fieldset
                disabled={loading || !!editor}
                className="flex min-w-0 flex-wrap gap-2"
            >
                <form
                    className="flex min-w-0 flex-1 gap-2 sm:min-w-72"
                    onSubmit={(e) => {
                        e.preventDefault();
                        visit({
                            q: String(
                                new FormData(e.currentTarget).get('q') ?? '',
                            ),
                        });
                    }}
                >
                    <Input
                        name="q"
                        dir="auto"
                        type="search"
                        maxLength={40}
                        key={filters.q}
                        defaultValue={filters.q}
                        placeholder={t('Payment number')}
                        aria-label={t('Payment number')}
                    />
                    <Button type="submit" variant="outline">
                        {t('Search')}
                    </Button>
                </form>
                <select
                    className={selectClass}
                    aria-label={t('Status')}
                    value={filters.status}
                    onChange={(e) => visit({ status: e.target.value })}
                >
                    {Object.entries({ all: 'All', ...states }).map(
                        ([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ),
                    )}
                </select>
                <select
                    className={selectClass}
                    aria-label={t('Sort by')}
                    value={filters.sort}
                    onChange={(e) => visit({ sort: e.target.value })}
                >
                    {Object.entries(sorts).map(([value, label]) => (
                        <option key={value} value={value}>
                            {t(label)}
                        </option>
                    ))}
                </select>
                <Button
                    variant="outline"
                    onClick={() =>
                        visit({ dir: filters.dir === 'asc' ? 'desc' : 'asc' })
                    }
                >
                    {t(filters.dir === 'asc' ? 'Ascending' : 'Descending')}
                </Button>
            </fieldset>
            {!payments.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {t('No supplier payments found.')}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {[
                                    'Payment number',
                                    'Payment time (UTC)',
                                    'Financial account',
                                    'Amount',
                                    'Status',
                                    'Journal entry',
                                    'Actions',
                                ].map((label) => (
                                    <th
                                        key={label}
                                        scope="col"
                                        className="p-3 text-start font-medium"
                                    >
                                        {t(label)}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {payments.data.map((row) => (
                                <tr
                                    key={row.id}
                                    className="border-t [&>td]:p-3"
                                >
                                    <td>
                                        <bdi>{row.payment_no}</bdi>
                                    </td>
                                    <td>
                                        <bdi dir="ltr">
                                            {row.paid_at
                                                .slice(0, 19)
                                                .replace('T', ' ')}
                                        </bdi>
                                    </td>
                                    <td>
                                        <bdi>{row.account}</bdi>
                                    </td>
                                    <td className="whitespace-nowrap tabular-nums">
                                        <bdi dir="ltr">{money(row.amount)}</bdi>
                                    </td>
                                    <td>{t(states[row.status])}</td>
                                    <td>{row.journal_entry_id ?? '—'}</td>
                                    <td>
                                        <div className="flex flex-wrap gap-1">
                                            {(
                                                [
                                                    'edit',
                                                    'post',
                                                    'reverse',
                                                ] as const
                                            ).map(
                                                (action) =>
                                                    row[action] && (
                                                        <Button
                                                            key={action}
                                                            disabled={
                                                                loading ||
                                                                !!editor
                                                            }
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                open({
                                                                    action,
                                                                    row,
                                                                })
                                                            }
                                                        >
                                                            {t(actions[action])}
                                                        </Button>
                                                    ),
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {payments.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2">
                    <Button
                        variant="outline"
                        disabled={
                            loading || !!editor || payments.current_page <= 1
                        }
                        onClick={() =>
                            visit({ page: payments.current_page - 1 })
                        }
                    >
                        {t('Previous')}
                    </Button>
                    <bdi>
                        {payments.current_page} / {payments.last_page}
                    </bdi>
                    <Button
                        variant="outline"
                        disabled={
                            loading ||
                            !!editor ||
                            payments.current_page >= payments.last_page
                        }
                        onClick={() =>
                            visit({ page: payments.current_page + 1 })
                        }
                    >
                        {t('Next')}
                    </Button>
                </div>
            )}
        </div>
    );
}
