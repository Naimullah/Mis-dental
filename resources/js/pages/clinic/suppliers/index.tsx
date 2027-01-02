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

const states = { active: 'Active', blocked: 'Blocked', inactive: 'Inactive' };
const actions = {
    active: ['Block', 'Deactivate'],
    blocked: ['Unblock'],
    inactive: ['Activate', 'Archive'],
} as const;
const sortLabels = {
    legal_name: 'Legal name',
    supplier_code: 'Supplier code',
    country_code: 'Country',
    status: 'Status',
};
const selectClass = 'h-9 rounded-md border bg-background px-3 text-sm';
type Supplier = {
    id: number;
    supplier_code: string;
    legal_name: string;
    contact_name: string;
    country_code: string;
    phone_e164?: string | null;
    email?: string | null;
    status: keyof typeof states;
    archived: boolean;
};
type Filters = { q: string; status: string; sort: string; dir: string };
type Props = {
    clinic: { id: number; name: string };
    filters: Filters;
    countries: { iso2: string; english_name: string }[];
    suppliers: Paginated<Supplier>;
    abilities: { create: boolean; update: boolean };
};

export default function Suppliers({
    clinic,
    filters,
    countries,
    suppliers,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Supplier | 'new' | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const url = `/clinic/${clinic.id}/suppliers`;
    const filtered = filters.q || filters.status !== 'all';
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

    function change(row: Supplier, action: string) {
        if (
            !window.confirm(
                t(':action — :name?', {
                    action: t(action),
                    name: row.legal_name,
                }),
            )
        )
            return;
        const path = `${url}/${row.id}`;
        if (action === 'Archive') router.delete(path, options);
        else if (action === 'Restore')
            router.post(path + '/restore', {}, options);
        else router.patch(path + '/' + action.toLowerCase(), {}, options);
    }

    return (
        <div
            dir={direction}
            className="module-index min-w-0 space-y-5 p-4 md:p-6"
            aria-busy={loading}
        >
            <Head title={t('Suppliers')} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading title={t('Suppliers')} description={clinic.name} />
                {abilities.create && (
                    <Button onClick={() => setEditor('new')}>
                        {t('Add supplier')}
                    </Button>
                )}
            </div>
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
                        type="search"
                        dir="auto"
                        key={filters.q}
                        maxLength={100}
                        defaultValue={filters.q}
                        placeholder={t('Search by code, legal name or contact')}
                        aria-label={t('Search by code, legal name or contact')}
                    />
                    <Button type="submit" variant="outline">
                        {t('Search')}
                    </Button>
                </form>
                <select
                    className={selectClass}
                    value={filters.status}
                    aria-label={t('Status')}
                    onChange={(e) => visit({ status: e.target.value })}
                >
                    {Object.entries({
                        all: 'All',
                        ...states,
                        archived: 'Archived',
                    }).map(([value, label]) => (
                        <option key={value} value={value}>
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
            {!suppliers.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filtered
                        ? t('No matching suppliers.')
                        : t('No suppliers yet.')}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {[
                                    'Supplier code',
                                    'Legal name',
                                    'Contact name',
                                    ...(abilities.update
                                        ? ['Phone', 'Email']
                                        : []),
                                    'Country',
                                    'Status',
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
                            {suppliers.data.map((row) => (
                                <tr key={row.id}>
                                    <td className="p-3 font-mono">
                                        <bdi dir="ltr">{row.supplier_code}</bdi>
                                    </td>
                                    <th
                                        scope="row"
                                        className="max-w-60 p-3 text-start font-medium wrap-anywhere"
                                    >
                                        <bdi>{row.legal_name}</bdi>
                                    </th>
                                    <td className="max-w-52 p-3 wrap-anywhere">
                                        <bdi>{row.contact_name}</bdi>
                                    </td>
                                    {abilities.update && (
                                        <>
                                            <td className="p-3">
                                                <bdi dir="ltr">
                                                    {row.phone_e164 || '—'}
                                                </bdi>
                                            </td>
                                            <td className="max-w-56 p-3 wrap-anywhere">
                                                <bdi dir="ltr">
                                                    {row.email || '—'}
                                                </bdi>
                                            </td>
                                        </>
                                    )}
                                    <td className="p-3">{row.country_code}</td>
                                    <td className="p-3">
                                        <span className="rounded-md bg-muted px-2 py-1 text-xs whitespace-nowrap">
                                            {row.archived
                                                ? t('Archived')
                                                : t(states[row.status])}
                                        </span>
                                    </td>
                                    {abilities.update && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-1">
                                                {!row.archived && (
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
                                                {(row.archived
                                                    ? ['Restore']
                                                    : actions[row.status]
                                                ).map((action) => (
                                                    <Button
                                                        key={action}
                                                        size="sm"
                                                        variant="ghost"
                                                        disabled={loading}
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
            {suppliers.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button
                        variant="outline"
                        disabled={loading || suppliers.current_page <= 1}
                        onClick={() =>
                            visit({ page: suppliers.current_page - 1 })
                        }
                    >
                        {t('Previous')}
                    </Button>
                    <span>
                        {t('Page :page of :pages', {
                            page: suppliers.current_page,
                            pages: suppliers.last_page,
                        })}
                    </span>
                    <Button
                        variant="outline"
                        disabled={
                            loading ||
                            suppliers.current_page >= suppliers.last_page
                        }
                        onClick={() =>
                            visit({ page: suppliers.current_page + 1 })
                        }
                    >
                        {t('Next')}
                    </Button>
                </div>
            )}
            {editor && (
                <SupplierForm
                    row={editor === 'new' ? null : editor}
                    url={url}
                    countries={countries}
                    close={() => setEditor(null)}
                />
            )}
        </div>
    );
}

const inputs = [
    ['supplier_code', 'Supplier code', 'text', 40],
    ['legal_name', 'Legal name', 'text', 180],
    ['contact_name', 'Contact name', 'text', 180],
    ['phone_e164', 'Phone', 'tel', 16],
    ['email', 'Email', 'email', 254],
] as const;

function SupplierForm({
    row,
    url,
    countries,
    close,
}: {
    row: Supplier | null;
    url: string;
    countries: Props['countries'];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        supplier_code: row?.supplier_code ?? '',
        legal_name: row?.legal_name ?? '',
        contact_name: row?.contact_name ?? '',
        phone_e164: row?.phone_e164 ?? '',
        email: row?.email ?? '',
        country_code: row?.country_code ?? '',
    });
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (row) {
            form.transform(({ supplier_code: _code, ...details }) => details);
            form.put(`${url}/${row.id}`, options);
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
                        {row ? t('Edit supplier') : t('Add supplier')}
                    </DialogTitle>
                    <DialogDescription>
                        {row?.legal_name ?? t('Suppliers')}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    {inputs.map(([field, label, type, limit]) => {
                        const optional = type !== 'text';
                        return (
                            <label
                                key={field}
                                className="block space-y-1 text-sm"
                            >
                                <span>
                                    {t(label)}
                                    {optional && (
                                        <span className="text-muted-foreground">
                                            {' '}
                                            ({t('Optional')})
                                        </span>
                                    )}
                                </span>
                                <Input
                                    name={field}
                                    type={type}
                                    required={!optional}
                                    maxLength={limit}
                                    readOnly={
                                        !!row && field === 'supplier_code'
                                    }
                                    dir={
                                        optional || field === 'supplier_code'
                                            ? 'ltr'
                                            : 'auto'
                                    }
                                    value={form.data[field]}
                                    onChange={(e) =>
                                        form.setData(field, e.target.value)
                                    }
                                    aria-invalid={!!form.errors[field]}
                                />
                                <InputError message={form.errors[field]} />
                            </label>
                        );
                    })}
                    <label className="block space-y-1 text-sm">
                        <span>{t('Country')}</span>
                        <select
                            name="country_code"
                            className={selectClass + ' w-full'}
                            required
                            value={form.data.country_code}
                            onChange={(e) =>
                                form.setData('country_code', e.target.value)
                            }
                        >
                            <option value="">{t('Choose…')}</option>
                            {row &&
                                !countries.some(
                                    (c) => c.iso2 === row.country_code,
                                ) && (
                                    <option value={row.country_code}>
                                        {row.country_code}
                                    </option>
                                )}
                            {countries.map((country) => (
                                <option key={country.iso2} value={country.iso2}>
                                    {country.english_name} ({country.iso2})
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.country_code} />
                    </label>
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
