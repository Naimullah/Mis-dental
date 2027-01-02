import { Head, Link, useForm } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const selectClass = 'h-9 rounded-md border bg-background px-2 text-sm';

export type AuditRow = {
    id: string;
    occurred_at: string;
    actor_id: number | null;
    action: string;
    entity_type: string;
    entity_id: string | null;
    clinic_id: number | null;
    branch_id: number | null;
    result: 'success' | 'failure';
    source: string;
    integrity_valid: boolean;
};

type Filters = {
    q: string;
    from: string;
    to: string;
    action: string;
    result: string;
    clinic_id: string;
    branch_id: string;
    sort: string;
    direction: string;
};

export type AuditLogProps = {
    logs: Paginated<AuditRow>;
    filters: Partial<Filters>;
    actions: string[];
};

/**
 * The read-only audit timeline. With `branches` it is one clinic's view; without, it is the
 * platform view, which also filters and shows the clinic.
 */
export default function AuditLogTimeline({
    logs,
    filters,
    actions,
    url,
    branches,
}: AuditLogProps & {
    url: string;
    branches?: { id: number; code: string; name: string }[];
}) {
    const { t, locale } = useTrans();
    const form = useForm<Filters>({
        q: filters.q ?? '',
        from: filters.from ?? '',
        to: filters.to ?? '',
        action: filters.action ?? '',
        result: filters.result ?? '',
        clinic_id: filters.clinic_id ?? '',
        branch_id: filters.branch_id ?? '',
        sort: filters.sort ?? 'occurred_at',
        direction: filters.direction ?? 'desc',
    });
    const date = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'medium',
        timeZone: 'UTC',
    });
    const columns = [
        'Date and time (UTC)',
        'Actor ID',
        'Action',
        'Entity',
        ...(branches ? [] : ['Clinic']),
        'Branch',
        'Result',
        'Source',
        'Integrity',
    ];

    const branchName = (id: number | null) => {
        const branch = branches?.find((item) => item.id === id);

        return branch ? `${branch.code} · ${branch.name}` : (id ?? '—');
    };

    return (
        <div className="module-index">
            <Head title={t('Audit logs')} />
            <Heading title={t('Audit logs')} />
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.get(url, {
                        preserveState: true,
                        preserveScroll: true,
                    });
                }}
            >
                <label className="grid gap-1 text-sm">
                    {t('Actor ID, action, or entity')}
                    <Input
                        type="search"
                        maxLength={100}
                        value={form.data.q}
                        onChange={(event) =>
                            form.setData('q', event.target.value)
                        }
                    />
                </label>
                <label className="grid gap-1 text-sm">
                    {t('From (UTC)')}
                    <Input
                        type="date"
                        value={form.data.from}
                        onChange={(event) =>
                            form.setData('from', event.target.value)
                        }
                    />
                </label>
                <label className="grid gap-1 text-sm">
                    {t('To (UTC)')}
                    <Input
                        type="date"
                        min={form.data.from || undefined}
                        value={form.data.to}
                        onChange={(event) =>
                            form.setData('to', event.target.value)
                        }
                    />
                </label>
                <label className="grid gap-1 text-sm">
                    {t('Action')}
                    <select
                        className={selectClass}
                        value={form.data.action}
                        onChange={(event) =>
                            form.setData('action', event.target.value)
                        }
                    >
                        <option value="">{t('All actions')}</option>
                        {actions.map((action) => (
                            <option key={action} value={action}>
                                {action}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1 text-sm">
                    {t('Result')}
                    <select
                        className={selectClass}
                        value={form.data.result}
                        onChange={(event) =>
                            form.setData('result', event.target.value)
                        }
                    >
                        <option value="">{t('All results')}</option>
                        <option value="success">{t('Success')}</option>
                        <option value="failure">{t('Failure')}</option>
                    </select>
                </label>
                {branches ? (
                    <label className="grid gap-1 text-sm">
                        {t('Branch')}
                        <select
                            className={selectClass}
                            value={form.data.branch_id}
                            onChange={(event) =>
                                form.setData('branch_id', event.target.value)
                            }
                        >
                            <option value="">{t('All branches')}</option>
                            {branches.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.code} · {branch.name}
                                </option>
                            ))}
                        </select>
                    </label>
                ) : (
                    <>
                        <label className="grid gap-1 text-sm">
                            {t('Clinic ID')}
                            <Input
                                type="number"
                                min={1}
                                step={1}
                                value={form.data.clinic_id}
                                onChange={(event) =>
                                    form.setData(
                                        'clinic_id',
                                        event.target.value,
                                    )
                                }
                            />
                        </label>
                        <label className="grid gap-1 text-sm">
                            {t('Branch ID')}
                            <Input
                                type="number"
                                min={1}
                                step={1}
                                value={form.data.branch_id}
                                onChange={(event) =>
                                    form.setData(
                                        'branch_id',
                                        event.target.value,
                                    )
                                }
                            />
                        </label>
                    </>
                )}
                <label className="grid gap-1 text-sm">
                    {t('Sort by')}
                    <select
                        className={selectClass}
                        value={form.data.sort}
                        onChange={(event) =>
                            form.setData('sort', event.target.value)
                        }
                    >
                        <option value="occurred_at">{t('Event date')}</option>
                        <option value="action">{t('Action')}</option>
                        <option value="result">{t('Result')}</option>
                    </select>
                </label>
                <label className="grid gap-1 text-sm">
                    {t('Direction')}
                    <select
                        className={selectClass}
                        value={form.data.direction}
                        onChange={(event) =>
                            form.setData('direction', event.target.value)
                        }
                    >
                        <option value="desc">{t('Descending')}</option>
                        <option value="asc">{t('Ascending')}</option>
                    </select>
                </label>
                <Button disabled={form.processing}>{t('Apply filters')}</Button>
                <Button variant="outline" asChild>
                    <Link href={url}>{t('Clear filters')}</Link>
                </Button>
            </form>
            {Object.entries(form.errors).map(([field, message]) => (
                <InputError key={field} message={message} />
            ))}
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="border-b bg-muted/50">
                        <tr>
                            {columns.map((column) => (
                                <th
                                    key={column}
                                    scope="col"
                                    className="p-3 text-start font-medium"
                                >
                                    {t(column)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {logs.data.map((log) => (
                            <tr
                                key={log.id}
                                className="border-b last:border-b-0"
                            >
                                <td className="p-3 whitespace-nowrap">
                                    {date.format(new Date(log.occurred_at))}
                                </td>
                                <td className="p-3">{log.actor_id ?? '—'}</td>
                                <td className="p-3 font-mono">
                                    <bdi>{log.action}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>
                                        {log.entity_type}
                                        {log.entity_id && ` · ${log.entity_id}`}
                                    </bdi>
                                </td>
                                {!branches && (
                                    <td className="p-3">
                                        {log.clinic_id ?? '—'}
                                    </td>
                                )}
                                <td className="p-3">
                                    <bdi>{branchName(log.branch_id)}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(
                                        log.result === 'success'
                                            ? 'Success'
                                            : 'Failure',
                                    )}
                                </td>
                                <td className="p-3">
                                    <bdi>{log.source}</bdi>
                                </td>
                                <td className="p-3">
                                    <Badge
                                        variant={
                                            log.integrity_valid
                                                ? 'outline'
                                                : 'destructive'
                                        }
                                    >
                                        {t(
                                            log.integrity_valid
                                                ? 'Verified'
                                                : 'Verification failed',
                                        )}
                                    </Badge>
                                </td>
                            </tr>
                        ))}
                        {logs.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={columns.length}
                                    className="p-5 text-center text-muted-foreground"
                                >
                                    {t('No audit records found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav
                className="flex flex-wrap items-center gap-2"
                aria-label={t('Pagination')}
            >
                {logs.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={logs.prev_page_url} preserveScroll>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                <span className="text-sm text-muted-foreground">
                    {t('Page :current of :last', {
                        current: logs.current_page,
                        last: logs.last_page,
                    })}
                </span>
                {logs.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={logs.next_page_url} preserveScroll>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
        </div>
    );
}
