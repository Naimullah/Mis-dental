import { Head, router, useForm } from '@inertiajs/react';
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
import type { Paginated } from '@/types/currency';

type Entry = { id: number; name: string };
type Row = {
    id: number;
    item_name: string;
    sku: string;
    base_unit_code: string;
    location_name: string;
    location_code: string;
    minimum_quantity: string;
    reorder_quantity: string;
    is_active: boolean;
    archived: boolean;
};
type Filters = { q: string; status: string; sort: string; dir: string };
type Props = {
    clinic: Entry;
    branch: Entry;
    filters: Filters;
    policies: Paginated<Row>;
    items: (Entry & {
        sku: string;
        base_unit_code: string;
        precision: number;
    })[];
    locations: (Entry & { code: string })[];
    abilities: { create: boolean; update: boolean };
};
const selectClass =
    'h-9 max-w-full rounded-md border bg-background px-3 text-sm';
const quantities = {
    minimum_quantity: 'Minimum quantity',
    reorder_quantity: 'Reorder quantity',
} as const;
const columns = {
    item: 'Item',
    location: 'Stock location',
    ...quantities,
    status: 'Status',
};
const display = (amount: string) =>
    amount.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');

export default function ReorderPolicies({
    clinic,
    branch,
    filters,
    policies,
    items,
    locations,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Row | 'new' | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const url = `/clinics/${clinic.id}/branches/${branch.id}/inventory-reorder-policies`;
    const filtered = filters.q || filters.status !== 'all';
    const available = !!items.length && !!locations.length;
    const options = {
        preserveScroll: true,
        onStart: () => {
            setError('');
            setLoading(true);
        },
        onFinish: () => setLoading(false),
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0] ?? ''),
    };
    const visit = (changes: Partial<Filters> & { page?: number }) =>
        router.get(url, { ...filters, ...changes }, options);

    function change(row: Row, action: string) {
        if (
            !window.confirm(
                t(':action — :name?', {
                    action: t(action),
                    name: row.item_name + ' · ' + row.location_name,
                }),
            )
        )
            return;
        const path = url + '/' + row.id;
        if (action === 'Archive') router.delete(path, options);
        else if (action === 'Restore')
            router.post(path + '/restore', {}, options);
        else router.patch(path + '/' + action.toLowerCase(), {}, options);
    }

    return (
        <div dir={direction} className="module-index" aria-busy={loading}>
            <Head title={t('Reorder policies')} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading
                    title={t('Reorder policies')}
                    description={clinic.name + ' · ' + branch.name}
                />
                {abilities.create && (
                    <Button
                        disabled={!available || loading}
                        onClick={() => setEditor('new')}
                    >
                        {t('Add reorder policy')}
                    </Button>
                )}
            </div>
            {abilities.create && !available && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t(
                        'No active items or locations are available for this policy.',
                    )}
                </p>
            )}
            <div className="module-filters flex flex-wrap items-center gap-2">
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
                        key={filters.q}
                        type="search"
                        dir="auto"
                        defaultValue={filters.q}
                        maxLength={100}
                        aria-label={t('Search by item, SKU or location')}
                        placeholder={t('Search by item, SKU or location')}
                    />
                    <Button variant="outline" type="submit">
                        {t('Search')}
                    </Button>
                </form>
                <select
                    className={selectClass}
                    value={filters.status}
                    aria-label={t('Status')}
                    onChange={(e) => visit({ status: e.target.value })}
                >
                    {['All', 'Active', 'Inactive', 'Archived'].map((label) => (
                        <option key={label} value={label.toLowerCase()}>
                            {t(label)}
                        </option>
                    ))}
                </select>
                <select
                    className={selectClass}
                    value={filters.sort}
                    aria-label={t('Sort by')}
                    onChange={(e) => visit({ sort: e.target.value })}
                >
                    {Object.entries(columns).map(([field, label]) => (
                        <option value={field} key={field}>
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
                    {filters.dir === 'asc' ? t('Ascending') : t('Descending')}
                </Button>
                {filtered && (
                    <Button
                        variant="ghost"
                        onClick={() => visit({ q: '', status: 'all' })}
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
            {!policies.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filtered
                        ? t('No matching reorder policies.')
                        : t('No reorder policies yet.')}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start">
                        <thead className="bg-muted/50">
                            <tr>
                                {Object.values(columns).map((label) => (
                                    <th
                                        key={label}
                                        scope="col"
                                        className="text-start"
                                    >
                                        {t(label)}
                                    </th>
                                ))}
                                {abilities.update && (
                                    <th className="text-start" scope="col">
                                        {t('Actions')}
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {policies.data.map((row) => (
                                <tr key={row.id}>
                                    <th
                                        scope="row"
                                        className="min-w-36 text-start font-medium wrap-anywhere"
                                    >
                                        <bdi>{row.item_name}</bdi>
                                        <div className="text-sm text-muted-foreground">
                                            <bdi dir="ltr">{row.sku}</bdi>
                                        </div>
                                    </th>
                                    <td className="min-w-32 wrap-anywhere">
                                        <bdi>{row.location_name}</bdi>
                                        <div className="text-sm text-muted-foreground">
                                            <bdi dir="ltr">
                                                {row.location_code}
                                            </bdi>
                                        </div>
                                    </td>
                                    {[
                                        row.minimum_quantity,
                                        row.reorder_quantity,
                                    ].map((value, index) => (
                                        <td
                                            key={index}
                                            className="whitespace-nowrap tabular-nums"
                                        >
                                            <bdi dir="ltr">
                                                {display(value)}{' '}
                                                {row.base_unit_code}
                                            </bdi>
                                        </td>
                                    ))}
                                    <td>
                                        <span className="rounded-md bg-muted px-2 py-1 text-xs whitespace-nowrap">
                                            {row.archived
                                                ? t('Archived')
                                                : row.is_active
                                                  ? t('Active')
                                                  : t('Inactive')}
                                        </span>
                                    </td>
                                    {abilities.update && (
                                        <td>
                                            <div className="flex flex-wrap gap-1">
                                                {!row.archived && (
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={loading}
                                                        onClick={() =>
                                                            setEditor(row)
                                                        }
                                                    >
                                                        {t('Edit')}
                                                    </Button>
                                                )}
                                                {(row.archived
                                                    ? ['Restore']
                                                    : row.is_active
                                                      ? ['Deactivate']
                                                      : ['Activate', 'Archive']
                                                ).map((action) => (
                                                    <Button
                                                        size="sm"
                                                        key={action}
                                                        disabled={loading}
                                                        variant="ghost"
                                                        onClick={() =>
                                                            change(row, action)
                                                        }
                                                    >
                                                        {t(action)}
                                                    </Button>
                                                ))}
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {policies.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button
                        variant="outline"
                        disabled={loading || policies.current_page <= 1}
                        onClick={() =>
                            visit({ page: policies.current_page - 1 })
                        }
                    >
                        {t('Previous')}
                    </Button>
                    <span>
                        {t('Page :page of :pages', {
                            page: policies.current_page,
                            pages: policies.last_page,
                        })}
                    </span>
                    <Button
                        variant="outline"
                        disabled={
                            loading ||
                            policies.current_page >= policies.last_page
                        }
                        onClick={() =>
                            visit({ page: policies.current_page + 1 })
                        }
                    >
                        {t('Next')}
                    </Button>
                </div>
            )}
            {editor && (
                <PolicyForm
                    row={editor === 'new' ? null : editor}
                    items={items}
                    locations={locations}
                    url={url}
                    close={() => setEditor(null)}
                />
            )}
        </div>
    );
}

function PolicyForm({
    row,
    items,
    locations,
    url,
    close,
}: Pick<Props, 'items' | 'locations'> & {
    row: Row | null;
    url: string;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        item_id: '',
        stock_location_id: '',
        minimum_quantity: row ? display(row.minimum_quantity) : '',
        reorder_quantity: row ? display(row.reorder_quantity) : '',
    });
    const selected = items.find(
        (item) => String(item.id) === form.data.item_id,
    );
    const unit = row?.base_unit_code ?? selected?.base_unit_code;
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (row) {
            form.transform(({ minimum_quantity, reorder_quantity }) => ({
                minimum_quantity,
                reorder_quantity,
            }));
            form.put(url + '/' + row.id, options);
        } else form.post(url, options);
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
                        {row
                            ? t('Edit reorder policy')
                            : t('Add reorder policy')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('Enter quantities in the item’s base unit.')}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="grid min-w-0 gap-4 text-sm">
                    {row ? (
                        <div className="rounded-md bg-muted p-3 wrap-anywhere">
                            <bdi>
                                {row.item_name} ({row.sku})
                            </bdi>{' '}
                            ·{' '}
                            <bdi>
                                {row.location_name} ({row.location_code})
                            </bdi>
                        </div>
                    ) : (
                        <>
                            <label className="grid min-w-0 gap-1">
                                {t('Item')}
                                <select
                                    className={selectClass}
                                    required
                                    name="item_id"
                                    value={form.data.item_id}
                                    onChange={(e) =>
                                        form.setData('item_id', e.target.value)
                                    }
                                >
                                    <option value="">{t('Choose…')}</option>
                                    {items.map((item) => (
                                        <option value={item.id} key={item.id}>
                                            {item.name} ({item.sku})
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="grid min-w-0 gap-1">
                                {t('Stock location')}
                                <select
                                    className={selectClass}
                                    required
                                    name="stock_location_id"
                                    value={form.data.stock_location_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'stock_location_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">{t('Choose…')}</option>
                                    {locations.map((location) => (
                                        <option
                                            value={location.id}
                                            key={location.id}
                                        >
                                            {location.name} ({location.code})
                                        </option>
                                    ))}
                                </select>
                            </label>
                        </>
                    )}
                    <InputError message={form.errors.item_id} />
                    <InputError message={form.errors.stock_location_id} />
                    {unit && (
                        <p className="text-muted-foreground">
                            {t('Base unit')} · <bdi dir="ltr">{unit}</bdi>
                            {selected && (
                                <>
                                    {' '}
                                    ·{' '}
                                    {t(
                                        'This unit allows up to :places decimal places.',
                                        {
                                            places: Math.min(
                                                4,
                                                selected.precision,
                                            ),
                                        },
                                    )}
                                </>
                            )}
                        </p>
                    )}
                    {(
                        Object.keys(quantities) as (keyof typeof quantities)[]
                    ).map((field) => (
                        <label key={field} className="grid gap-1">
                            {t(quantities[field])}
                            <Input
                                dir="ltr"
                                name={field}
                                required
                                inputMode="decimal"
                                maxLength={19}
                                aria-invalid={!!form.errors[field]}
                                value={form.data[field]}
                                onChange={(e) =>
                                    form.setData(field, e.target.value)
                                }
                            />
                            <InputError message={form.errors[field]} />
                        </label>
                    ))}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                            onClick={close}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? t('Saving…') : t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
