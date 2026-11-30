import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

type Department = {
    id: number;
    name: string;
    is_active: boolean;
    localized_name?: string | null;
    clinic_id?: number;
    clinic_name?: string;
};
type Filters = {
    q: string | null;
    state: string | null;
    sort: string;
    direction: string;
};

export default function Departments({
    clinic,
    clinicOptions = [],
    departmentsUrl: url,
    filters,
    departments,
    canManage,
}: {
    clinic: { id: number; name: string } | null;
    clinicOptions?: { id: number; name: string }[];
    departmentsUrl: string;
    filters: Filters;
    departments: {
        data: Department[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const allClinics = clinic === null;
    const clinicUrl = (id: number | string) =>
        `/platform/tenants/clinics/${id}/departments`;
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Department | null>(null);
    const form = useForm({ name: '' });
    const { can, errors: pageErrors } = usePage().props;
    const errors = (pageErrors ?? {}) as Record<string, string>;

    function edit(department: Department | null) {
        setEditing(department);
        form.clearErrors();
        form.setData({ name: department?.name ?? '' });
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Departments')} />
            <Heading title={t('Departments')} description={clinic?.name} />
            {allClinics && (
                <label className="grid max-w-sm gap-1">
                    {t('Open a clinic to add or change departments')}
                    <select
                        className={selectStyle}
                        defaultValue=""
                        onChange={(event) =>
                            router.get(clinicUrl(event.target.value))
                        }
                    >
                        <option value="" disabled>
                            {t('Choose a clinic')}
                        </option>
                        {clinicOptions.map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.name}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query);
                }}
            >
                <label>
                    {t('Search')}
                    <Input
                        maxLength={100}
                        value={query.q ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, q: event.target.value })
                        }
                    />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        className={selectStyle}
                        value={query.state ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, state: event.target.value })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Inactive')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="name">{t('Name')}</option>
                        <option value="id">{t('ID')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort order')}
                    <select
                        className={selectStyle}
                        value={query.direction}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                direction: event.target.value,
                            })
                        }
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <Button variant="outline">{t('Apply filters')}</Button>
            </form>
            {canManage && (
                <form
                    id="department-editor"
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        if (editing) form.put(`${url}/${editing.id}`, options);
                        else form.post(url, options);
                    }}
                >
                    <h2 className="font-medium">
                        {t(editing ? 'Rename department' : 'Add department')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Name')}
                        <Input
                            dir="auto"
                            required
                            maxLength={120}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={form.processing}>{t('Save')}</Button>
                        {editing && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => edit(null)}
                            >
                                {t('Cancel')}
                            </Button>
                        )}
                    </div>
                </form>
            )}
            <InputError message={errors.is_active} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {['Name', 'Status']
                                .concat(allClinics ? ['Clinic'] : [])
                                .concat(canManage ? ['Actions'] : [])
                                .map((label) => (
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
                        {departments.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>{row.localized_name ?? row.name}</bdi>
                                    {can?.viewDepartmentTranslations &&
                                        (clinic?.id ?? row.clinic_id) && (
                                            <Link
                                                className="block font-normal underline underline-offset-2"
                                                href={`${clinicUrl(clinic?.id ?? row.clinic_id ?? 0)}/${row.id}/translations`}
                                            >
                                                {t('Translations')}
                                            </Link>
                                        )}
                                    {can?.viewPositions &&
                                        (clinic?.id ?? row.clinic_id) && (
                                            <Link
                                                className="block font-normal underline underline-offset-2"
                                                href={
                                                    clinicUrl(
                                                        clinic?.id ??
                                                            row.clinic_id ??
                                                            0,
                                                    ) +
                                                    '/' +
                                                    row.id +
                                                    '/positions'
                                                }
                                            >
                                                {t('Positions')}
                                            </Link>
                                        )}
                                </th>
                                <td className="p-3">
                                    {t(row.is_active ? 'Active' : 'Inactive')}
                                </td>
                                {allClinics && (
                                    <td className="p-3">
                                        <Link
                                            className="underline underline-offset-2"
                                            href={clinicUrl(row.clinic_id ?? 0)}
                                        >
                                            <bdi>{row.clinic_name}</bdi>
                                        </Link>
                                    </td>
                                )}
                                {canManage && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <a
                                                    href="#department-editor"
                                                    onClick={() => edit(row)}
                                                >
                                                    {t('Rename department')}
                                                </a>
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    router.patch(
                                                        `${url}/${row.id}/status`,
                                                        {
                                                            is_active:
                                                                !row.is_active,
                                                        },
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                {t(
                                                    row.is_active
                                                        ? 'Deactivate'
                                                        : 'Reactivate',
                                                )}
                                            </Button>
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {departments.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={canManage || allClinics ? 3 : 2}
                                    className="p-3"
                                >
                                    {t('No departments found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {departments.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {departments.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={departments.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {departments.current_page} / {departments.last_page}
                    </bdi>
                    {departments.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={departments.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
