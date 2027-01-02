import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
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
import type { Paginated } from '@/types/currency';

const states = {
    draft: 'Draft',
    approved: 'Approved',
    partly_paid: 'Partly paid',
    paid: 'Paid',
    void: 'Void',
};
const sortLabels = {
    invoice_date: 'Invoice date',
    supplier_invoice_no: 'Invoice number',
    total_amount: 'Total amount',
    status: 'Status',
};
const selectClass = 'h-9 rounded-md border bg-background px-3 text-sm';

type Invoice = {
    id: number;
    supplier_id: number;
    supplier: string;
    supplier_invoice_no: string;
    invoice_date: string;
    currency_code: string;
    total_amount: string;
    status: keyof typeof states;
};
type Filters = {
    q: string;
    supplier: string;
    status: string;
    currency: string;
    from: string;
    to: string;
    sort: string;
    dir: string;
};
type Currency = { code: string; minor_units: number; selectable: boolean };
type Props = {
    clinic: { id: number; name: string };
    filters: Filters;
    today: string;
    suppliers: { id: number; name: string; selectable: boolean }[];
    currencies: Currency[];
    invoices: Paginated<Invoice>;
    abilities: {
        create: boolean;
        update: boolean;
        approve: boolean;
        void: boolean;
        lines?: boolean;
        payments?: boolean;
    };
};

/** Shows a stored 4-decimal amount with the currency's decimals, without going through a float. */
export function amountText(
    amount: string,
    currency: string,
    currencies: Currency[],
): string {
    const places =
        currencies.find((row) => row.code === currency)?.minor_units ?? 4;
    const [whole, fraction = ''] = amount.split('.');
    const kept = fraction.replace(/0+$/, '').padEnd(places, '0');

    return kept ? `${whole}.${kept}` : whole;
}

export default function SupplierInvoices({
    clinic,
    filters,
    today,
    suppliers,
    currencies,
    invoices,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Invoice | 'new' | null>(null);
    const [voiding, setVoiding] = useState<Invoice | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const url = `/clinic/${clinic.id}/supplier-invoices`;
    const filtered =
        filters.q ||
        filters.supplier ||
        filters.status !== 'all' ||
        filters.currency ||
        filters.from ||
        filters.to;
    const actions =
        abilities.update ||
        abilities.approve ||
        abilities.void ||
        abilities.lines ||
        abilities.payments;
    const options = {
        preserveScroll: true,
        onStart: () => {
            setError('');
            setLoading(true);
        },
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0] ?? ''),
        onFinish: () => setLoading(false),
    };
    const visit = (changes: Partial<Filters> & { page?: number }) =>
        router.get(url, { ...filters, ...changes }, options);

    function approve(row: Invoice) {
        if (
            !window.confirm(
                t(':action — :name?', {
                    action: t('Approve'),
                    name: row.supplier_invoice_no,
                }),
            )
        )
            return;
        router.patch(`${url}/${row.id}/approve`, {}, options);
    }

    return (
        <div
            dir={direction}
            className="module-index min-w-0 space-y-5 p-4 md:p-6"
            aria-busy={loading}
        >
            <Head title={t('Supplier invoices')} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading
                    title={t('Supplier invoices')}
                    description={clinic.name}
                />
                {abilities.create && (
                    <Button onClick={() => setEditor('new')}>
                        {t('Add invoice')}
                    </Button>
                )}
            </div>
            <div className="module-filters flex flex-wrap items-end gap-2">
                <form
                    className="flex min-w-0 flex-1 gap-2 sm:min-w-80"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const q = new FormData(event.currentTarget).get('q');
                        visit({ q: typeof q === 'string' ? q : '' });
                    }}
                >
                    <Input
                        name="q"
                        type="search"
                        dir="auto"
                        key={filters.q}
                        maxLength={40}
                        defaultValue={filters.q}
                        placeholder={t('Search by invoice number')}
                        aria-label={t('Search by invoice number')}
                    />
                    <Button type="submit" variant="outline">
                        {t('Search')}
                    </Button>
                </form>
                <select
                    className={selectClass}
                    value={filters.supplier}
                    aria-label={t('Supplier')}
                    onChange={(e) => visit({ supplier: e.target.value })}
                >
                    <option value="">{t('All suppliers')}</option>
                    {suppliers.map((row) => (
                        <option key={row.id} value={row.id}>
                            {row.name}
                        </option>
                    ))}
                </select>
                <select
                    className={selectClass}
                    value={filters.status}
                    aria-label={t('Status')}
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
                    value={filters.currency}
                    aria-label={t('Currency')}
                    onChange={(e) => visit({ currency: e.target.value })}
                >
                    <option value="">{t('All currencies')}</option>
                    {currencies.map((row) => (
                        <option key={row.code} value={row.code}>
                            {row.code}
                        </option>
                    ))}
                </select>
                {(['from', 'to'] as const).map((field) => (
                    <label key={field} className="space-y-1 text-xs">
                        <span className="block">
                            {t(field === 'from' ? 'From date' : 'To date')}
                        </span>
                        <Input
                            type="date"
                            value={filters[field]}
                            onChange={(e) => visit({ [field]: e.target.value })}
                        />
                    </label>
                ))}
                <select
                    className={selectClass}
                    value={filters.sort}
                    aria-label={t('Sort by')}
                    onChange={(e) => visit({ sort: e.target.value })}
                >
                    {Object.entries(sortLabels).map(([field, label]) => (
                        <option key={field} value={field}>
                            {t(label)}
                        </option>
                    ))}
                </select>
                <Button
                    variant="outline"
                    type="button"
                    onClick={() =>
                        visit({ dir: filters.dir === 'asc' ? 'desc' : 'asc' })
                    }
                >
                    {filters.dir === 'asc' ? t('Ascending') : t('Descending')}
                </Button>
                {filtered && (
                    <Button
                        variant="ghost"
                        onClick={() =>
                            visit({
                                q: '',
                                supplier: '',
                                status: 'all',
                                currency: '',
                                from: '',
                                to: '',
                            })
                        }
                    >
                        {t('Clear filters')}
                    </Button>
                )}
            </div>
            {loading && <p role="status">{t('Loading…')}</p>}
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {!invoices.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filtered
                        ? t('No matching invoices.')
                        : t('No invoices yet.')}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {[
                                    'Invoice number',
                                    'Supplier',
                                    'Invoice date',
                                    'Total amount',
                                    'Status',
                                    ...(actions ? ['Actions'] : []),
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
                        <tbody className="divide-y">
                            {invoices.data.map((row) => (
                                <tr key={row.id} className="align-top">
                                    <th
                                        scope="row"
                                        className="p-3 text-start font-mono font-medium whitespace-nowrap"
                                    >
                                        <bdi dir="ltr">
                                            {row.supplier_invoice_no}
                                        </bdi>
                                    </th>
                                    <td className="max-w-72 min-w-40 p-3 break-words">
                                        <bdi>{row.supplier}</bdi>
                                    </td>
                                    <td className="p-3 whitespace-nowrap">
                                        <bdi dir="ltr">{row.invoice_date}</bdi>
                                    </td>
                                    <td className="p-3 whitespace-nowrap">
                                        <bdi dir="ltr">
                                            {amountText(
                                                row.total_amount,
                                                row.currency_code,
                                                currencies,
                                            )}{' '}
                                            {row.currency_code}
                                        </bdi>
                                    </td>
                                    <td className="p-3">
                                        <span className="rounded-md bg-muted px-2 py-1 text-xs whitespace-nowrap">
                                            {t(states[row.status])}
                                        </span>
                                    </td>
                                    {actions && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-1">
                                                {abilities.lines && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <Link
                                                            href={`${url}/${row.id}/items`}
                                                        >
                                                            {t('Invoice lines')}
                                                        </Link>
                                                    </Button>
                                                )}
                                                {abilities.payments &&
                                                    row.status !== 'draft' && (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            asChild
                                                        >
                                                            <Link
                                                                href={`${url}/${row.id}/payments`}
                                                            >
                                                                {t(
                                                                    'Supplier payments',
                                                                )}
                                                            </Link>
                                                        </Button>
                                                    )}
                                                {abilities.update &&
                                                    row.status === 'draft' && (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={loading}
                                                            onClick={() =>
                                                                setEditor(row)
                                                            }
                                                        >
                                                            {t('Edit')}
                                                        </Button>
                                                    )}
                                                {abilities.approve &&
                                                    row.status === 'draft' && (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            disabled={loading}
                                                            onClick={() =>
                                                                approve(row)
                                                            }
                                                        >
                                                            {t('Approve')}
                                                        </Button>
                                                    )}
                                                {abilities.void &&
                                                    (row.status === 'draft' ||
                                                        row.status ===
                                                            'approved') && (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            disabled={loading}
                                                            onClick={() =>
                                                                setVoiding(row)
                                                            }
                                                        >
                                                            {t('Void invoice')}
                                                        </Button>
                                                    )}
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {invoices.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button
                        variant="outline"
                        disabled={loading || invoices.current_page <= 1}
                        onClick={() =>
                            visit({ page: invoices.current_page - 1 })
                        }
                    >
                        {t('Previous')}
                    </Button>
                    <span>
                        {t('Page :page of :pages', {
                            page: invoices.current_page,
                            pages: invoices.last_page,
                        })}
                    </span>
                    <Button
                        variant="outline"
                        disabled={
                            loading ||
                            invoices.current_page >= invoices.last_page
                        }
                        onClick={() =>
                            visit({ page: invoices.current_page + 1 })
                        }
                    >
                        {t('Next')}
                    </Button>
                </div>
            )}
            {editor && (
                <InvoiceForm
                    row={editor === 'new' ? null : editor}
                    url={url}
                    today={today}
                    suppliers={suppliers}
                    currencies={currencies}
                    close={() => setEditor(null)}
                />
            )}
            {voiding && (
                <VoidForm
                    row={voiding}
                    url={url}
                    close={() => setVoiding(null)}
                />
            )}
        </div>
    );
}

function Field({
    label,
    error,
    children,
}: {
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <label className="block space-y-1 text-sm">
            <span>{label}</span>
            {children}
            <InputError message={error} />
        </label>
    );
}

function InvoiceForm({
    row,
    url,
    today,
    suppliers,
    currencies,
    close,
}: {
    row: Invoice | null;
    url: string;
    today: string;
    suppliers: Props['suppliers'];
    currencies: Currency[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        supplier_id: row ? String(row.supplier_id) : '',
        supplier_invoice_no: row?.supplier_invoice_no ?? '',
        invoice_date: row?.invoice_date ?? today,
        currency_code: row?.currency_code ?? '',
        total_amount: row
            ? amountText(row.total_amount, row.currency_code, currencies)
            : '',
    });
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (row) form.put(`${url}/${row.id}`, options);
        else form.post(url, options);
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) close();
            }}
        >
            <DialogContent
                dir={direction}
                className="max-h-[90dvh] overflow-y-auto"
            >
                <DialogHeader>
                    <DialogTitle>
                        {row ? t('Edit invoice') : t('Add invoice')}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            'Enter the invoice exactly as the supplier wrote it.',
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <Field
                        label={t('Supplier')}
                        error={form.errors.supplier_id}
                    >
                        <select
                            name="supplier_id"
                            className={`w-full ${selectClass}`}
                            required
                            value={form.data.supplier_id}
                            onChange={(e) =>
                                form.setData('supplier_id', e.target.value)
                            }
                        >
                            <option value="">{t('Choose a supplier')}</option>
                            {suppliers
                                .filter(
                                    (item) =>
                                        item.selectable ||
                                        item.id === row?.supplier_id,
                                )
                                .map((item) => (
                                    <option key={item.id} value={item.id}>
                                        {item.name}
                                    </option>
                                ))}
                        </select>
                    </Field>
                    <Field
                        label={t('Invoice number')}
                        error={form.errors.supplier_invoice_no}
                    >
                        <Input
                            name="supplier_invoice_no"
                            dir="ltr"
                            required
                            maxLength={40}
                            value={form.data.supplier_invoice_no}
                            onChange={(e) =>
                                form.setData(
                                    'supplier_invoice_no',
                                    e.target.value,
                                )
                            }
                        />
                    </Field>
                    <Field
                        label={t('Invoice date')}
                        error={form.errors.invoice_date}
                    >
                        <Input
                            name="invoice_date"
                            type="date"
                            required
                            max={today}
                            value={form.data.invoice_date}
                            onChange={(e) =>
                                form.setData('invoice_date', e.target.value)
                            }
                        />
                    </Field>
                    <Field
                        label={t('Currency')}
                        error={form.errors.currency_code}
                    >
                        <select
                            name="currency_code"
                            className={`w-full ${selectClass}`}
                            required
                            value={form.data.currency_code}
                            onChange={(e) =>
                                form.setData('currency_code', e.target.value)
                            }
                        >
                            <option value="">{t('Choose a currency')}</option>
                            {currencies
                                .filter((item) => item.selectable)
                                .map((item) => (
                                    <option key={item.code} value={item.code}>
                                        {item.code}
                                    </option>
                                ))}
                        </select>
                    </Field>
                    <Field
                        label={t('Total amount')}
                        error={form.errors.total_amount}
                    >
                        <Input
                            name="total_amount"
                            dir="ltr"
                            inputMode="decimal"
                            required
                            maxLength={20}
                            value={form.data.total_amount}
                            onChange={(e) =>
                                form.setData('total_amount', e.target.value)
                            }
                        />
                    </Field>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                            onClick={close}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button disabled={form.processing}>{t('Save')}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function VoidForm({
    row,
    url,
    close,
}: {
    row: Invoice;
    url: string;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({ reason: '' });
    // The server answers a refused state change on "invoice", which is not a form field.
    const refused = (form.errors as Record<string, string | undefined>).invoice;

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) close();
            }}
        >
            <DialogContent dir={direction}>
                <DialogHeader>
                    <DialogTitle>{t('Void invoice')}</DialogTitle>
                    <DialogDescription>
                        {t(':action — :name?', {
                            action: t('Void invoice'),
                            name: row.supplier_invoice_no,
                        })}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.patch(`${url}/${row.id}/void`, {
                            preserveScroll: true,
                            onSuccess: close,
                        });
                    }}
                >
                    <Field
                        label={t('Reason')}
                        error={form.errors.reason ?? refused}
                    >
                        <textarea
                            name="reason"
                            dir="auto"
                            rows={3}
                            required
                            maxLength={500}
                            className="w-full rounded-md border bg-background px-3 py-2 text-sm"
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                        />
                    </Field>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                            onClick={close}
                        >
                            {t('Keep invoice')}
                        </Button>
                        <Button disabled={form.processing}>
                            {t('Void invoice')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
