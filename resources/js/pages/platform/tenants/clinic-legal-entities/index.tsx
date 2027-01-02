import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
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
type Entity = {
    id: number;
    clinic_id: number;
    clinic: Clinic;
    country_code: string;
    legal_name: string;
    registration_number: string | null;
    registered_at: string | null;
    has_tax_identifier: boolean;
    registration_status: 'draft' | 'registered' | 'retired';
};
type Filters = {
    q: string;
    clinic: number | '';
    country: string;
    status: string;
    sort: string;
    dir: string;
    per_page: number;
};

const url = '/platform/tenants/clinic-legal-entities';
const selectClass = 'h-9 rounded-md border bg-background px-2';

export default function ClinicLegalEntitiesIndex({
    entities,
    filters,
    clinics,
    countries,
    statuses,
    canManage,
}: {
    entities: Paginated<Entity>;
    filters: Filters;
    clinics: Clinic[];
    countries: Country[];
    statuses: Option[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Entity | 'new' | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    function transition(entity: Entity, action: 'register' | 'retire') {
        if (
            !window.confirm(
                t(
                    action === 'register'
                        ? 'Register and lock this legal entity?'
                        : 'Retire this legal entity?',
                ),
            )
        ) {
            return;
        }

        setBusy(true);
        setError('');
        router.patch(
            `${url}/${entity.clinic_id}/${entity.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onError: (errors) => setError(Object.values(errors).join(' ')),
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <div dir={direction} className="module-index">
            <Head title={t('Clinic legal entities')} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t('Clinic legal entities')} />
                {canManage &&
                    clinics.some((clinic) => clinic.status !== 'closed') && (
                        <Button onClick={() => setEditing('new')}>
                            {t('Add legal entity')}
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
                    {t('Search by legal name or registration number')}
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
                    {t('Status')}
                    <select
                        name="status"
                        defaultValue={filters.status}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        {statuses.map(({ value, label }) => (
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
                        <option value="legal_name">{t('Legal name')}</option>
                        <option value="country_code">{t('Country')}</option>
                        <option value="registration_status">
                            {t('Status')}
                        </option>
                        <option value="registered_at">
                            {t('Registration date')}
                        </option>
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
            <InputError message={error} />
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                'Legal name',
                                'Clinic',
                                'Country',
                                'Registration number',
                                'Registration date',
                                'Status',
                                'Tax identifier on file',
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
                        {entities.data.map((entity) => (
                            <tr key={entity.id} className="border-t">
                                <td className="p-3">
                                    <bdi>{entity.legal_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{entity.clinic.name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{entity.country_code}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>
                                        {entity.registration_number ?? '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {entity.registered_at ?? '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {
                                        statuses.find(
                                            ({ value }) =>
                                                value ===
                                                entity.registration_status,
                                        )?.label
                                    }
                                </td>
                                <td className="p-3">
                                    {entity.has_tax_identifier
                                        ? t('Yes')
                                        : t('No')}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        {entity.clinic.status !== 'closed' && (
                                            <div className="flex flex-wrap gap-2">
                                                {entity.registration_status ===
                                                    'draft' && (
                                                    <>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setEditing(
                                                                    entity,
                                                                )
                                                            }
                                                        >
                                                            {t('Edit')}
                                                        </Button>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={busy}
                                                            onClick={() =>
                                                                transition(
                                                                    entity,
                                                                    'register',
                                                                )
                                                            }
                                                        >
                                                            {t('Register')}
                                                        </Button>
                                                    </>
                                                )}
                                                {entity.registration_status ===
                                                    'registered' && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            transition(
                                                                entity,
                                                                'retire',
                                                            )
                                                        }
                                                    >
                                                        {t('Retire')}
                                                    </Button>
                                                )}
                                            </div>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {entities.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 8 : 7} className="p-3">
                                    {t('No legal entities found.')}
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
                        page: entities.current_page,
                        total: entities.last_page,
                    })}
                </span>
                {entities.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={entities.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {entities.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={entities.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </nav>
            {editing !== null && (
                <EntityDialog
                    entity={editing === 'new' ? null : editing}
                    clinics={clinics}
                    countries={countries}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function EntityDialog({
    entity,
    clinics,
    countries,
    close,
}: {
    entity: Entity | null;
    clinics: Clinic[];
    countries: Country[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const [clinic, setClinic] = useState(String(entity?.clinic_id ?? ''));
    const [clearTax, setClearTax] = useState(false);
    const form = useForm({
        legal_name: entity?.legal_name ?? '',
        country_code: entity?.country_code ?? '',
        registration_number: entity?.registration_number ?? '',
        registered_at: entity?.registered_at ?? '',
        tax_identifier: '',
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent dir={direction} aria-describedby={undefined}>
                <DialogTitle>
                    {t(entity ? 'Edit legal entity' : 'Add legal entity')}
                </DialogTitle>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (form.processing) return;
                        form.transform(({ tax_identifier, ...details }) => ({
                            ...details,
                            ...(clearTax
                                ? { tax_identifier: null }
                                : tax_identifier.trim()
                                  ? { tax_identifier }
                                  : {}),
                        }));
                        const options = {
                            preserveScroll: true,
                            onSuccess: close,
                            onFinish: () => form.reset('tax_identifier'),
                        };
                        if (entity) {
                            form.put(`${url}/${clinic}/${entity.id}`, options);
                        } else {
                            form.post(`${url}/${clinic}`, options);
                        }
                    }}
                >
                    <label className="grid gap-1">
                        {t('Clinic')}
                        <select
                            required
                            disabled={entity !== null}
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
                        {t('Country')}
                        <select
                            required
                            value={form.data.country_code}
                            onChange={(event) =>
                                form.setData(
                                    'country_code',
                                    event.currentTarget.value,
                                )
                            }
                            className={selectClass}
                        >
                            <option value="">{t('Choose a country')}</option>
                            {countries.map((country) => (
                                <option key={country.iso2} value={country.iso2}>
                                    {country.english_name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.country_code} />
                    <label className="grid gap-1">
                        {t('Legal name')}
                        <Input
                            required
                            dir="auto"
                            maxLength={200}
                            value={form.data.legal_name}
                            onChange={(event) =>
                                form.setData(
                                    'legal_name',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.legal_name} />
                    <label className="grid gap-1">
                        {t('Registration number')}
                        <Input
                            dir="auto"
                            maxLength={120}
                            value={form.data.registration_number}
                            onChange={(event) =>
                                form.setData(
                                    'registration_number',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.registration_number} />
                    <label className="grid gap-1">
                        {t('Registration date')}
                        <Input
                            type="date"
                            value={form.data.registered_at}
                            onChange={(event) =>
                                form.setData(
                                    'registered_at',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.registered_at} />
                    <label className="grid gap-1">
                        {t('Tax identifier')}
                        <Input
                            type="password"
                            autoComplete="new-password"
                            disabled={clearTax}
                            maxLength={255}
                            value={form.data.tax_identifier}
                            onChange={(event) =>
                                form.setData(
                                    'tax_identifier',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    {entity && (
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                checked={clearTax}
                                onChange={(event) =>
                                    setClearTax(event.currentTarget.checked)
                                }
                            />
                            {t('Clear stored tax identifier')}
                        </label>
                    )}
                    {entity && (
                        <p className="text-sm text-muted-foreground">
                            {entity.has_tax_identifier
                                ? t(
                                      'A tax identifier is stored. Leave the field empty to keep it.',
                                  )
                                : t('No tax identifier is stored.')}
                        </p>
                    )}
                    <InputError
                        message={
                            errors.tax_identifier ??
                            errors.registration_status ??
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
