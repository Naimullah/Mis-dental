import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const typeLabels = {
    permanent: 'Permanent',
    fixed_term: 'Fixed term',
    contract: 'Contract',
    visiting: 'Visiting',
} as const;
const statusLabels = {
    active: 'Active',
    on_leave: 'On leave',
    suspended: 'Suspended',
    terminated: 'Terminated',
} as const;

type Employee = {
    id: number;
    clinic_id: number;
    employee_no: string;
    user_id: number | null;
    department_id: number;
    position_id: number;
    first_name: string;
    last_name: string;
    hire_date: string;
    employment_type: keyof typeof typeLabels;
    status: keyof typeof statusLabels;
    clinic_name: string;
    department_name: string;
    position_title: string;
};
type Filters = {
    q: string | null;
    status: string | null;
    type: string | null;
    department: string | number | null;
    sort: string;
    direction: string;
};
const blank = {
    employee_no: '',
    first_name: '',
    last_name: '',
    department_id: '',
    position_id: '',
    user_id: '',
    hire_date: '',
    employment_type: 'permanent',
    status: 'active',
};

export default function Employees({
    clinic,
    clinicOptions = [],
    employeesUrl: url,
    filters,
    employees,
    departments,
    positions,
    users,
    canManage,
    canViewAssignments,
    canViewDocuments = false,
}: {
    clinic: { id: number; name: string } | null;
    clinicOptions?: { id: number; name: string }[];
    employeesUrl: string;
    filters: Filters;
    employees: {
        data: Employee[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    departments: { id: number; name: string; is_active: boolean | number }[];
    positions: {
        id: number;
        department_id: number;
        title: string;
        is_active: boolean | number;
    }[];
    users: { id: number; name: string; username: string }[];
    canManage: boolean;
    canViewAssignments: boolean;
    canViewDocuments?: boolean;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Employee | null>(null);
    const form = useForm(blank);
    const errors: Record<string, string | undefined> = form.errors;
    const clinicUrl = (id: number | string) =>
        `/platform/tenants/clinics/${id}/employees`;

    function edit(row: Employee | null) {
        setEditing(row);
        form.clearErrors();
        form.setData(
            row
                ? {
                      employee_no: row.employee_no,
                      first_name: row.first_name,
                      last_name: row.last_name,
                      department_id: String(row.department_id),
                      position_id: String(row.position_id),
                      user_id: String(row.user_id ?? ''),
                      hire_date: row.hire_date.slice(0, 10),
                      employment_type: row.employment_type,
                      status: row.status,
                  }
                : blank,
        );
    }

    // Retired departments and positions are offered only while the record already uses them.
    const departmentChoices = departments.filter(
        (row) => row.is_active || row.id === editing?.department_id,
    );
    const positionChoices = positions.filter(
        (row) =>
            String(row.department_id) === form.data.department_id &&
            (row.is_active || row.id === editing?.position_id),
    );

    const textField = (
        field: 'employee_no' | 'first_name' | 'last_name' | 'hire_date',
        label: string,
    ) => (
        <label className="grid gap-1">
            {t(label)}
            <Input
                required
                type={field === 'hire_date' ? 'date' : 'text'}
                dir={field.endsWith('name') ? 'auto' : 'ltr'}
                readOnly={field === 'employee_no' && editing !== null}
                value={form.data[field]}
                onChange={(event) => form.setData(field, event.target.value)}
            />
            <InputError message={errors[field]} />
        </label>
    );

    const select = (
        field:
            | 'department_id'
            | 'position_id'
            | 'user_id'
            | 'employment_type'
            | 'status',
        label: string,
        choices: [string, string][],
        optional = false,
    ) => (
        <label className="grid gap-1">
            {t(label)}
            <select
                required={!optional}
                className={selectStyle}
                value={form.data[field]}
                onChange={(event) =>
                    field === 'department_id'
                        ? form.setData({
                              ...form.data,
                              department_id: event.target.value,
                              position_id: '',
                          })
                        : form.setData(field, event.target.value)
                }
            >
                {field !== 'employment_type' && field !== 'status' && (
                    <option value="">—</option>
                )}
                {choices.map(([value, text]) => (
                    <option key={value} value={value}>
                        {text}
                    </option>
                ))}
            </select>
            <InputError message={errors[field]} />
        </label>
    );

    return (
        <section dir={direction} className="module-index">
            <Head title={t('Employees')} />
            <Heading title={t('Employees')} description={clinic?.name} />
            {clinic === null && (
                <label className="grid max-w-sm gap-1">
                    {t('Open a clinic to add or change employees')}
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
                {(
                    [
                        ['status', 'Status', statusLabels],
                        ['type', 'Employment type', typeLabels],
                    ] as const
                ).map(([name, label, labels]) => (
                    <label key={name} className="grid gap-1">
                        {t(label)}
                        <select
                            className={selectStyle}
                            value={query[name] ?? ''}
                            onChange={(event) =>
                                setQuery({
                                    ...query,
                                    [name]: event.target.value,
                                })
                            }
                        >
                            <option value="">{t('All')}</option>
                            {Object.entries(labels).map(([value, text]) => (
                                <option key={value} value={value}>
                                    {t(text)}
                                </option>
                            ))}
                        </select>
                    </label>
                ))}
                {clinic !== null && (
                    <label className="grid gap-1">
                        {t('Department')}
                        <select
                            className={selectStyle}
                            value={query.department ?? ''}
                            onChange={(event) =>
                                setQuery({
                                    ...query,
                                    department: event.target.value,
                                })
                            }
                        >
                            <option value="">{t('All')}</option>
                            {departments.map((row) => (
                                <option key={row.id} value={row.id}>
                                    {row.name}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="employee_no">
                            {t('Employee number')}
                        </option>
                        <option value="last_name">{t('Last name')}</option>
                        <option value="hire_date">{t('Hire date')}</option>
                        <option value="status">{t('Status')}</option>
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
                    id="employee-editor"
                    className="grid max-w-3xl gap-3 rounded-md border p-4 md:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        if (editing) {
                            // The number is fixed once hired, so it is not sent again.
                            form.transform(({ employee_no, ...data }) => {
                                void employee_no;
                                return {
                                    ...data,
                                    user_id: data.user_id || null,
                                };
                            });
                            form.put(`${url}/${editing.id}`, options);
                        } else {
                            form.transform((data) => ({
                                ...data,
                                user_id: data.user_id || null,
                            }));
                            form.post(url, options);
                        }
                    }}
                >
                    <h2 className="font-medium md:col-span-2">
                        {t(editing ? 'Edit employee' : 'Add employee')}
                    </h2>
                    {textField('employee_no', 'Employee number')}
                    {textField('hire_date', 'Hire date')}
                    {textField('first_name', 'First name')}
                    {textField('last_name', 'Last name')}
                    {select(
                        'department_id',
                        'Department',
                        departmentChoices.map((row) => [
                            String(row.id),
                            row.name,
                        ]),
                    )}
                    {select(
                        'position_id',
                        'Position',
                        positionChoices.map((row) => [
                            String(row.id),
                            row.title,
                        ]),
                    )}
                    {select(
                        'employment_type',
                        'Employment type',
                        Object.entries(typeLabels).map(([value, text]) => [
                            value,
                            t(text),
                        ]),
                    )}
                    {select(
                        'status',
                        'Status',
                        Object.entries(statusLabels)
                            .filter(
                                ([value]) => editing || value !== 'terminated',
                            )
                            .map(([value, text]) => [value, t(text)]),
                    )}
                    {select(
                        'user_id',
                        'Linked user account',
                        users.map((row) => [
                            String(row.id),
                            `${row.name} (${row.username})`,
                        ]),
                        true,
                    )}
                    <div className="flex gap-2 md:col-span-2">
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
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                'Employee number',
                                'Name',
                                'Department',
                                'Position',
                                'Employment type',
                                'Status',
                                'Hire date',
                                ...(clinic === null ? ['Clinic'] : []),
                                'Actions',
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
                        {employees.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi dir="ltr">{row.employee_no}</bdi>
                                </th>
                                <td className="p-3">
                                    <bdi>
                                        {row.first_name} {row.last_name}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.department_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.position_title}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(typeLabels[row.employment_type])}
                                </td>
                                <td className="p-3">
                                    {t(statusLabels[row.status])}
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.hire_date.slice(0, 10)}
                                    </bdi>
                                </td>
                                {clinic === null && (
                                    <td className="p-3">
                                        <Link
                                            className="underline underline-offset-2"
                                            href={clinicUrl(row.clinic_id)}
                                        >
                                            <bdi>{row.clinic_name}</bdi>
                                        </Link>
                                    </td>
                                )}
                                <td className="p-3">
                                    <div className="flex flex-wrap gap-2">
                                        {canViewAssignments && (
                                            <Link
                                                className="underline underline-offset-2"
                                                href={`${clinicUrl(row.clinic_id)}/${row.id}/assignments`}
                                            >
                                                {t('Branch assignments')}
                                            </Link>
                                        )}
                                        {canViewDocuments && (
                                            <Link
                                                className="underline underline-offset-2"
                                                href={`${clinicUrl(row.clinic_id)}/${row.id}/documents`}
                                            >
                                                {t('Documents')}
                                            </Link>
                                        )}
                                        {canManage &&
                                            row.status !== 'terminated' && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <a
                                                        href="#employee-editor"
                                                        onClick={() =>
                                                            edit(row)
                                                        }
                                                    >
                                                        {t('Edit')}
                                                    </a>
                                                </Button>
                                            )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {employees.data.length === 0 && (
                            <tr>
                                <td colSpan={9} className="p-3">
                                    {t('No employees found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {employees.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {employees.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={employees.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {employees.current_page} / {employees.last_page}
                    </bdi>
                    {employees.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={employees.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
