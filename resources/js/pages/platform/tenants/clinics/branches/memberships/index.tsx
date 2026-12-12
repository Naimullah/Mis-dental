import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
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

type Membership = {
    id: number;
    user_name: string;
    username: string;
    user_is_active: boolean;
    starts_at: string;
    ends_at: string | null;
    status: 'active' | 'suspended' | 'revoked';
    is_primary: boolean;
    created_at: string | null;
};
type Filters = {
    q: string;
    status: string;
    period: string;
    primary: string;
    sort: string;
    dir: string;
    per_page: number;
};
type UserOption = { id: number; name: string; username: string };

const selectClass = 'h-9 rounded-md border bg-background px-2';
const sortable = [
    ['user_name', 'User'],
    ['starts_at', 'Starts at'],
    ['ends_at', 'Ends at'],
    ['status', 'Status'],
    ['created_at', 'Created at'],
] as const;

export default function BranchMembershipsIndex({
    clinic,
    branch,
    branchMembershipsUrl: url,
    memberships,
    filters,
    statuses,
    users,
    canManage,
    isOpen,
    canViewRoles = false,
}: {
    clinic: { id: number; name: string };
    branch: { id: number; name: string; time_zone: string | null };
    branchMembershipsUrl: string;
    memberships: Paginated<Membership>;
    filters: Filters;
    statuses: { value: string; label: string }[];
    users: UserOption[];
    canManage: boolean;
    isOpen: boolean;
    canViewRoles?: boolean;
}) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Membership | 'new' | null>(null);
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const zone = branch.time_zone ?? 'UTC';
    const statusLabel = (value: string) =>
        statuses.find((status) => status.value === value)?.label ?? value;

    function sortBy(column: string) {
        router.get(url, {
            ...filters,
            sort: column,
            dir:
                filters.sort === column && filters.dir === 'asc'
                    ? 'desc'
                    : 'asc',
        });
    }

    function changeStatus(row: Membership, status: Membership['status']) {
        if (
            status === 'revoked' &&
            !window.confirm(
                t('Revoking is permanent. Revoke this membership?'),
            )
        ) {
            return;
        }
        router.patch(
            `${url}/${row.id}/status`,
            { status },
            { preserveScroll: true },
        );
    }

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Branch memberships')} />
            <Link
                className="underline underline-offset-2"
                href={`/platform/tenants/clinics/${clinic.id}/branches`}
            >
                {t('Back to branches')}
            </Link>
            <div className="flex flex-wrap justify-between gap-3">
                <Heading
                    title={t('Branch memberships')}
                    description={`${clinic.name} / ${branch.name}`}
                />
                {canManage && isOpen && (
                    <Button onClick={() => setEditing('new')}>
                        {t('Add membership')}
                    </Button>
                )}
            </div>
            <p className="text-sm text-muted-foreground">
                {t('Times are in the branch time zone: :zone.', { zone })}
            </p>
            <InputError message={errors.status} />
            {/* A refused reactivation reports the account, not the status. */}
            {editing === null && (
                <InputError role="alert" message={errors.user_id} />
            )}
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
                    {t('Search by name, username or email')}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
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
                    {t('Period')}
                    <select
                        name="period"
                        defaultValue={filters.period}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        <option value="current">{t('Current')}</option>
                        <option value="upcoming">{t('Upcoming')}</option>
                        <option value="ended">{t('Ended')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Primary branch')}
                    <select
                        name="primary"
                        defaultValue={filters.primary}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        <option value="yes">{t('Yes')}</option>
                        <option value="no">{t('No')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Rows per page')}
                    <select
                        name="per_page"
                        defaultValue={filters.per_page}
                        className={selectClass}
                    >
                        {[10, 20, 50, 100].map((size) => (
                            <option key={size} value={size}>
                                {size}
                            </option>
                        ))}
                    </select>
                </label>
                <input type="hidden" name="sort" value={filters.sort} />
                <input type="hidden" name="dir" value={filters.dir} />
                <Button type="submit">{t('Apply filters')}</Button>
            </form>
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {sortable.map(([column, label]) => (
                                <th
                                    scope="col"
                                    key={column}
                                    className="p-3 text-start"
                                    aria-sort={
                                        filters.sort === column
                                            ? filters.dir === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : 'none'
                                    }
                                >
                                    <button
                                        type="button"
                                        className="font-medium underline-offset-2 hover:underline"
                                        onClick={() => sortBy(column)}
                                    >
                                        {t(label)}
                                    </button>
                                </th>
                            ))}
                            <th scope="col" className="p-3 text-start">
                                {t('Primary branch')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Actions')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {memberships.data.map((row) => (
                            <tr key={row.id} className="border-t">
                                <td className="p-3">
                                    <bdi>{row.user_name}</bdi>{' '}
                                    <bdi
                                        dir="ltr"
                                        className="text-muted-foreground"
                                    >
                                        {row.username}
                                    </bdi>
                                    {!row.user_is_active && (
                                        <div className="text-destructive">
                                            {t('Account inactive')}
                                        </div>
                                    )}
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.starts_at.replace('T', ' ')}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.ends_at?.replace('T', ' ') ?? '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {statusLabel(row.status)}
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.created_at ?? '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {t(row.is_primary ? 'Yes' : 'No')}
                                </td>
                                <td className="p-3">
                                    {canViewRoles && (
                                        <Link
                                            className="mb-2 block underline underline-offset-2"
                                            href={`${url}/${row.id}/roles`}
                                        >
                                            {t('Branch roles')}
                                        </Link>
                                    )}
                                    {canManage && row.status !== 'revoked' && (
                                        <div className="flex flex-wrap gap-2">
                                            {isOpen && (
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
                                            {row.status === 'active' && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        changeStatus(
                                                            row,
                                                            'suspended',
                                                        )
                                                    }
                                                >
                                                    {t('Suspend')}
                                                </Button>
                                            )}
                                            {row.status === 'suspended' &&
                                                isOpen && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            changeStatus(
                                                                row,
                                                                'active',
                                                            )
                                                        }
                                                    >
                                                        {t('Reactivate')}
                                                    </Button>
                                                )}
                                            <Button
                                                variant="destructive"
                                                size="sm"
                                                onClick={() =>
                                                    changeStatus(row, 'revoked')
                                                }
                                            >
                                                {t('Revoke')}
                                            </Button>
                                        </div>
                                    )}
                                </td>
                            </tr>
                        ))}
                        {memberships.data.length === 0 && (
                            <tr>
                                <td className="p-3" colSpan={7}>
                                    {t('No branch memberships found.')}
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
                        page: memberships.current_page,
                        total: memberships.last_page,
                    })}
                </span>
                {memberships.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link href={memberships.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {memberships.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={memberships.next_page_url}>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
            {editing !== null && (
                <MembershipEditor
                    row={editing === 'new' ? null : editing}
                    users={users}
                    url={url}
                    zone={zone}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function MembershipEditor({
    row,
    users,
    url,
    zone,
    close,
}: {
    row: Membership | null;
    users: UserOption[];
    url: string;
    zone: string;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        user_id: '',
        starts_at: '',
        ends_at: row?.ends_at ?? '',
        is_primary: row?.is_primary ?? false,
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent dir={direction}>
                <DialogTitle>
                    {t(row ? 'Edit membership' : 'Add membership')}
                </DialogTitle>
                <DialogDescription>
                    {t('Times are in the branch time zone: :zone.', { zone })}
                </DialogDescription>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (form.processing) return;
                        // Editing sends only the fields that may change.
                        form.transform((data) =>
                            row
                                ? {
                                      ends_at: data.ends_at,
                                      is_primary: data.is_primary,
                                  }
                                : data,
                        );
                        const options = {
                            preserveScroll: true,
                            onSuccess: close,
                        };
                        if (row) form.put(`${url}/${row.id}`, options);
                        else form.post(url, options);
                    }}
                >
                    {row === null && (
                        <>
                            <div>
                                <label className="grid gap-1">
                                    {t('User')}
                                    <select
                                        required
                                        className={selectClass}
                                        value={form.data.user_id}
                                        onChange={(event) =>
                                            form.setData(
                                                'user_id',
                                                event.currentTarget.value,
                                            )
                                        }
                                    >
                                        <option value="">—</option>
                                        {users.map((user) => (
                                            <option
                                                key={user.id}
                                                value={user.id}
                                            >
                                                {`${user.name} (${user.username})`}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <InputError message={errors.user_id} />
                            </div>
                            <div>
                                <label className="grid gap-1">
                                    {t('Starts at')}
                                    <Input
                                        required
                                        type="datetime-local"
                                        dir="ltr"
                                        value={form.data.starts_at}
                                        onChange={(event) =>
                                            form.setData(
                                                'starts_at',
                                                event.currentTarget.value,
                                            )
                                        }
                                    />
                                </label>
                                <InputError message={errors.starts_at} />
                            </div>
                        </>
                    )}
                    <div>
                        <label className="grid gap-1">
                            {`${t('Ends at')} (${t('Optional')})`}
                            <Input
                                type="datetime-local"
                                dir="ltr"
                                value={form.data.ends_at}
                                onChange={(event) =>
                                    form.setData(
                                        'ends_at',
                                        event.currentTarget.value,
                                    )
                                }
                            />
                        </label>
                        <InputError message={errors.ends_at} />
                        {row !== null && (
                            <InputError message={errors.starts_at} />
                        )}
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
                        {t('Primary branch')}
                    </label>
                    <InputError message={errors.is_primary} />
                    <InputError message={errors.status} />
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
