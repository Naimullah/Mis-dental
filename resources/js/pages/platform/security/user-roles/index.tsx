import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const url = '/platform/security/user-roles';
const selectClass =
    'h-9 max-w-full rounded-md border bg-background px-2 text-sm';

type Assignment = {
    can_revoke: boolean;
    user_id: number;
    role_id: number;
    user_name: string;
    username: string;
    role_name: string;
    scope: 'platform';
    assigned_by_name: string | null;
    assigned_at: string;
    effective_permissions: string[];
};

type Sort = 'assigned_at' | 'user' | 'role';
type Filters = {
    role_id: string;
    q: string;
    sort: Sort;
    dir: 'asc' | 'desc';
    per_page: number;
};

const PER_PAGE = [10, 25, 50, 100];

export default function UserRoles({
    assignments,
    roleOptions,
    userOptions,
    canViewBranchRoles,
    filters,
}: {
    assignments: Paginated<Assignment>;
    roleOptions: { id: number; name: string; code: string }[];
    userOptions: { id: number; name: string; username: string }[];
    canViewBranchRoles?: boolean;
    filters: Filters;
}) {
    const { t, locale } = useTrans();
    const grant = useForm({ user_id: '', role_id: '' });
    const [revoking, setRevoking] = useState(false);
    const [revokeError, setRevokeError] = useState('');
    const date = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
    const filter = (changes: Partial<Filters>) =>
        router.get(
            url,
            { ...filters, ...changes },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    const [search, setSearch] = useState(filters.q);

    // Search as you type, like the other lists.
    useEffect(() => {
        if (search.trim() === filters.q) {
            return;
        }

        const timer = window.setTimeout(
            () => filter({ q: search.trim() }),
            300,
        );

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const sortable: Partial<Record<string, Sort>> = {
        User: 'user',
        Role: 'role',
        'Assigned at': 'assigned_at',
    };
    const SortIcon = ({ column }: { column: Sort }) => {
        const Icon =
            filters.sort !== column
                ? ArrowUpDown
                : filters.dir === 'asc'
                  ? ArrowUp
                  : ArrowDown;

        return <Icon className="size-3.5" aria-hidden />;
    };

    function revoke(assignment: Assignment) {
        if (!window.confirm(t('Revoke this role assignment?'))) {
            return;
        }

        setRevokeError('');
        setRevoking(true);
        router.delete(url, {
            data: { user_id: assignment.user_id, role_id: assignment.role_id },
            errorBag: 'revokeRole',
            preserveScroll: true,
            onError: (errors) =>
                setRevokeError(Object.values(errors).join(' ')),
            onFinish: () => setRevoking(false),
        });
    }

    return (
        <div className="module-index">
            <Head title={t('User roles')} />
            <Heading title={t('User roles')} />
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    grant.post(url, {
                        preserveScroll: true,
                        onSuccess: () => grant.reset(),
                    });
                }}
            >
                <label className="grid gap-1 text-sm">
                    {t('User')}
                    <select
                        className={selectClass}
                        required
                        value={grant.data.user_id}
                        onChange={(event) =>
                            grant.setData('user_id', event.target.value)
                        }
                    >
                        <option value="">{t('Choose a user')}</option>
                        {userOptions.map((user) => (
                            <option key={user.id} value={user.id}>
                                {user.name} ({user.username})
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1 text-sm">
                    {t('Role')}
                    <select
                        className={selectClass}
                        required
                        value={grant.data.role_id}
                        onChange={(event) =>
                            grant.setData('role_id', event.target.value)
                        }
                    >
                        <option value="">{t('Choose a role')}</option>
                        {roleOptions.map((role) => (
                            <option key={role.id} value={role.id}>
                                {role.name} ({role.code})
                            </option>
                        ))}
                    </select>
                </label>
                <Button disabled={grant.processing || revoking}>
                    {t('Assign role')}
                </Button>
            </form>
            <InputError
                message={grant.errors.user_id || grant.errors.role_id}
            />
            <div className="module-filters flex flex-wrap items-end gap-3">
                <label className="grid gap-1 text-sm">
                    {t('Search')}
                    <Input
                        type="search"
                        dir="auto"
                        value={search}
                        maxLength={100}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={t('Search by user or role')}
                        aria-label={t('Search by user or role')}
                        className="sm:w-64"
                    />
                </label>
                <label className="grid gap-1 text-sm">
                    {t('Filter by role')}
                    <select
                        className={selectClass}
                        value={filters.role_id}
                        onChange={(event) =>
                            filter({ role_id: event.target.value })
                        }
                    >
                        <option value="">{t('All roles')}</option>
                        {roleOptions.map((role) => (
                            <option key={role.id} value={role.id}>
                                {role.name} ({role.code})
                            </option>
                        ))}
                    </select>
                </label>
                {canViewBranchRoles && (
                    <Link className="text-sm underline" href="/platform/tenants/clinics">
                        {t('Clinics')} / {t('Branches')} / {t('Branch memberships')} / {t('Roles')}
                    </Link>
                )}
                {(filters.q ||
                    filters.role_id ||
                    filters.sort !== 'assigned_at') && (
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() =>
                            filter({
                                q: '',
                                role_id: '',
                                sort: 'assigned_at',
                                dir: 'desc',
                            })
                        }
                    >
                        {t('Clear filters')}
                    </Button>
                )}
            </div>
            <InputError message={revokeError} />
            <div className="overflow-x-auto">
                <table className="w-full text-start text-sm">
                    <thead className="border-b bg-muted/50">
                        <tr>
                            {[
                                'User',
                                'Role',
                                'Scope',
                                'Effective permissions',
                                'Assigned by',
                                'Assigned at',
                                'Actions',
                            ].map((heading) => {
                                const column = sortable[heading];

                                return (
                                    <th
                                        key={heading}
                                        scope="col"
                                        className="p-3 text-start font-medium"
                                        aria-sort={
                                            column && filters.sort === column
                                                ? filters.dir === 'asc'
                                                    ? 'ascending'
                                                    : 'descending'
                                                : undefined
                                        }
                                    >
                                        {column ? (
                                            <button
                                                type="button"
                                                className="inline-flex items-center gap-1 hover:text-foreground"
                                                title={t('Sort by :column', {
                                                    column: t(heading),
                                                })}
                                                onClick={() =>
                                                    filter({
                                                        sort: column,
                                                        dir:
                                                            filters.sort ===
                                                                column &&
                                                            filters.dir ===
                                                                'asc'
                                                                ? 'desc'
                                                                : 'asc',
                                                    })
                                                }
                                            >
                                                {t(heading)}
                                                <SortIcon column={column} />
                                            </button>
                                        ) : (
                                            t(heading)
                                        )}
                                    </th>
                                );
                            })}
                        </tr>
                    </thead>
                    <tbody>
                        {assignments.data.map((assignment) => (
                            <tr
                                key={`${assignment.user_id}-${assignment.role_id}`}
                                className="border-b last:border-b-0"
                            >
                                <td className="p-3">
                                    {assignment.user_name} (
                                    {assignment.username})
                                </td>
                                <td className="p-3">{assignment.role_name}</td>
                                <td className="p-3">{t('Platform')}</td>
                                <td className="p-3">
                                    {assignment.effective_permissions.length ===
                                    0
                                        ? t('None')
                                        : assignment.effective_permissions.join(
                                              ', ',
                                          )}
                                </td>
                                <td className="p-3">
                                    {assignment.assigned_by_name ??
                                        t('Deleted user')}
                                </td>
                                <td className="p-3">
                                    {date.format(
                                        new Date(assignment.assigned_at),
                                    )}
                                </td>
                                <td className="p-3">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={assignment.can_revoke === false || revoking || grant.processing}
                                        onClick={() => revoke(assignment)}
                                    >
                                        {t('Revoke')}
                                    </Button>
                                </td>
                            </tr>
                        ))}
                        {assignments.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={7}
                                    className="p-5 text-center text-muted-foreground"
                                >
                                    {t('No role assignments found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="module-pagination flex flex-wrap items-center gap-2 text-sm">
                <span className="text-muted-foreground" aria-live="polite">
                    {assignments.total > 0 &&
                        t('Showing :from–:to of :total', {
                            from: assignments.from ?? 0,
                            to: assignments.to ?? 0,
                            total: assignments.total,
                        })}
                </span>
                <select
                    className={selectClass}
                    aria-label={t('Rows per page')}
                    value={filters.per_page}
                    onChange={(event) =>
                        filter({ per_page: Number(event.target.value) })
                    }
                >
                    {PER_PAGE.map((size) => (
                        <option key={size} value={size}>
                            {size}
                        </option>
                    ))}
                </select>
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
            </div>
        </div>
    );
}
