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
type LegalEntity = {
    id: number;
    clinic_id: number;
    legal_name: string;
    country_code: string;
};
type LicenseType = { id: number; country_code: string; name: string };
type License = {
    id: number;
    clinic_id: number;
    clinic: Clinic;
    legal_entity_id: number;
    legal_entity: { id: number; legal_name: string };
    license_type_id: number;
    license_type_name: string;
    license_number: string;
    issued_on: string;
    expires_on: string | null;
    verification_status: 'pending' | 'verified' | 'rejected';
    document_storage_key: string | null;
};
type Filters = {
    q: string;
    clinic: number | '';
    type: number | '';
    status: string;
    expiry: string;
    sort: string;
    dir: string;
    per_page: number;
};

const url = '/platform/tenants/clinic-licenses';
const selectClass = 'h-9 rounded-md border bg-background px-2';
const expiryOptions = [
    ['expired', 'Expired'],
    ['expiring', 'Expiring within 90 days'],
    ['valid', 'Valid'],
] as const;

function expiryState(expires: string | null): '' | 'Expired' | 'Expiring soon' {
    if (!expires) return '';

    const today = new Date().toISOString().slice(0, 10);
    const soon = new Date(Date.now() + 90 * 86_400_000)
        .toISOString()
        .slice(0, 10);

    return expires < today ? 'Expired' : expires <= soon ? 'Expiring soon' : '';
}

export default function ClinicLicensesIndex({
    licenses,
    filters,
    clinics,
    legalEntities,
    licenseTypes,
    statuses,
    canManage,
    canVerify,
}: {
    licenses: Paginated<License>;
    filters: Filters;
    clinics: Clinic[];
    legalEntities: LegalEntity[];
    licenseTypes: LicenseType[];
    statuses: Option[];
    canManage: boolean;
    canVerify: boolean;
}) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<License | 'new' | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    function decide(license: License, action: 'verify' | 'reject') {
        if (
            !window.confirm(
                t(
                    action === 'verify'
                        ? 'Verify this license? It can no longer be edited.'
                        : 'Reject this license? It can no longer be edited.',
                ),
            )
        ) {
            return;
        }

        setBusy(true);
        setError('');
        router.patch(
            `${url}/${license.clinic_id}/${license.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onError: (errors) => setError(Object.values(errors).join(' ')),
                onFinish: () => setBusy(false),
            },
        );
    }

    const showActions = canManage || canVerify;

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Clinic licenses')} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t('Clinic licenses')} />
                {canManage &&
                    legalEntities.some((entity) =>
                        clinics.some(
                            (clinic) =>
                                clinic.id === entity.clinic_id &&
                                clinic.status !== 'closed',
                        ),
                    ) && (
                        <Button onClick={() => setEditing('new')}>
                            {t('Add license')}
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
                    {t('Search by license number')}
                    <Input
                        name="q"
                        type="search"
                        dir="ltr"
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
                    {t('License type')}
                    <select
                        name="type"
                        defaultValue={filters.type}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        {licenseTypes.map((type) => (
                            <option key={type.id} value={type.id}>
                                {type.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Verification status')}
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
                    {t('Expiry')}
                    <select
                        name="expiry"
                        defaultValue={filters.expiry}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        {expiryOptions.map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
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
                        <option value="expires_on">{t('Expiry date')}</option>
                        <option value="issued_on">{t('Issue date')}</option>
                        <option value="license_number">
                            {t('License number')}
                        </option>
                        <option value="verification_status">
                            {t('Verification status')}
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
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                'Clinic',
                                'Legal entity',
                                'License type',
                                'License number',
                                'Issue date',
                                'Expiry date',
                                'Verification status',
                                'Document',
                                ...(showActions ? ['Actions'] : []),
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
                        {licenses.data.map((license) => {
                            const open = license.clinic.status !== 'closed';
                            const pending =
                                license.verification_status === 'pending';
                            const state = expiryState(license.expires_on);

                            return (
                                <tr key={license.id} className="border-t">
                                    <td className="p-3">
                                        <bdi>{license.clinic.name}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>
                                            {license.legal_entity.legal_name}
                                        </bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{license.license_type_name}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi dir="ltr">
                                            {license.license_number}
                                        </bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi dir="ltr">{license.issued_on}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi dir="ltr">
                                            {license.expires_on ?? '—'}
                                        </bdi>
                                        {state !== '' && (
                                            <span className="ms-2 text-xs">
                                                {t(state)}
                                            </span>
                                        )}
                                    </td>
                                    <td className="p-3">
                                        {
                                            statuses.find(
                                                ({ value }) =>
                                                    value ===
                                                    license.verification_status,
                                            )?.label
                                        }
                                    </td>
                                    <td className="p-3">
                                        {license.document_storage_key
                                            ? t('Attached')
                                            : '—'}
                                    </td>
                                    {showActions && (
                                        <td className="p-3">
                                            {open && pending && (
                                                <div className="flex flex-wrap gap-2">
                                                    {canManage && (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setEditing(
                                                                    license,
                                                                )
                                                            }
                                                        >
                                                            {t('Edit')}
                                                        </Button>
                                                    )}
                                                    {canVerify && (
                                                        <>
                                                            <Button
                                                                variant="outline"
                                                                size="sm"
                                                                disabled={busy}
                                                                onClick={() =>
                                                                    decide(
                                                                        license,
                                                                        'verify',
                                                                    )
                                                                }
                                                            >
                                                                {t('Verify')}
                                                            </Button>
                                                            <Button
                                                                variant="outline"
                                                                size="sm"
                                                                disabled={busy}
                                                                onClick={() =>
                                                                    decide(
                                                                        license,
                                                                        'reject',
                                                                    )
                                                                }
                                                            >
                                                                {t('Reject')}
                                                            </Button>
                                                        </>
                                                    )}
                                                </div>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            );
                        })}
                        {licenses.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={showActions ? 9 : 8}
                                    className="p-3"
                                >
                                    {t('No licenses found.')}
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
                        page: licenses.current_page,
                        total: licenses.last_page,
                    })}
                </span>
                {licenses.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={licenses.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {licenses.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={licenses.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </nav>
            {editing !== null && (
                <LicenseDialog
                    license={editing === 'new' ? null : editing}
                    clinics={clinics}
                    legalEntities={legalEntities}
                    licenseTypes={licenseTypes}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function LicenseDialog({
    license,
    clinics,
    legalEntities,
    licenseTypes,
    close,
}: {
    license: License | null;
    clinics: Clinic[];
    legalEntities: LegalEntity[];
    licenseTypes: LicenseType[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const [clinic, setClinic] = useState(String(license?.clinic_id ?? ''));
    const form = useForm({
        legal_entity_id: String(license?.legal_entity_id ?? ''),
        license_type_id: String(license?.license_type_id ?? ''),
        license_number: license?.license_number ?? '',
        issued_on: license?.issued_on ?? '',
        expires_on: license?.expires_on ?? '',
    });
    const errors: Record<string, string | undefined> = form.errors;
    const entities = legalEntities.filter(
        (entity) => String(entity.clinic_id) === clinic,
    );
    const country = legalEntities.find(
        (entity) => String(entity.id) === form.data.legal_entity_id,
    )?.country_code;
    const types = licenseTypes.filter((type) => type.country_code === country);

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent dir={direction} aria-describedby={undefined}>
                <DialogTitle>
                    {t(license ? 'Edit license' : 'Add license')}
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
                        if (license) {
                            form.transform(
                                ({
                                    legal_entity_id: _entity,
                                    license_type_id: _type,
                                    ...details
                                }) => details,
                            );
                            form.put(`${url}/${clinic}/${license.id}`, options);
                        } else {
                            form.post(`${url}/${clinic}`, options);
                        }
                    }}
                >
                    <label className="grid gap-1">
                        {t('Clinic')}
                        <select
                            required
                            disabled={license !== null}
                            value={clinic}
                            onChange={(event) => {
                                setClinic(event.currentTarget.value);
                                form.setData({
                                    ...form.data,
                                    legal_entity_id: '',
                                    license_type_id: '',
                                });
                            }}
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
                        {t('Legal entity')}
                        <select
                            required
                            disabled={license !== null}
                            value={form.data.legal_entity_id}
                            onChange={(event) =>
                                form.setData({
                                    ...form.data,
                                    legal_entity_id: event.currentTarget.value,
                                    license_type_id: '',
                                })
                            }
                            className={selectClass}
                        >
                            <option value="">
                                {t('Choose a legal entity')}
                            </option>
                            {entities.map((entity) => (
                                <option key={entity.id} value={entity.id}>
                                    {entity.legal_name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.legal_entity_id} />
                    <label className="grid gap-1">
                        {t('License type')}
                        <select
                            required
                            disabled={license !== null}
                            value={form.data.license_type_id}
                            onChange={(event) =>
                                form.setData(
                                    'license_type_id',
                                    event.currentTarget.value,
                                )
                            }
                            className={selectClass}
                        >
                            <option value="">
                                {t('Choose a license type')}
                            </option>
                            {(license ? licenseTypes : types).map((type) => (
                                <option key={type.id} value={type.id}>
                                    {type.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.license_type_id} />
                    <label className="grid gap-1">
                        {t('License number')}
                        <Input
                            required
                            dir="ltr"
                            maxLength={120}
                            value={form.data.license_number}
                            onChange={(event) =>
                                form.setData(
                                    'license_number',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.license_number} />
                    <label className="grid gap-1">
                        {t('Issue date')}
                        <Input
                            required
                            type="date"
                            value={form.data.issued_on}
                            onChange={(event) =>
                                form.setData(
                                    'issued_on',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.issued_on} />
                    <label className="grid gap-1">
                        {t('Expiry date')}
                        <Input
                            type="date"
                            value={form.data.expires_on}
                            onChange={(event) =>
                                form.setData(
                                    'expires_on',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.expires_on} />
                    <InputError
                        message={errors.verification_status ?? errors.status}
                    />
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
