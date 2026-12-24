import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const labels = {
    operating: 'Operating address',
    entrance: 'Entrance',
    delivery: 'Delivery address',
} as const;
const fields = {
    city_or_locality: ['City or locality', 160],
    district_or_neighborhood: ['District or neighborhood', 160],
    street_address: ['Street address', undefined],
    building_name: ['Building name', 180],
    postal_code: ['Postal code', 40],
    landmark: ['Landmark', 160],
} as const;
type TextField = keyof typeof fields;
type Address = Record<TextField, string | null> & {
    id: number;
    address_type: keyof typeof labels;
    administrative_area_id: number;
    administrative_area: { canonical_name: string } | null;
    directions: string | null;
    latitude: string | null;
    longitude: string | null;
    is_primary: boolean;
    deleted_at: string | null;
};
type Area = { id: number; canonical_name: string; is_active: boolean };
type Props = {
    clinic: { id: number; name: string };
    branch: { id: number; name: string; country_iso2: string | null };
    addresses: Paginated<Address>;
    filters: {
        q: string;
        type: string;
        primary: string;
        area: number | '';
        sort: string;
        dir: string;
        per_page: number;
        state: 'active' | 'deleted' | 'all';
    };
    areas: Area[];
    branchAddressesUrl: string;
    canManage: boolean;
};
const selectClass = 'h-9 rounded-md border bg-background px-2';

export default function BranchAddressesIndex({
    clinic,
    branch,
    addresses,
    filters,
    areas,
    branchAddressesUrl: url,
    canManage,
}: Props) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Address | 'new' | null>(null);
    const [actionError, setActionError] = useState('');
    const [busyId, setBusyId] = useState<number | null>(null);
    const selects = [
        ['type', 'Address type', [['', 'All'], ...Object.entries(labels)]],
        [
            'primary',
            'Primary address',
            [
                ['', 'All'],
                ['yes', 'Yes'],
                ['no', 'No'],
            ],
        ],
        [
            'sort',
            'Sort by',
            [
                ['city_or_locality', 'City or locality'],
                ['address_type', 'Address type'],
                ['is_primary', 'Primary address'],
                ['created_at', 'Created at'],
            ],
        ],
        [
            'dir',
            'Sort direction',
            [
                ['asc', 'Ascending'],
                ['desc', 'Descending'],
            ],
        ],
    ] as const;

    return (
        <div dir={direction} className="module-index">
            <Head title={t('Branch addresses')} />
            <div className="flex flex-wrap justify-between gap-3">
                <Heading
                    title={t('Branch addresses')}
                    description={`${clinic.name} / ${branch.name}`}
                />
                {canManage && (
                    <Button onClick={() => setEditing('new')}>
                        {t('Add address')}
                    </Button>
                )}
            </div>
            <form
                key={JSON.stringify(filters)}
                action={url}
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(
                        url,
                        Object.fromEntries(new FormData(event.currentTarget)),
                    );
                }}
            >
                <label className="grid gap-1">
                    {t('Search addresses')}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
                </label>
                {selects.map(([field, label, options]) => (
                    <label key={field} className="grid gap-1">
                        {t(label)}
                        <select
                            className={selectClass}
                            name={field}
                            defaultValue={filters[field]}
                        >
                            {options.map(([value, name]) => (
                                <option key={value} value={value}>
                                    {t(name)}
                                </option>
                            ))}
                        </select>
                    </label>
                ))}
                <label className="grid gap-1">
                    {t('Administrative area')}
                    <select
                        className={selectClass}
                        name="area"
                        defaultValue={filters.area}
                    >
                        <option value="">{t('All')}</option>
                        {areas.map((area) => (
                            <option key={area.id} value={area.id}>
                                {area.canonical_name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Record status')}
                    <select className={selectClass} name="state" defaultValue={filters.state}>
                        <option value="active">{t('Active')}</option>
                        <option value="deleted">{t('Removed')}</option>
                        <option value="all">{t('All')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Rows per page')}
                    <select
                        className={selectClass}
                        name="per_page"
                        defaultValue={filters.per_page}
                    >
                        {[10, 25, 50, 100].map((size) => (
                            <option key={size} value={size}>
                                {size}
                            </option>
                        ))}
                    </select>
                </label>
                <Button type="submit">{t('Apply filters')}</Button>
            </form>
            {actionError && <p role="alert" className="text-destructive">{actionError}</p>}
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                'Address type',
                                'City or locality',
                                'Administrative area',
                                'Primary address',
                                ...(canManage ? ['Actions'] : []),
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
                        {addresses.data.map((row) => (
                            <tr key={row.id} className="border-t">
                                <td className="p-3">
                                    {t(labels[row.address_type])}
                                </td>
                                <td className="p-3">
                                    <bdi>{row.city_or_locality}</bdi>
                                    <details className="mt-1">
                                        <summary>
                                            {t('Address details')}
                                        </summary>
                                        <dl className="grid gap-1">
                                            {Object.entries(fields)
                                                .filter(
                                                    ([field]) =>
                                                        field !==
                                                        'city_or_locality',
                                                )
                                                .map(
                                                    ([field, [label]]) =>
                                                        row[
                                                            field as TextField
                                                        ] && (
                                                            <div key={field}>
                                                                <dt>
                                                                    {t(label)}
                                                                </dt>
                                                                <dd dir="auto">
                                                                    {
                                                                        row[
                                                                            field as TextField
                                                                        ]
                                                                    }
                                                                </dd>
                                                            </div>
                                                        ),
                                                )}
                                            {row.directions && (
                                                <div>
                                                    <dt>{t('Directions')}</dt>
                                                    <dd
                                                        dir="auto"
                                                        className="whitespace-pre-wrap"
                                                    >
                                                        {row.directions}
                                                    </dd>
                                                </div>
                                            )}
                                            {row.latitude !== null && (
                                                <div>
                                                    <dt>{t('Coordinates')}</dt>
                                                    <dd dir="ltr">
                                                        {row.latitude},{' '}
                                                        {row.longitude}
                                                    </dd>
                                                </div>
                                            )}
                                        </dl>
                                    </details>
                                </td>
                                <td className="p-3">
                                    <bdi>
                                        {row.administrative_area
                                            ?.canonical_name ?? '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {t(row.is_primary ? 'Yes' : 'No')}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        {row.deleted_at ? (
                                            <Button size="sm" variant="outline" disabled={busyId === row.id} onClick={() => {
                                                setActionError('');
                                                setBusyId(row.id);
                                                router.post(`${url}/${row.id}/restore`, {}, {
                                                    preserveScroll: true,
                                                    onFinish: () => setBusyId(null),
                                                    onError: (errors) => setActionError(Object.values(errors)[0] ?? ''),
                                                });
                                            }}>{t('Restore')}</Button>
                                        ) : (
                                            <div className="flex gap-2">
                                                <Button size="sm" variant="outline" onClick={() => setEditing(row)}>{t('Edit')}</Button>
                                                <Button size="sm" variant="destructive" disabled={busyId === row.id} onClick={() => {
                                                    if (!window.confirm(t('Remove this branch address?'))) return;
                                                    setActionError('');
                                                    setBusyId(row.id);
                                                    router.delete(`${url}/${row.id}`, {
                                                        preserveScroll: true,
                                                        onFinish: () => setBusyId(null),
                                                        onError: (errors) => setActionError(Object.values(errors)[0] ?? ''),
                                                    });
                                                }}>{t('Remove')}</Button>
                                            </div>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {addresses.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 5 : 4} className="p-3">
                                    {t('No addresses found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav
                aria-label={t('Pagination')}
                className="flex flex-wrap items-center gap-3"
            >
                <span>
                    {t('Page :page of :total', {
                        page: addresses.current_page,
                        total: addresses.last_page,
                    })}
                </span>
                {addresses.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link href={addresses.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {addresses.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={addresses.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </nav>
            {editing !== null && (
                <AddressEditor
                    row={editing === 'new' ? null : editing}
                    areas={areas}
                    url={url}
                    country={branch.country_iso2}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function AddressEditor({
    row,
    areas,
    url,
    country,
    close,
}: {
    row: Address | null;
    areas: Area[];
    url: string;
    country: string | null;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        address_type: row?.address_type ?? 'operating',
        administrative_area_id: String(row?.administrative_area_id ?? ''),
        city_or_locality: row?.city_or_locality ?? '',
        district_or_neighborhood: row?.district_or_neighborhood ?? '',
        street_address: row?.street_address ?? '',
        building_name: row?.building_name ?? '',
        postal_code: row?.postal_code ?? '',
        landmark: row?.landmark ?? '',
        directions: row?.directions ?? '',
        latitude: row?.latitude ?? '',
        longitude: row?.longitude ?? '',
        is_primary: row?.is_primary ?? false,
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent
                dir={direction}
                className="max-h-[90vh] overflow-y-auto"
            >
                <DialogTitle>
                    {t(row ? 'Edit address' : 'Add address')}
                </DialogTitle>
                <DialogDescription>
                    {t('Country')} <bdi dir="ltr">{country}</bdi>
                </DialogDescription>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (
                            form.processing ||
                            (form.data.is_primary &&
                                !row?.is_primary &&
                                !window.confirm(
                                    t('Set this as the primary address?'),
                                ))
                        )
                            return;
                        const options = {
                            preserveScroll: true,
                            onSuccess: close,
                        };
                        if (row) form.put(`${url}/${row.id}`, options);
                        else form.post(url, options);
                    }}
                >
                    <label className="grid gap-1">
                        {t('Address type')}
                        <select
                            className={selectClass}
                            value={form.data.address_type}
                            onChange={(event) =>
                                form.setData(
                                    'address_type',
                                    event.currentTarget
                                        .value as keyof typeof labels,
                                )
                            }
                        >
                            {Object.entries(labels).map(([code, label]) => (
                                <option key={code} value={code}>
                                    {t(label)}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.address_type} />
                    <label className="grid gap-1">
                        {t('Administrative area')}
                        <select
                            className={selectClass}
                        required
                            value={form.data.administrative_area_id}
                            onChange={(event) =>
                                form.setData(
                                    'administrative_area_id',
                                    event.currentTarget.value,
                                )
                            }
                        >
                            {areas
                                .filter(
                                    (area) =>
                                        area.is_active ||
                                        area.id === row?.administrative_area_id,
                                )
                                .map((area) => (
                                    <option
                                        key={area.id}
                                        value={area.id}
                                        disabled={!area.is_active}
                                    >
                                        {area.canonical_name}
                                    </option>
                                ))}
                        </select>
                    </label>
                    <InputError message={errors.administrative_area_id} />
                    {(Object.keys(fields) as TextField[]).map((field) => (
                        <div key={field}>
                            <label className="grid gap-1">
                                {t(fields[field][0])}
                                <Input
                                    dir="auto"
                                    required={field === 'city_or_locality' || field === 'street_address'}
                                    maxLength={fields[field][1]}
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
                    <label className="grid gap-1">
                        {t('Directions')}
                        <textarea
                            dir="auto"
                            className="rounded-md border bg-background p-2"
                            rows={3}
                            maxLength={2000}
                            value={form.data.directions}
                            onChange={(event) =>
                                form.setData(
                                    'directions',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.directions} />
                    <div className="grid grid-cols-2 gap-2">
                        {(['latitude', 'longitude'] as const).map((field) => (
                            <div key={field}>
                                <label className="grid gap-1">
                                    {t(
                                        field === 'latitude'
                                            ? 'Latitude'
                                            : 'Longitude',
                                    )}
                                    <Input
                                        dir="ltr"
                                        type="number"
                                        step="0.000001"
                                        min={field === 'latitude' ? -90 : -180}
                                        max={field === 'latitude' ? 90 : 180}
                                        value={form.data[field]}
                                        required={Boolean(
                                            form.data[
                                                field === 'latitude'
                                                    ? 'longitude'
                                                    : 'latitude'
                                            ],
                                        )}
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
                    </div>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_primary}
                            onChange={(event) =>
                                form.setData(
                                    'is_primary',
                                    event.currentTarget.checked,
                                )
                            }
                        />
                        {t('Primary address')}
                    </label>
                    <InputError
                        message={
                            errors.is_primary ??
                            errors.branch_id ??
                            errors.status
                        }
                    />
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
