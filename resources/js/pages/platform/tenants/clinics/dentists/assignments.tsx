import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const statusLabels = {
    active: 'Active',
    ended: 'Ended',
    cancelled: 'Cancelled',
} as const;

type Assignment = {
    id: number;
    clinic_id: number;
    dentist_id: number;
    starts_on: string;
    ends_on: string | null;
    status: keyof typeof statusLabels;
    first_name: string;
    last_name: string;
    professional_registration_no: string;
    clinic_name: string;
    branch_name: string;
};
type Filters = {
    q: string | null;
    status: string | null;
    branch: string | number | null;
    sort: string;
    direction: string;
};
const day = (value: string | null) => value?.slice(0, 10) ?? '';

export default function DentistAssignments({
    clinic,
    dentist,
    dentistsUrl,
    assignmentsUrl: url,
    filters,
    assignments,
    branches,
    canManage,
}: {
    clinic: { id: number; name: string } | null;
    dentist: {
        id: number;
        professional_registration_no: string;
        first_name: string;
        last_name: string;
    } | null;
    dentistsUrl?: string;
    assignmentsUrl: string;
    filters: Filters;
    assignments: {
        data: Assignment[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    branches: { id: number; name: string; closed: boolean }[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [changing, setChanging] = useState<{
        id: number;
        action: 'change' | 'end';
    } | null>(null);
    const [date, setDate] = useState('');
    const form = useForm({ branch_id: '', starts_on: '', ends_on: '' });
    const errors: Record<string, string | undefined> = form.errors;
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;

    function open(row: Assignment, action: 'change' | 'end') {
        setDate(day(row.ends_on));
        setChanging({ id: row.id, action });
    }

    function submitDate(row: Assignment) {
        const options = {
            preserveScroll: true,
            onSuccess: () => setChanging(null),
        };
        form.clearErrors();
        if (changing?.action === 'end')
            router.patch(`${url}/${row.id}/end`, { ends_on: date }, options);
        else router.put(`${url}/${row.id}`, { ends_on: date || null }, options);
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Dentist assignments')} />
            {dentistsUrl && (
                <Link
                    className="underline underline-offset-2"
                    href={dentistsUrl}
                >
                    {t('Back to dentists')}
                </Link>
            )}
            <Heading
                title={t('Dentist assignments')}
                description={
                    dentist
                        ? `${clinic?.name} / ${dentist.first_name} ${dentist.last_name} (${dentist.professional_registration_no})`
                        : undefined
                }
            />
            <p className="text-sm text-muted-foreground">
                {t(
                    'A dentist can be assigned only where the employee already has an active branch assignment.',
                )}
            </p>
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
                        value={query.status ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, status: event.target.value })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        {Object.entries(statusLabels).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                {branches.length > 0 && (
                    <label className="grid gap-1">
                        {t('Branch')}
                        <select
                            className={selectStyle}
                            value={query.branch ?? ''}
                            onChange={(event) =>
                                setQuery({
                                    ...query,
                                    branch: event.target.value,
                                })
                            }
                        >
                            <option value="">{t('All')}</option>
                            {branches.map((row) => (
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
                        <option value="starts_on">{t('Starts on')}</option>
                        <option value="ends_on">{t('Ends on')}</option>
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
                    className="grid max-w-3xl gap-3 rounded-md border p-4 md:grid-cols-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.transform((data) => ({
                            ...data,
                            ends_on: data.ends_on || null,
                        }));
                        form.post(url, {
                            preserveScroll: true,
                            onSuccess: () => form.reset(),
                        });
                    }}
                >
                    <h2 className="font-medium md:col-span-3">
                        {t('Add assignment')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Branch')}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.branch_id}
                            onChange={(event) =>
                                form.setData('branch_id', event.target.value)
                            }
                        >
                            <option value="">—</option>
                            {branches
                                .filter((row) => !row.closed)
                                .map((row) => (
                                    <option key={row.id} value={row.id}>
                                        {row.name}
                                    </option>
                                ))}
                        </select>
                        <InputError message={errors.branch_id} />
                    </label>
                    {(
                        [
                            ['starts_on', 'Starts on'],
                            ['ends_on', 'Ends on'],
                        ] as const
                    ).map(([field, label]) => (
                        <label key={field} className="grid gap-1">
                            {t(label)}
                            <Input
                                type="date"
                                dir="ltr"
                                required={field === 'starts_on'}
                                value={form.data[field]}
                                onChange={(event) =>
                                    form.setData(field, event.target.value)
                                }
                            />
                            <InputError message={errors[field]} />
                        </label>
                    ))}
                    <Button disabled={form.processing}>{t('Save')}</Button>
                </form>
            )}
            {!form.hasErrors && (
                <InputError
                    message={
                        pageErrors.ends_on ??
                        pageErrors.starts_on ??
                        pageErrors.status ??
                        pageErrors.branch_id
                    }
                />
            )}
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                ...(dentist === null ? ['Clinic', 'Name'] : []),
                                'Branch',
                                'Starts on',
                                'Ends on',
                                'Status',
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
                        {assignments.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                {dentist === null && (
                                    <>
                                        <td className="p-3">
                                            <bdi>{row.clinic_name}</bdi>
                                        </td>
                                        <td className="p-3">
                                            <Link
                                                className="underline underline-offset-2"
                                                href={`/platform/tenants/clinics/${row.clinic_id}/dentists/${row.dentist_id}/assignments`}
                                            >
                                                <bdi>
                                                    {row.first_name}{' '}
                                                    {row.last_name}
                                                </bdi>
                                            </Link>
                                        </td>
                                    </>
                                )}
                                <td className="p-3">
                                    <bdi>{row.branch_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{day(row.starts_on)}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {day(row.ends_on) || '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {t(statusLabels[row.status])}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        {row.status === 'active' &&
                                            (changing?.id === row.id ? (
                                                <form
                                                    className="flex gap-2"
                                                    onSubmit={(event) => {
                                                        event.preventDefault();
                                                        submitDate(row);
                                                    }}
                                                >
                                                    <Input
                                                        required={
                                                            changing.action ===
                                                            'end'
                                                        }
                                                        type="date"
                                                        dir="ltr"
                                                        aria-label={t(
                                                            'End date',
                                                        )}
                                                        value={date}
                                                        onChange={(event) =>
                                                            setDate(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                    />
                                                    <Button size="sm">
                                                        {t('Save')}
                                                    </Button>
                                                </form>
                                            ) : (
                                                <div className="flex flex-wrap gap-2">
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            open(row, 'change')
                                                        }
                                                    >
                                                        {t('Change end date')}
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            open(row, 'end')
                                                        }
                                                    >
                                                        {t('End assignment')}
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => {
                                                            if (
                                                                window.confirm(
                                                                    t(
                                                                        'Cancel this assignment as entered by mistake?',
                                                                    ),
                                                                )
                                                            ) {
                                                                form.clearErrors();
                                                                router.patch(
                                                                    `${url}/${row.id}/cancel`,
                                                                    {},
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        {t('Cancel assignment')}
                                                    </Button>
                                                </div>
                                            ))}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {assignments.data.length === 0 && (
                            <tr>
                                <td colSpan={7} className="p-3">
                                    {t('No assignments found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {assignments.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {assignments.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={assignments.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {assignments.current_page} / {assignments.last_page}
                    </bdi>
                    {assignments.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={assignments.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
