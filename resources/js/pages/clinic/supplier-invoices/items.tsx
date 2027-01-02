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

type ReceiptLine = {
    id: number;
    receipt_no: string;
    posted: boolean;
    branch: string;
    sku: string;
    item: string;
    unit: string;
    received: string;
    open_quantity: string;
    order_price: string;
};
type Item = {
    id: number;
    goods_receipt_item_id: number;
    receipt_no: string;
    posted: boolean;
    sku: string;
    item: string;
    unit: string;
    quantity: string;
    unit_price: string;
    line_amount: string;
};
type Props = {
    clinic: { id: number; name: string };
    invoice: {
        id: number;
        supplier_invoice_no: string;
        supplier: string | null;
        status: string;
        currency_code: string;
        total_amount: string;
        lines_total: string;
        minor_units: number;
    };
    filters: { q: string };
    items: Paginated<Item>;
    receiptLines: ReceiptLine[];
    abilities: { create: boolean; update: boolean };
};

/** A stored 4-decimal value without its noise zeros, padded to the given decimals. No floats. */
export function decimalText(value: string, places = 0): string {
    const [whole, fraction = ''] = value.split('.');
    const kept = fraction.replace(/0+$/, '').padEnd(places, '0');

    return kept ? `${whole}.${kept}` : whole;
}

export default function SupplierInvoiceItems({
    clinic,
    invoice,
    filters,
    items,
    receiptLines,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Item | 'new' | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const invoicesUrl = `/clinic/${clinic.id}/supplier-invoices`;
    const base = `${invoicesUrl}/${invoice.id}/items`;
    const places = invoice.minor_units;
    const money = (value: string) => (
        <bdi dir="ltr">
            {decimalText(value, places)} {invoice.currency_code}
        </bdi>
    );
    const matches =
        decimalText(invoice.lines_total, places) ===
        decimalText(invoice.total_amount, places);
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
    const visit = (changes: { q?: string; page?: number }) =>
        router.get(base, { ...filters, ...changes }, options);

    function remove(row: Item) {
        if (
            !window.confirm(
                t(':action — :name?', {
                    action: t('Remove line'),
                    name: row.item,
                }),
            )
        )
            return;
        router.delete(`${base}/${row.id}`, options);
    }

    return (
        <div
            dir={direction}
            className="module-index min-w-0 space-y-5 p-4 md:p-6"
            aria-busy={loading}
        >
            <Head title={t('Invoice lines')} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading
                    title={`${t('Invoice lines')} · ${invoice.supplier_invoice_no}`}
                    description={`${clinic.name} · ${invoice.supplier ?? '—'}`}
                />
                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" asChild>
                        <Link href={invoicesUrl}>{t('Supplier invoices')}</Link>
                    </Button>
                    {abilities.create && (
                        <Button onClick={() => setEditor('new')}>
                            {t('Add line')}
                        </Button>
                    )}
                </div>
            </div>
            {invoice.status !== 'draft' && (
                <p className="text-sm text-muted-foreground">
                    {t('Lines can change only while the invoice is a draft.')}
                </p>
            )}
            <dl className="flex flex-wrap gap-x-8 gap-y-2 text-sm">
                <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                        {t('Total amount')}
                    </dt>
                    <dd className="font-medium">
                        {money(invoice.total_amount)}
                    </dd>
                </div>
                <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                        {t('Sum of lines')}
                    </dt>
                    <dd className="font-medium">
                        {money(invoice.lines_total)}
                    </dd>
                </div>
            </dl>
            {invoice.status === 'draft' && !matches && (
                <p className="text-sm text-destructive">
                    {t(
                        'The invoice can be approved only when the lines add up to its total.',
                    )}
                </p>
            )}
            <form
                className="flex min-w-0 flex-wrap gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    const q = new FormData(event.currentTarget).get('q');
                    visit({ q: typeof q === 'string' ? q : '' });
                }}
            >
                <Input
                    className="min-w-0 flex-1 sm:max-w-sm"
                    name="q"
                    type="search"
                    dir="auto"
                    key={filters.q}
                    maxLength={80}
                    defaultValue={filters.q}
                    placeholder={t('Search by item or receipt number')}
                    aria-label={t('Search by item or receipt number')}
                />
                <Button type="submit" variant="outline">
                    {t('Search')}
                </Button>
                {filters.q && (
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => visit({ q: '' })}
                    >
                        {t('Clear filters')}
                    </Button>
                )}
            </form>
            {loading && <p role="status">{t('Loading…')}</p>}
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {!items.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filters.q ? t('No matching lines.') : t('No lines yet.')}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {[
                                    'Item',
                                    'Receipt number',
                                    'Quantity',
                                    'Unit price',
                                    'Line total',
                                    ...(abilities.update ? ['Actions'] : []),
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
                            {items.data.map((row) => (
                                <tr key={row.id} className="align-top">
                                    <th
                                        scope="row"
                                        className="min-w-40 p-3 text-start font-medium break-words"
                                    >
                                        <bdi>{row.item}</bdi>
                                        <bdi
                                            dir="ltr"
                                            className="block font-mono text-xs font-normal text-muted-foreground"
                                        >
                                            {row.sku}
                                        </bdi>
                                    </th>
                                    <td className="p-3 whitespace-nowrap">
                                        <bdi dir="ltr" className="font-mono">
                                            {row.receipt_no}
                                        </bdi>
                                        {!row.posted && (
                                            <span className="block text-xs text-amber-700">
                                                {t('Receipt not posted')}
                                            </span>
                                        )}
                                    </td>
                                    <td className="p-3 whitespace-nowrap">
                                        <bdi dir="ltr">
                                            {decimalText(row.quantity)}{' '}
                                            {row.unit}
                                        </bdi>
                                    </td>
                                    <td className="p-3 whitespace-nowrap">
                                        {money(row.unit_price)}
                                    </td>
                                    <td className="p-3 whitespace-nowrap">
                                        {money(row.line_amount)}
                                    </td>
                                    {abilities.update && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-1">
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
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    disabled={loading}
                                                    onClick={() => remove(row)}
                                                >
                                                    {t('Remove line')}
                                                </Button>
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {items.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button
                        variant="outline"
                        disabled={loading || items.current_page <= 1}
                        onClick={() => visit({ page: items.current_page - 1 })}
                    >
                        {t('Previous')}
                    </Button>
                    <span>
                        {t('Page :page of :pages', {
                            page: items.current_page,
                            pages: items.last_page,
                        })}
                    </span>
                    <Button
                        variant="outline"
                        disabled={
                            loading || items.current_page >= items.last_page
                        }
                        onClick={() => visit({ page: items.current_page + 1 })}
                    >
                        {t('Next')}
                    </Button>
                </div>
            )}
            {editor && (
                <ItemForm
                    row={editor === 'new' ? null : editor}
                    base={base}
                    receiptLines={receiptLines}
                    places={places}
                    close={() => setEditor(null)}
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

function ItemForm({
    row,
    base,
    receiptLines,
    places,
    close,
}: {
    row: Item | null;
    base: string;
    receiptLines: ReceiptLine[];
    places: number;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        ...(row ? {} : { goods_receipt_item_id: '' }),
        quantity: row ? decimalText(row.quantity) : '',
        unit_price: row ? decimalText(row.unit_price, places) : '',
    } as {
        goods_receipt_item_id?: string;
        quantity: string;
        unit_price: string;
    });
    const open = receiptLines.filter(
        (entry) => decimalText(entry.open_quantity) !== '0',
    );
    // Choosing a receipt line fills what is still open and the price of the order; both can be changed to match the bill.
    const choose = (event: { target: { value: string } }) => {
        const entry = open.find(
            (line) => String(line.id) === event.target.value,
        );
        form.setData({
            goods_receipt_item_id: event.target.value,
            quantity: entry ? decimalText(entry.open_quantity) : '',
            unit_price: entry ? decimalText(entry.order_price, places) : '',
        });
    };
    // A refused state change comes back on "invoice", which is not a form field.
    const errors = form.errors as Record<string, string | undefined>;
    const set =
        (field: keyof typeof form.data) =>
        (event: { target: { value: string } }) =>
            form.setData(field, event.target.value);

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (row) form.put(`${base}/${row.id}`, options);
        else form.post(base, options);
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
                        {row ? t('Edit line') : t('Add line')}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            'Enter the invoice exactly as the supplier wrote it.',
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <InputError message={errors.invoice} />
                    {row ? (
                        <p className="text-sm">
                            <bdi>{row.item}</bdi> ·{' '}
                            <bdi dir="ltr">{row.receipt_no}</bdi>
                        </p>
                    ) : (
                        <Field
                            label={t('Receipt line')}
                            error={errors.goods_receipt_item_id}
                        >
                            <select
                                name="goods_receipt_item_id"
                                className="h-9 w-full rounded-md border bg-background px-3 text-sm"
                                required
                                value={form.data.goods_receipt_item_id}
                                onChange={choose}
                            >
                                <option value="">
                                    {open.length
                                        ? t('Choose a receipt line')
                                        : t(
                                              'Nothing received from this supplier can be billed.',
                                          )}
                                </option>
                                {open.map((entry) => (
                                    <option key={entry.id} value={entry.id}>
                                        {[
                                            entry.receipt_no,
                                            entry.item,
                                            entry.branch,
                                            `${t('Open quantity')}: ${decimalText(entry.open_quantity)} ${entry.unit}`,
                                            ...(entry.posted
                                                ? []
                                                : [t('Receipt not posted')]),
                                        ].join(' · ')}
                                    </option>
                                ))}
                            </select>
                        </Field>
                    )}
                    <Field label={t('Quantity')} error={errors.quantity}>
                        <Input
                            name="quantity"
                            dir="ltr"
                            inputMode="decimal"
                            required
                            value={form.data.quantity}
                            onChange={set('quantity')}
                        />
                    </Field>
                    <Field label={t('Unit price')} error={errors.unit_price}>
                        <Input
                            name="unit_price"
                            dir="ltr"
                            inputMode="decimal"
                            required
                            value={form.data.unit_price}
                            onChange={set('unit_price')}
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
