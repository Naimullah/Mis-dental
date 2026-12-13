import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const url = '/platform/security/role-permissions';
const selectClass = 'h-9 rounded-md border bg-background px-2 text-sm';
type Operation = 'assign' | 'revoke';
type Role = { id: number; name: string; code: string; is_system: boolean };
type Permission = {
    id: number;
    code: string;
    sensitivity: string;
    assignment_role: number | null;
};
type Change = {
    id: number;
    code: string;
    operation: Operation;
    status: string;
    expires_at: string;
};
type Review = Omit<Change, 'code'> & {
    before: boolean;
    after: boolean;
    role_id: number;
    role_name: string;
    role_code: string;
    permission_id: number;
    permission_code: string;
    sensitivity: string;
    reason: string;
    requested_by: number;
    approved_by: number | null;
    consumed_at: string | null;
    current: boolean;
    expected: boolean;
    additions: string[];
    removals: string[];
    expired: boolean;
};
type Audit = {
    id: number;
    change_request_id: number;
    performed_by: number;
    operation: Operation;
    was_assigned: boolean | number;
    is_assigned: boolean | number;
    created_at: string;
    code: string;
};
type Filters = {
    role_id?: string | number;
    q?: string;
    assigned?: string;
    sensitivity?: string;
    history_q?: string;
    history_status?: string;
};

export default function RolePermissions({
    roles,
    role,
    permissions,
    filters,
    requests,
    review,
    audit,
    history,
}: {
    roles: Role[];
    role: Role | null;
    permissions: Paginated<Permission>;
    filters: Filters;
    requests: Change[];
    review: Review | null;
    audit: Audit[];
    history: Paginated<Change & { expired: boolean }>;
}) {
    const { t } = useTrans();
    const [target, setTarget] = useState<Permission | null>(null);
    const filter = useForm({
        q: filters.q ?? '',
        assigned: filters.assigned ?? '',
        sensitivity: filters.sensitivity ?? '',
    });
    const change = useForm({
        role_id: role?.id ?? 0,
        permission_id: 0,
        operation: 'assign' as Operation,
        reason: '',
    });
    const approval = useForm({ password: '' });
    const execution = useForm({ operation: 'assign' as Operation });
    const busy =
        filter.processing ||
        change.processing ||
        approval.processing ||
        execution.processing;
    const state = (assigned: boolean | number) =>
        assigned ? t('Assigned') : t('Available');
    const operation = (value: Operation) =>
        value === 'assign' ? t('Assign') : t('Revoke');
    const reviewLink = (id: number) =>
        `${url}?role_id=${role?.id}&change=${id}`;
    const canChange = role !== null && !role.is_system;
    const canReviewChange = canChange && review?.role_id === role.id;

    return (
        <div className="space-y-5 p-4">
            <Head title={t('Role permissions')} />
            <Heading title={t('Role permissions')} />
            <label className="grid w-fit gap-1 text-sm">
                {t('Role')}
                <select
                    className={selectClass}
                    value={role?.id ?? ''}
                    onChange={(event) =>
                        router.get(url, { role_id: event.target.value })
                    }
                    disabled={busy}
                >
                    {roles.length === 0 && (
                        <option value="">{t('No roles found.')}</option>
                    )}
                    {roles.map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.name} ({item.code})
                            {item.is_system ? ` · ${t('System')}` : ''}
                        </option>
                    ))}
                </select>
            </label>
            {role?.is_system && (
                <p className="text-sm text-muted-foreground">
                    {t('Protected system role')}
                </p>
            )}
            {role && (
                <>
                    <form
                        className="flex flex-wrap items-end gap-2"
                        onSubmit={(event) => {
                            event.preventDefault();
                            filter.transform((data) => ({
                                ...data,
                                role_id: role.id,
                            }));
                            filter.get(url, { preserveScroll: true });
                        }}
                    >
                        <label className="grid gap-1 text-sm">
                            {t('Permission code')}
                            <Input
                                type="search"
                                maxLength={100}
                                value={filter.data.q}
                                onChange={(event) =>
                                    filter.setData('q', event.target.value)
                                }
                            />
                        </label>
                        <label className="grid gap-1 text-sm">
                            {t('Status')}
                            <select
                                className={selectClass}
                                value={filter.data.assigned}
                                onChange={(event) =>
                                    filter.setData(
                                        'assigned',
                                        event.target.value,
                                    )
                                }
                            >
                                <option value="">{t('All')}</option>
                                <option value="yes">{t('Assigned')}</option>
                                <option value="no">{t('Available')}</option>
                            </select>
                        </label>
                        <label className="grid gap-1 text-sm">
                            {t('Sensitivity')}
                            <select
                                className={selectClass}
                                value={filter.data.sensitivity}
                                onChange={(event) =>
                                    filter.setData(
                                        'sensitivity',
                                        event.target.value,
                                    )
                                }
                            >
                                <option value="">{t('All')}</option>
                                {['low', 'medium', 'high', 'critical'].map(
                                    (value) => (
                                        <option key={value} value={value}>
                                            {t(value)}
                                        </option>
                                    ),
                                )}
                            </select>
                        </label>
                        <Button disabled={busy}>{t('Apply filters')}</Button>
                    </form>
                    {Object.entries(filter.errors).map(([key, error]) => (
                        <InputError key={key} message={error} />
                    ))}
                    <div className="overflow-x-auto rounded-md border">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50">
                                <tr>
                                    {[
                                        'Permission code',
                                        'Sensitivity',
                                        'Status',
                                        'Actions',
                                    ].map((title) => (
                                        <th
                                            key={title}
                                            scope="col"
                                            className="p-2 text-start"
                                        >
                                            {t(title)}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {permissions.data.map((item) => (
                                    <tr key={item.id} className="border-t">
                                        <td className="p-2 font-mono">
                                            <bdi>{item.code}</bdi>
                                        </td>
                                        <td className="p-2">
                                            {t(item.sensitivity)}
                                        </td>
                                        <td className="p-2">
                                            <Badge variant="outline">
                                                {state(
                                                    item.assignment_role !==
                                                        null,
                                                )}
                                            </Badge>
                                        </td>
                                        <td className="p-2">
                                            {canChange && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={busy}
                                                    onClick={() => {
                                                        change.clearErrors();
                                                        change.setData({
                                                            role_id: role.id,
                                                            permission_id:
                                                                item.id,
                                                            operation:
                                                                item.assignment_role ===
                                                                null
                                                                    ? 'assign'
                                                                    : 'revoke',
                                                            reason: '',
                                                        });
                                                        setTarget(item);
                                                    }}
                                                >
                                                    {operation(
                                                        item.assignment_role ===
                                                            null
                                                            ? 'assign'
                                                            : 'revoke',
                                                    )}
                                                </Button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {permissions.data.length === 0 && (
                            <p className="p-3 text-sm text-muted-foreground">
                                {t('No permissions found.')}
                            </p>
                        )}
                    </div>
                    <nav
                        className="flex gap-3 text-sm"
                        aria-label={t('Pagination')}
                    >
                        {permissions.prev_page_url && (
                            <Link href={permissions.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        )}
                        {permissions.next_page_url && (
                            <Link href={permissions.next_page_url}>
                                {t('Next')}
                            </Link>
                        )}
                    </nav>
                </>
            )}
            {target && canChange && (
                <form
                    className="space-y-2 rounded-md border p-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        change.post(url, {
                            preserveScroll: true,
                            onSuccess: () => {
                                setTarget(null);
                                change.reset();
                            },
                        });
                    }}
                >
                    <h2 className="font-medium">
                        {operation(change.data.operation)}{' '}
                        <bdi>{target.code}</bdi>
                    </h2>
                    <label className="grid gap-1 text-sm">
                        {t('Reason')}
                        <textarea
                            className="rounded-md border bg-background p-2"
                            required
                            minLength={10}
                            maxLength={1000}
                            value={change.data.reason}
                            onChange={(event) =>
                                change.setData('reason', event.target.value)
                            }
                        />
                    </label>
                    {Object.entries(change.errors).map(([key, error]) => (
                        <InputError key={key} message={error} />
                    ))}
                    <div className="flex gap-2">
                        <Button disabled={busy}>{t('Request change')}</Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => setTarget(null)}
                        >
                            {t('Cancel')}
                        </Button>
                    </div>
                </form>
            )}
            {role && (
                <section className="space-y-2">
                    <h2 className="font-medium">{t('Change requests')}</h2>
                    {requests.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('No pending or approved requests.')}
                        </p>
                    )}
                    {requests.map((request) => (
                        <Link
                            className="block rounded-md border p-2 text-sm hover:bg-muted/50"
                            key={request.id}
                            href={reviewLink(request.id)}
                            preserveScroll
                        >
                            #{request.id} · {operation(request.operation)}{' '}
                            <bdi>{request.code}</bdi> · {t(request.status)} ·{' '}
                            {t('Expires')} <bdi>{request.expires_at}</bdi>
                        </Link>
                    ))}
                </section>
            )}
            {review && (
                <section className="space-y-3 rounded-md border p-3">
                    <h2 className="font-medium">
                        {t('Review change')} #{review.id}
                    </h2>
                    <p>
                        <bdi>
                            {review.role_name} ({review.role_code}, #
                            {review.role_id})
                        </bdi>{' '}
                        · {operation(review.operation)}{' '}
                        <bdi>
                            {review.permission_code} (#{review.permission_id})
                        </bdi>{' '}
                        · {t(review.sensitivity)}
                    </p>
                    <dl className="grid gap-1 text-sm sm:grid-cols-2">
                        <div>
                            <dt>{t('Before')}</dt>
                            <dd>{state(review.before)}</dd>
                        </div>
                        <div>
                            <dt>{t('After')}</dt>
                            <dd>{state(review.after)}</dd>
                        </div>
                        <div>
                            <dt>{t('Additions')}</dt>
                            <dd>{review.additions.join(', ') || '—'}</dd>
                        </div>
                        <div>
                            <dt>{t('Removals')}</dt>
                            <dd>{review.removals.join(', ') || '—'}</dd>
                        </div>
                        <div>
                            <dt>{t('Requested by')}</dt>
                            <dd>{review.requested_by}</dd>
                        </div>
                        <div>
                            <dt>{t('Approved by')}</dt>
                            <dd>{review.approved_by ?? '—'}</dd>
                        </div>
                        <div>
                            <dt>{t('Status')}</dt>
                            <dd>
                                {t(
                                    review.expired && !review.consumed_at
                                        ? 'Expired'
                                        : review.status,
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt>{t('Expires')}</dt>
                            <dd>
                                <bdi>{review.expires_at}</bdi>
                            </dd>
                        </div>
                        <div>
                            <dt>{t('Consumed at')}</dt>
                            <dd>
                                <bdi>{review.consumed_at ?? '—'}</bdi>
                            </dd>
                        </div>
                        <div className="sm:col-span-2">
                            <dt>{t('Reason')}</dt>
                            <dd className="break-words">{review.reason}</dd>
                        </div>
                    </dl>
                    {canReviewChange &&
                        !review.expired &&
                        review.current !== review.expected &&
                        review.status === 'pending' && (
                            <form
                                className="space-y-2"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    approval.post(
                                        `${url}/${review.id}/approve`,
                                        {
                                            preserveScroll: true,
                                            onFinish: () =>
                                                approval.reset('password'),
                                        },
                                    );
                                }}
                            >
                                <label className="grid max-w-sm gap-1 text-sm">
                                    {t('Current password')}
                                    <Input
                                        type="password"
                                        autoComplete="current-password"
                                        required
                                        value={approval.data.password}
                                        onChange={(event) =>
                                            approval.setData(
                                                'password',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </label>
                                {Object.entries(approval.errors).map(
                                    ([key, error]) => (
                                        <InputError key={key} message={error} />
                                    ),
                                )}
                                <Button disabled={busy}>
                                    {t('Approve change')}
                                </Button>
                            </form>
                        )}
                    {canReviewChange &&
                        !review.expired &&
                        review.current !== review.expected &&
                        review.status === 'approved' && (
                            <form
                                className="space-y-2"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    execution.transform(() => ({
                                        operation: review.operation,
                                    }));
                                    execution.post(
                                        `${url}/${review.id}/execute`,
                                        {
                                            preserveScroll: true,
                                        },
                                    );
                                }}
                            >
                                {Object.entries(execution.errors).map(
                                    ([key, error]) => (
                                        <InputError key={key} message={error} />
                                    ),
                                )}
                                <Button disabled={busy}>
                                    {t('Execute approved change')}
                                </Button>
                            </form>
                        )}
                </section>
            )}
            {role && (
                <section className="space-y-2">
                    <h2 className="font-medium">{t('Change history')}</h2>
                    <form
                        action={url}
                        method="get"
                        className="flex flex-wrap items-end gap-2"
                    >
                        <input type="hidden" name="role_id" value={role.id} />
                        <label className="grid gap-1">
                            {t('Permission code')}
                            <Input
                                name="history_q"
                                defaultValue={filters.history_q}
                                maxLength={100}
                                dir="ltr"
                            />
                        </label>
                        <label className="grid gap-1">
                            {t('Status')}
                            <select
                                className={selectClass}
                                name="history_status"
                                defaultValue={filters.history_status ?? ''}
                            >
                                <option value="">{t('All')}</option>
                                <option value="expired">{t('Expired')}</option>
                                <option value="consumed">
                                    {t('consumed')}
                                </option>
                            </select>
                        </label>
                        <Button type="submit">{t('Apply filters')}</Button>
                    </form>
                    {history.data.length === 0 && (
                        <p>{t('No change history found.')}</p>
                    )}
                    <ul className="space-y-2 text-sm">
                        {history.data.map((entry) => (
                            <li
                                className="rounded-md border p-2"
                                key={entry.id}
                            >
                                <Link
                                    className="underline"
                                    href={reviewLink(entry.id)}
                                    preserveScroll
                                >
                                    #{entry.id}
                                </Link>
                                {' · '}
                                {operation(entry.operation)}{' '}
                                <bdi>{entry.code}</bdi>
                                {' · '}
                                {t(entry.expired ? 'Expired' : entry.status)}
                            </li>
                        ))}
                    </ul>
                    <nav
                        className="flex gap-4"
                        aria-label={t('Change history')}
                    >
                        {history.prev_page_url && (
                            <Link href={history.prev_page_url} preserveScroll>
                                {t('Previous')}
                            </Link>
                        )}
                        {history.next_page_url && (
                            <Link href={history.next_page_url} preserveScroll>
                                {t('Next')}
                            </Link>
                        )}
                    </nav>
                </section>
            )}
            {role && (
                <section className="space-y-2">
                    <h2 className="font-medium">{t('Audit history')}</h2>
                    {audit.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('No audit records found.')}
                        </p>
                    )}
                    <ul className="space-y-2 text-sm">
                        {audit.map((entry) => (
                            <li
                                className="rounded-md border p-2"
                                key={entry.id}
                            >
                                <Link
                                    className="underline"
                                    href={reviewLink(entry.change_request_id)}
                                    preserveScroll
                                >
                                    #{entry.change_request_id}
                                </Link>
                                {' · '}
                                {operation(entry.operation)}{' '}
                                <bdi>{entry.code}</bdi>
                                {' · '}
                                {state(entry.was_assigned)} →{' '}
                                {state(entry.is_assigned)}
                                {' · '}
                                {t('Actor ID')} {entry.performed_by}
                                {' · '}
                                <bdi>{entry.created_at}</bdi>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </div>
    );
}
