import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

type Assignment = {
    id: number;
    name: string;
    code: string;
    assigned_by_name: string;
    assigned_at: string;
};
type Filters = { q: string; sort: string; dir: string; per_page: number };

const selectClass = 'h-9 rounded-md border bg-background px-2';
const sortable = [
    ['name', 'Name'],
    ['code', 'Code'],
    ['assigned_at', 'Assigned at'],
] as const;

export default function BranchRolesIndex({
    clinic,
    branch,
    member,
    membershipsUrl,
    rolesUrl: url,
    assignments,
    filters,
    options,
    canManage,
    isOpen,
    isRevoked,
}: {
    clinic: { id: number; name: string };
    branch: { id: number; name: string; time_zone: string | null };
    member: { name: string; username: string; status: string };
    membershipsUrl: string;
    rolesUrl: string;
    assignments: Paginated<Assignment>;
    filters: Filters;
    options: { id: number; name: string; code: string }[];
    canManage: boolean;
    isOpen: boolean;
    isRevoked: boolean;
}) {
    const { t, direction } = useTrans();
    const [roleId, setRoleId] = useState('');
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Branch roles')} />
            <Link
                className="underline underline-offset-2"
                href={membershipsUrl}
            >
                {t('Back to memberships')}
            </Link>
            <Heading
                title={t('Branch roles')}
                description={`${clinic.name} / ${branch.name} / ${member.name} (${member.username}) / ${member.status}`}
            />
            <p className="text-sm text-muted-foreground">
                {t(
                    isRevoked
                        ? 'This membership is revoked, so its roles are history.'
                        : 'Roles apply only while the membership is in effect.',
                )}
            </p>
            {canManage && isOpen && options.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    {t('No clinic roles are available to assign.')}
                </p>
            )}
            {canManage && isOpen && options.length > 0 && (
                <form
                    className="flex flex-wrap items-end gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        router.post(
                            url,
                            { role_id: roleId },
                            {
                                preserveScroll: true,
                                onSuccess: () => setRoleId(''),
                            },
                        );
                    }}
                >
                    <label className="grid gap-1">
                        {t('Role')}
                        <select
                            required
                            className={selectClass}
                            value={roleId}
                            onChange={(event) =>
                                setRoleId(event.currentTarget.value)
                            }
                        >
                            <option value="">—</option>
                            {options.map((role) => (
                                <option key={role.id} value={role.id}>
                                    {`${role.name} (${role.code})`}
                                </option>
                            ))}
                        </select>
                    </label>
                    <Button type="submit">{t('Assign role')}</Button>
                </form>
            )}
            <InputError message={errors.role_id} />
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
                    {t('Search by role name or code')}
                    <Input
                        name="q"
                        type="search"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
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
                {filters.q && (
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() =>
                            router.get(url, {
                                q: '',
                                sort: 'name',
                                dir: 'asc',
                                per_page: filters.per_page,
                            })
                        }
                    >
                        {t('Clear filters')}
                    </Button>
                )}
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
                                        onClick={() =>
                                            router.get(url, {
                                                ...filters,
                                                sort: column,
                                                dir:
                                                    filters.sort === column &&
                                                    filters.dir === 'asc'
                                                        ? 'desc'
                                                        : 'asc',
                                            })
                                        }
                                    >
                                        {t(label)}
                                    </button>
                                </th>
                            ))}
                            <th scope="col" className="p-3 text-start">
                                {t('Assigned by')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Actions')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {assignments.data.map((row) => (
                            <tr key={row.id} className="border-t">
                                <td className="p-3">
                                    <bdi>{row.name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.code}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.assigned_at}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.assigned_by_name}</bdi>
                                </td>
                                <td className="p-3">
                                    {canManage && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        t('Remove this role?'),
                                                    )
                                                ) {
                                                    router.delete(
                                                        `${url}/${row.id}`,
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }
                                            }}
                                        >
                                            {t('Remove')}
                                        </Button>
                                    )}
                                </td>
                            </tr>
                        ))}
                        {assignments.data.length === 0 && (
                            <tr>
                                <td className="p-3" colSpan={5}>
                                    {t('No roles assigned.')}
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
                        page: assignments.current_page,
                        total: assignments.last_page,
                    })}
                </span>
                {assignments.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link href={assignments.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {assignments.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={assignments.next_page_url}>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
        </div>
    );
}
