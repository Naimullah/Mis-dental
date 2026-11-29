import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Option } from '@/types/clinic';
import type { Paginated } from '@/types/currency';

type Clinic = { id: number; name: string; status: string };
type Country = { iso2: string; english_name: string };
type Area = { id: number; canonical_name: string; level_code: string };
type Address = {
    id: number;
    clinic_id: number;
    clinic: Clinic;
    country_code: string;
    administrative_area_id: number | null;
    administrative_area: { id: number; canonical_name: string } | null;
    address_type: 'head_office' | 'correspondence';
    locality_name: string;
    street_address: string;
    building: string | null;
    postal_code: string | null;
    landmark: string | null;
    latitude: string | null;
    longitude: string | null;
};
type Filters = {
    q: string;
    clinic: number | '';
    country: string;
    type: string;
    sort: string;
    dir: string;
    per_page: number;
};

const url = '/platform/tenants/clinic-addresses';
const selectClass = 'h-9 rounded-md border bg-background px-2';

export default function ClinicAddressesIndex({
    addresses,
    filters,
    clinics,
    countries,
    types,
    canManage,
}: {
    addresses: Paginated<Address>;
    filters: Filters;
    clinics: Clinic[];
    countries: Country[];
    types: Option[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Address | 'new' | null>(null);

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Clinic addresses')} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t('Clinic addresses')} />
                {canManage &&
                    clinics.some((clinic) => clinic.status !== 'closed') && (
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
                    {t('Search by locality, street or postal code')}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
                </label>
                <label className="grid gap-1">
                    {t('Clinic')}
                    <select
                        name="clinic"
                        defaultValue={filters.clinic}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        {clinics.map((clinic) => (
                            <option key={clinic.id} value={clinic.id}>
                                {clinic.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Country')}
                    <select
                        name="country"
                        defaultValue={filters.country}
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
                <label className="grid gap-1">
                    {t('Address type')}
                    <select
                        name="type"
                        defaultValue={filters.type}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        {types.map(({ value, label }) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        name="sort"
                        defaultValue={filters.sort}
                        className={selectClass}
                    >
                        <option value="locality_name">{t('Locality')}</option>
                        <option value="address_type">
                            {t('Address type')}
                        </option>
                        <option value="country_code">{t('Country')}</option>
                        <option value="created_at">{t('Created')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort direction')}
                    <select
                        name="dir"
                        defaultValue={filters.dir}
                        className={selectClass}
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Rows per page')}
                    <select
                        name="per_page"
                        defaultValue={filters.per_page}
                        className={selectClass}
                    >
                        {[10, 25, 50].map((size) => (
                            <option key={size} value={size}>
                                {size}
                            </option>
                        ))}
                    </select>
                </label>
                <Button type="submit">{t('Apply filters')}</Button>
            </form>
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                'Clinic',
                                'Address type',
                                'Country',
                                'Administrative area',
                                'Locality',
                                'Street address',
                                'Postal code',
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
                        {addresses.data.map((address) => (
                            <tr key={address.id} className="border-t">
                                <td className="p-3">
                                    <bdi>{address.clinic.name}</bdi>
                                </td>
                                <td className="p-3">
                                    {
                                        types.find(
                                            ({ value }) =>
                                                value === address.address_type,
                                        )?.label
                                    }
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{address.country_code}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>
                                        {address.administrative_area
                                            ?.canonical_name ?? '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{address.locality_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{address.street_address}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {address.postal_code ?? '—'}
                                    </bdi>
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        {address.clinic.status !== 'closed' && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setEditing(address)
                                                }
                                            >
                                                {t('Edit')}
                                            </Button>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {addresses.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 8 : 7} className="p-3">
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
                    <Button variant="outline" asChild>
                        <Link href={addresses.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {addresses.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={addresses.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </nav>
            {editing !== null && (
                <AddressDialog
                    address={editing === 'new' ? null : editing}
                    clinics={clinics}
                    countries={countries}
                    types={types}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function AddressDialog({
    address,
    clinics,
    countries,
    types,
    close,
}: {
    address: Address | null;
    clinics: Clinic[];
    countries: Country[];
    types: Option[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const [clinic, setClinic] = useState(String(address?.clinic_id ?? ''));
    const [areas, setAreas] = useState<Area[]>([]);
    const form = useForm({
        address_type: address?.address_type ?? 'head_office',
        country_code: address?.country_code ?? '',
        administrative_area_id: address?.administrative_area_id
            ? String(address.administrative_area_id)
            : '',
        locality_name: address?.locality_name ?? '',
        street_address: address?.street_address ?? '',
        building: address?.building ?? '',
        postal_code: address?.postal_code ?? '',
        landmark: address?.landmark ?? '',
        latitude: address?.latitude ?? '',
        longitude: address?.longitude ?? '',
    });
    const errors: Record<string, string | undefined> = form.errors;
    const country = form.data.country_code;

    useEffect(() => {
        if (!country) {
            setAreas([]);

            return;
        }

        const controller = new AbortController();
        fetch(`${url}/areas?country=${encodeURIComponent(country)}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then((response) => (response.ok ? response.json() : []))
            .then((rows: Area[]) => setAreas(rows))
            .catch(() => setAreas([]));

        return () => controller.abort();
    }, [country]);

    const text = (
        name: 'locality_name' | 'street_address' | 'building' | 'landmark',
        label: string,
        max: number,
        required = false,
    ) => (
        <>
            <label className="grid gap-1">
                {t(label)}
                <Input
                    required={required}
                    dir="auto"
                    maxLength={max}
                    value={form.data[name]}
                    onChange={(event) =>
                        form.setData(name, event.currentTarget.value)
                    }
                />
            </label>
            <InputError message={errors[name]} />
        </>
    );

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent
                dir={direction}
                aria-describedby={undefined}
                className="max-h-[90vh] overflow-y-auto"
            >
                <DialogTitle>
                    {t(address ? 'Edit address' : 'Add address')}
                </DialogTitle>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (form.processing) return;
                        const options = {
                            preserveScroll: true,
                            onSuccess: close,
                        };
                        if (address) {
                            form.put(`${url}/${clinic}/${address.id}`, options);
                        } else {
                            form.post(`${url}/${clinic}`, options);
                        }
                    }}
                >
                    <label className="grid gap-1">
                        {t('Clinic')}
                        <select
                            required
                            disabled={address !== null}
                            value={clinic}
                            onChange={(event) =>
                                setClinic(event.currentTarget.value)
                            }
                            className={selectClass}
                        >
                            <option value="">{t('Choose a clinic')}</option>
                            {clinics
                                .filter((option) => option.status !== 'closed')
                                .map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                        </select>
                    </label>
                    <label className="grid gap-1">
                        {t('Address type')}
                        <select
                            required
                            value={form.data.address_type}
                            onChange={(event) =>
                                form.setData(
                                    'address_type',
                                    event.currentTarget
                                        .value as Address['address_type'],
                                )
                            }
                            className={selectClass}
                        >
                            {types.map(({ value, label }) => (
                                <option key={value} value={value}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.address_type} />
                    <label className="grid gap-1">
                        {t('Country')}
                        <select
                            required
                            value={form.data.country_code}
                            onChange={(event) => {
                                form.setData({
                                    ...form.data,
                                    country_code: event.currentTarget.value,
                                    administrative_area_id: '',
                                });
                            }}
                            className={selectClass}
                        >
                            <option value="">{t('Choose a country')}</option>
                            {countries.map((option) => (
                                <option key={option.iso2} value={option.iso2}>
                                    {option.english_name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.country_code} />
                    <label className="grid gap-1">
                        {t('Administrative area')}
                        <select
                            value={form.data.administrative_area_id}
                            onChange={(event) =>
                                form.setData(
                                    'administrative_area_id',
                                    event.currentTarget.value,
                                )
                            }
                            className={selectClass}
                        >
                            <option value="">{t('No area')}</option>
                            {areas.map((area) => (
                                <option key={area.id} value={area.id}>
                                    {area.canonical_name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.administrative_area_id} />
                    {text('locality_name', 'Locality', 160, true)}
                    {text('street_address', 'Street address', 255, true)}
                    {text('building', 'Building', 120)}
                    <label className="grid gap-1">
                        {t('Postal code')}
                        <Input
                            dir="ltr"
                            maxLength={20}
                            value={form.data.postal_code}
                            onChange={(event) =>
                                form.setData(
                                    'postal_code',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.postal_code} />
                    {text('landmark', 'Landmark', 160)}
                    <div className="grid grid-cols-2 gap-3">
                        <label className="grid gap-1">
                            {t('Latitude')}
                            <Input
                                dir="ltr"
                                inputMode="decimal"
                                maxLength={11}
                                value={form.data.latitude}
                                onChange={(event) =>
                                    form.setData(
                                        'latitude',
                                        event.currentTarget.value,
                                    )
                                }
                            />
                        </label>
                        <label className="grid gap-1">
                            {t('Longitude')}
                            <Input
                                dir="ltr"
                                inputMode="decimal"
                                maxLength={11}
                                value={form.data.longitude}
                                onChange={(event) =>
                                    form.setData(
                                        'longitude',
                                        event.currentTarget.value,
                                    )
                                }
                            />
                        </label>
                    </div>
                    <InputError message={errors.latitude ?? errors.longitude} />
                    <InputError message={errors.status} />
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
