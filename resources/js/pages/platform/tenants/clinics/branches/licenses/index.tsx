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

type Type = { id: number; name: string; is_active: boolean };
type License = {
    id: number;
    license_type_id: number;
    license_type_name: string;
    license_number: string;
    issuing_authority: string;
    issued_on: string;
    expires_on: string | null;
    verification_status: 'pending' | 'verified' | 'rejected';
    deleted_at?: string | null;
};
type Filters = {
    q: string;
    type: number | '';
    status: string;
    expiry: string;
    sort: string;
    dir: string;
    per_page: number;
    lifecycle?: 'active' | 'removed';
};
const selectClass = 'h-9 rounded-md border bg-background px-2';

export default function BranchLicensesIndex({
    clinic,
    branch,
    branchLicensesUrl: url,
    licenses,
    types,
    statuses,
    filters,
    canManage,
    canVerify,
}: {
    clinic: { id: number; name: string };
    branch: { id: number; name: string };
    branchLicensesUrl: string;
    licenses: Paginated<License>;
    types: Type[];
    statuses: { value: string; label: string }[];
    filters: Filters;
    canManage: boolean;
    canVerify: boolean;
}) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<License | 'new' | null>(null);
    const [deciding, setDeciding] = useState(false);
    const [error, setError] = useState('');
    const eligible = types.filter((type) => type.is_active);
    const hasActions = canManage || canVerify;

    function decide(row: License, status: 'verified' | 'rejected') {
        if (
            !window.confirm(
                t(
                    status === 'verified'
                        ? 'Verify this branch license?'
                        : 'Reject this branch license?',
                ),
            )
        )
            return;
        setDeciding(true);
        setError('');
        router.patch(
            `${url}/${row.id}/decision`,
            { verification_status: status },
            {
                preserveScroll: true,
                onError: (errors) => setError(Object.values(errors).join(' ')),
                onFinish: () => setDeciding(false),
            },
        );
    }

    function changeLifecycle(row: License, restore: boolean) {
        if (!window.confirm(t(restore ? 'Restore this branch license?' : 'Remove this branch license?'))) return;
        const options = { preserveScroll: true, onError: (errors: Record<string, string>) => setError(Object.values(errors).join(' ')) };
        if (restore) router.post(`${url}/${row.id}/restore`, {}, options);
        else router.delete(`${url}/${row.id}`, options);
    }

    return (
        <div dir={direction} className="module-index">
            <Head title={t('Branch licenses')} />
            <div className="flex flex-wrap justify-between gap-3">
                <Heading
                    title={t('Branch licenses')}
                    description={`${clinic.name} / ${branch.name}`}
                />
                {canManage && filters.lifecycle !== 'removed' && eligible.length > 0 && (
                    <Button onClick={() => setEditing('new')}>
                        {t('Add license')}
                    </Button>
                )}
            </div>
            <form
                action={url}
                key={JSON.stringify(filters)}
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
                    {t('Search by license number or issuing authority')}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
                </label>
                <label className="grid gap-1">
                    {t('License type')}
                    <select
                        name="type"
                        defaultValue={filters.type}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        {types.map((type) => (
                            <option key={type.id} value={type.id}>
                                {type.name}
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
                    {t('Expiry')}
                    <select
                        name="expiry"
                        defaultValue={filters.expiry}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        <option value="expired">{t('Expired')}</option>
                        <option value="expiring">{t('Expiring soon')}</option>
                        <option value="valid">{t('Valid')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        name="sort"
                        defaultValue={filters.sort}
                        className={selectClass}
                    >
                        <option value="expires_on">{t('Expires on')}</option>
                        <option value="issued_on">{t('Issued on')}</option>
                        <option value="license_number">
                            {t('License number')}
                        </option>
                        <option value="verification_status">
                            {t('Status')}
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
                {canManage && (
                    <label className="grid gap-1">
                        {t('License records')}
                        <select name="lifecycle" defaultValue={filters.lifecycle ?? 'active'} className={selectClass}>
                            <option value="active">{t('Active')}</option>
                            <option value="removed">{t('Removed')}</option>
                        </select>
                    </label>
                )}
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
                                'License type',
                                'License number',
                                'Issuing authority',
                                'Issued on',
                                'Expires on',
                                'Status',
                                ...(hasActions ? ['Actions'] : []),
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
                        {licenses.data.map((row) => (
                            <tr key={row.id} className="border-t">
                                <td className="p-3">
                                    <bdi>{row.license_type_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.license_number}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.issuing_authority}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.issued_on}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.expires_on ?? '—'}</bdi>
                                </td>
                                <td className="p-3">
                                    {
                                        statuses.find(
                                            ({ value }) =>
                                                value ===
                                                row.verification_status,
                                        )?.label
                                    }
                                </td>
                                {hasActions && (
                                    <td className="p-3">
                                        {filters.lifecycle === 'removed' ? (
                                            canManage && <Button variant="outline" size="sm" onClick={() => changeLifecycle(row, true)}>{t('Restore')}</Button>
                                        ) : <>
                                        {row.verification_status ===
                                            'pending' && (
                                            <div className="flex flex-wrap gap-2">
                                                {canManage && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setEditing(row)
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
                                                            disabled={deciding}
                                                            onClick={() =>
                                                                decide(
                                                                    row,
                                                                    'verified',
                                                                )
                                                            }
                                                        >
                                                            {t('Verify')}
                                                        </Button>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={deciding}
                                                            onClick={() =>
                                                                decide(
                                                                    row,
                                                                    'rejected',
                                                                )
                                                            }
                                                        >
                                                            {t('Reject')}
                                                        </Button>
                                                    </>
                                                )}
                                            </div>
                                        )}
                                        {canManage && <Button variant="outline" size="sm" onClick={() => changeLifecycle(row, false)}>{t('Remove')}</Button>}
                                        </>}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {licenses.data.length === 0 && (
                            <tr>
                                <td
                                    className="p-3"
                                    colSpan={hasActions ? 7 : 6}
                                >
                                    {t('No branch licenses found.')}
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
                        page: licenses.current_page,
                        total: licenses.last_page,
                    })}
                </span>
                {licenses.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link href={licenses.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {licenses.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={licenses.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </nav>
            {editing !== null && (
                <LicenseEditor
                    row={editing === 'new' ? null : editing}
                    types={eligible}
                    url={url}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function LicenseEditor({
    row,
    types,
    url,
    close,
}: {
    row: License | null;
    types: Type[];
    url: string;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        license_type_id: String(row?.license_type_id ?? ''),
        license_number: row?.license_number ?? '',
        issuing_authority: row?.issuing_authority ?? '',
        issued_on: row?.issued_on ?? '',
        expires_on: row?.expires_on ?? '',
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent dir={direction}>
                <DialogTitle>
                    {t(row ? 'Edit license' : 'Add license')}
                </DialogTitle>
                <DialogDescription>
                    {t('Branch facility license')}
                </DialogDescription>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (form.processing) return;
                        const options = {
                            preserveScroll: true,
                            onSuccess: close,
                        };
                        if (row) {
                            form.transform(
                                ({ license_type_id: _type, ...details }) =>
                                    details,
                            );
                            form.put(`${url}/${row.id}`, options);
                        } else form.post(url, options);
                    }}
                >
                    {row ? (
                        <p>
                            <bdi>{row.license_type_name}</bdi>
                        </p>
                    ) : (
                        <label className="grid gap-1">
                            {t('License type')}
                            <select
                                required
                                value={form.data.license_type_id}
                                className={selectClass}
                                onChange={(event) =>
                                    form.setData(
                                        'license_type_id',
                                        event.currentTarget.value,
                                    )
                                }
                            >
                                <option value="">
                                    {t('Choose a license type')}
                                </option>
                                {types.map((type) => (
                                    <option key={type.id} value={type.id}>
                                        {type.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    <InputError message={errors.license_type_id} />
                    {(
                        [
                            'license_number',
                            'issuing_authority',
                            'issued_on',
                            'expires_on',
                        ] as const
                    ).map((field) => {
                        const labels = {
                            license_number: 'License number',
                            issuing_authority: 'Issuing authority',
                            issued_on: 'Issued on',
                            expires_on: 'Expires on',
                        };
                        const date =
                            field === 'issued_on' || field === 'expires_on';
                        return (
                            <div key={field}>
                                <label className="grid gap-1">
                                    {t(labels[field])}
                                    <Input
                                        required={field !== 'expires_on'}
                                        type={date ? 'date' : 'text'}
                                        dir={date ? 'ltr' : 'auto'}
                                        min={
                                            field === 'expires_on'
                                                ? form.data.issued_on ||
                                                  undefined
                                                : undefined
                                        }
                                        maxLength={
                                            date
                                                ? undefined
                                                : field === 'license_number'
                                                  ? 40
                                                  : 160
                                        }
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
                        );
                    })}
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
