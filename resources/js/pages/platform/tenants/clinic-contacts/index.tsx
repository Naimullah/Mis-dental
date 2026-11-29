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
type Contact = {
    id: number;
    clinic_id: number;
    clinic: Clinic;
    contact_type: string;
    contact_value: string;
    is_primary: boolean;
    is_public: boolean;
};
type Filters = {
    q: string;
    clinic: number | '';
    type: string;
    visibility: string;
    sort: string;
    dir: string;
    per_page: number;
};

const clinicContactsUrl = '/platform/tenants/clinic-contacts';
const selectClass = 'h-9 rounded-md border bg-background px-2';

export default function ClinicContactsIndex({
    contacts,
    clinics,
    types,
    filters,
    canManage,
    branch,
    branchContactsUrl,
}: {
    contacts: Paginated<Contact>;
    clinics: Clinic[];
    types: Option[];
    filters: Filters;
    canManage: boolean;
    branch?: { id: number; name: string };
    branchContactsUrl?: string;
}) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Contact | 'new' | null>(null);
    const [removing, setRemoving] = useState(false);
    const [error, setError] = useState('');
    const url = branchContactsUrl ?? clinicContactsUrl;
    const title = branch ? 'Branch contacts' : 'Clinic contacts';

    function remove(contact: Contact) {
        if (
            !window.confirm(
                t(
                    branch
                        ? 'Remove this branch contact?'
                        : 'Remove this clinic contact?',
                ),
            )
        ) {
            return;
        }
        setRemoving(true);
        setError('');
        const parent = branchContactsUrl ?? `${url}/${contact.clinic_id}`;
        router.delete(`${parent}/${contact.id}`, {
            preserveScroll: true,
            onError: (errors) => setError(Object.values(errors).join(' ')),
            onFinish: () => setRemoving(false),
        });
    }

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t(title)} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading
                    title={t(title)}
                    description={
                        branch
                            ? `${clinics[0]?.name ?? ''} / ${branch.name}`
                            : undefined
                    }
                />
                {canManage &&
                    clinics.some((clinic) => clinic.status !== 'closed') && (
                        <Button onClick={() => setEditing('new')}>
                            {t('Add contact')}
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
                    {t(
                        branch
                            ? 'Search by contact value'
                            : 'Search by clinic or contact value',
                    )}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
                </label>
                {!branch && (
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
                )}
                <label className="grid gap-1">
                    {t('Contact type')}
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
                    {t('Visibility')}
                    <select
                        name="visibility"
                        defaultValue={filters.visibility}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        <option value="public">{t('Public contact')}</option>
                        <option value="private">{t('Private contact')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        name="sort"
                        defaultValue={filters.sort}
                        className={selectClass}
                    >
                        <option value="contact_type">
                            {t('Contact type')}
                        </option>
                        <option value="contact_value">
                            {t('Contact value')}
                        </option>
                        <option value="created_at">{t('Created at')}</option>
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
                                ...(branch ? [] : ['Clinic']),
                                'Contact type',
                                'Contact value',
                                'Primary contact',
                                'Visibility',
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
                        {contacts.data.map((contact) => (
                            <tr key={contact.id} className="border-t">
                                {!branch && (
                                    <td className="p-3">
                                        <bdi>{contact.clinic.name}</bdi>
                                    </td>
                                )}
                                <td className="p-3">
                                    {
                                        types.find(
                                            ({ value }) =>
                                                value === contact.contact_type,
                                        )?.label
                                    }
                                </td>
                                <td className="max-w-sm p-3 break-all">
                                    <bdi dir="ltr">{contact.contact_value}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(contact.is_primary ? 'Yes' : 'No')}
                                </td>
                                <td className="p-3">
                                    {t(
                                        contact.is_public
                                            ? 'Public contact'
                                            : 'Private contact',
                                    )}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        {contact.clinic.status !== 'closed' && (
                                            <div className="flex flex-wrap gap-2">
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        setEditing(contact)
                                                    }
                                                >
                                                    {t('Edit')}
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={removing}
                                                    onClick={() =>
                                                        remove(contact)
                                                    }
                                                >
                                                    {t('Remove')}
                                                </Button>
                                            </div>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {contacts.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={
                                        4 + Number(!branch) + Number(canManage)
                                    }
                                    className="p-3"
                                >
                                    {t(
                                        branch
                                            ? 'No branch contacts found.'
                                            : 'No clinic contacts found.',
                                    )}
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
                        page: contacts.current_page,
                        total: contacts.last_page,
                    })}
                </span>
                {contacts.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link href={contacts.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {contacts.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={contacts.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </nav>
            {editing !== null && (
                <ContactDialog
                    contact={editing === 'new' ? null : editing}
                    initialClinic={filters.clinic}
                    branchContactsUrl={branchContactsUrl}
                    clinics={clinics.filter(
                        (clinic) => clinic.status !== 'closed',
                    )}
                    types={types}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function ContactDialog({
    contact,
    initialClinic,
    clinics,
    types,
    close,
    branchContactsUrl,
}: {
    contact: Contact | null;
    initialClinic: number | '';
    clinics: Clinic[];
    types: Option[];
    close: () => void;
    branchContactsUrl?: string;
}) {
    const { t, direction } = useTrans();
    const [clinic, setClinic] = useState(
        String(
            contact?.clinic_id ??
                (clinics.some(({ id }) => id === initialClinic)
                    ? initialClinic
                    : ''),
        ),
    );
    const form = useForm({
        contact_type: contact?.contact_type ?? '',
        contact_value: contact?.contact_value ?? '',
        is_primary: contact?.is_primary ?? false,
        is_public: contact?.is_public ?? false,
    });
    const errors: Record<string, string | undefined> = form.errors;
    const inputType =
        form.data.contact_type === 'website'
            ? 'url'
            : form.data.contact_type === 'phone'
              ? 'tel'
              : 'text';

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent dir={direction} aria-describedby={undefined}>
                <DialogTitle>
                    {t(contact ? 'Edit contact' : 'Add contact')}
                </DialogTitle>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if ((!clinic && !branchContactsUrl) || form.processing)
                            return;
                        const parent =
                            branchContactsUrl ??
                            `${clinicContactsUrl}/${clinic}`;
                        const options = {
                            preserveScroll: true,
                            onSuccess: close,
                        };
                        if (contact) {
                            form.put(`${parent}/${contact.id}`, options);
                        } else {
                            form.post(parent, options);
                        }
                    }}
                >
                    {!branchContactsUrl && (
                        <label className="grid gap-1">
                            {t('Clinic')}
                            <select
                                required
                                disabled={contact !== null}
                                value={clinic}
                                className={selectClass}
                                onChange={(event) =>
                                    setClinic(event.currentTarget.value)
                                }
                            >
                                <option value="">{t('Choose a clinic')}</option>
                                {clinics.map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    <label className="grid gap-1">
                        {t('Contact type')}
                        <select
                            required
                            value={form.data.contact_type}
                            className={selectClass}
                            onChange={(event) =>
                                form.setData(
                                    'contact_type',
                                    event.currentTarget.value,
                                )
                            }
                        >
                            <option value="">
                                {t('Choose a contact type')}
                            </option>
                            {types.map(({ value, label }) => (
                                <option key={value} value={value}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.contact_type} />
                    <label className="grid gap-1">
                        {t('Contact value')}
                        <Input
                            required
                            dir="ltr"
                            type={inputType}
                            maxLength={512}
                            value={form.data.contact_value}
                            onChange={(event) =>
                                form.setData(
                                    'contact_value',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.contact_value} />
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
                        {t('Primary contact')}
                    </label>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_public}
                            onChange={(event) =>
                                form.setData(
                                    'is_public',
                                    event.currentTarget.checked,
                                )
                            }
                        />
                        {t('Public contact')}
                    </label>
                    <InputError
                        message={
                            errors.is_primary ??
                            errors.is_public ??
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
