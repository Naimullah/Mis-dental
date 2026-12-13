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

type Closure = {
    id: number;
    starts_at: string;
    ends_at: string;
    reason: string;
    phase: 'upcoming' | 'active' | 'completed';
    created_at: string | null;
    creator_name: string | null;
};
type Filters = {
    q: string;
    phase: string;
    sort: string;
    dir: string;
    per_page: number;
    starts_from: string;
    starts_to: string;
    ends_from: string;
    ends_to: string;
};
const selectClass = 'h-9 rounded-md border bg-background px-2';
const sortable = [
    ['starts_at', 'Starts at'],
    ['ends_at', 'Ends at'],
    ['created_at', 'Created at'],
    ['reason', 'Reason'],
] as const;

export default function BranchClosuresIndex({
    clinic,
    branch,
    branchClosuresUrl: url,
    closures,
    filters,
    phases,
    canManage,
}: {
    clinic: { id: number; name: string };
    branch: { id: number; name: string; time_zone: string | null };
    branchClosuresUrl: string;
    closures: Paginated<Closure>;
    filters: Filters;
    phases: { value: string; label: string }[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Closure | 'new' | null>(null);
    const [viewing, setViewing] = useState<Closure | null>(null);
    const phaseLabel = (value: string) =>
        phases.find((phase) => phase.value === value)?.label ?? value;
    const hasZone = branch.time_zone !== null;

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

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Branch closures')} />
            <div className="flex flex-wrap justify-between gap-3">
                <Heading
                    title={t('Branch closures')}
                    description={`${clinic.name} / ${branch.name}`}
                />
                {canManage && hasZone && (
                    <Button onClick={() => setEditing('new')}>
                        {t('Add closure')}
                    </Button>
                )}
            </div>
            <p className="text-sm text-muted-foreground">
                {hasZone
                    ? t('Times are in the branch time zone: :zone.', {
                          zone: branch.time_zone ?? '',
                      })
                    : t(
                          'Set the branch time zone before scheduling a closure.',
                      )}
            </p>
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
                    {t('Search by reason')}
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
                        name="phase"
                        defaultValue={filters.phase}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        {phases.map(({ value, label }) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </label>
                {(
                    [
                        ['starts_from', 'Starts from'],
                        ['starts_to', 'Starts until'],
                        ['ends_from', 'Ends from'],
                        ['ends_to', 'Ends until'],
                    ] as const
                ).map(([name, label]) => (
                    <label key={name} className="grid gap-1">
                        {t(label)}
                        <Input
                            name={name}
                            type="date"
                            dir="ltr"
                            defaultValue={filters[name]}
                        />
                    </label>
                ))}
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
                            <th scope="col" className="p-3 text-start">
                                {t('ID')}
                            </th>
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
                                {t('Status')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Created by')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Actions')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {closures.data.map((row) => (
                            <tr key={row.id} className="border-t">
                                <td className="p-3">
                                    <bdi dir="ltr">{row.id}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.starts_at.replace('T', ' ')}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.ends_at.replace('T', ' ')}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{row.created_at ?? '—'}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.reason}</bdi>
                                </td>
                                <td className="p-3">{phaseLabel(row.phase)}</td>
                                <td className="p-3">
                                    <bdi>{row.creator_name ?? '—'}</bdi>
                                </td>
                                <td className="p-3">
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setViewing(row)}
                                        >
                                            {t('Details')}
                                        </Button>
                                        {canManage &&
                                            hasZone &&
                                            row.phase === 'upcoming' && (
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
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {closures.data.length === 0 && (
                            <tr>
                                <td className="p-3" colSpan={8}>
                                    {t('No branch closures found.')}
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
                        page: closures.current_page,
                        total: closures.last_page,
                    })}
                </span>
                {closures.prev_page_url && (
                    <Button asChild variant="outline">
                        <Link href={closures.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {closures.next_page_url && (
                    <Button asChild variant="outline">
                        <Link href={closures.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </nav>
            {viewing !== null && (
                <Dialog open onOpenChange={(open) => !open && setViewing(null)}>
                    <DialogContent dir={direction}>
                        <DialogTitle>{t('Closure details')}</DialogTitle>
                        <DialogDescription>
                            {`${clinic.name} / ${branch.name}`}
                        </DialogDescription>
                        <dl className="grid gap-2">
                            <dt>{t('Starts at')}</dt>
                            <dd>
                                <bdi dir="ltr">
                                    {viewing.starts_at.replace('T', ' ')}
                                </bdi>
                            </dd>
                            <dt>{t('Ends at')}</dt>
                            <dd>
                                <bdi dir="ltr">
                                    {viewing.ends_at.replace('T', ' ')}
                                </bdi>
                            </dd>
                            <dt>{t('Reason')}</dt>
                            <dd>
                                <bdi>{viewing.reason}</bdi>
                            </dd>
                            <dt>{t('Status')}</dt>
                            <dd>{phaseLabel(viewing.phase)}</dd>
                            <dt>{t('Created by')}</dt>
                            <dd>
                                <bdi>{viewing.creator_name ?? '—'}</bdi>
                            </dd>
                        </dl>
                    </DialogContent>
                </Dialog>
            )}
            {editing !== null && (
                <ClosureEditor
                    row={editing === 'new' ? null : editing}
                    url={url}
                    zone={branch.time_zone ?? ''}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function ClosureEditor({
    row,
    url,
    zone,
    close,
}: {
    row: Closure | null;
    url: string;
    zone: string;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        starts_at: row?.starts_at ?? '',
        ends_at: row?.ends_at ?? '',
        reason: row?.reason ?? '',
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent dir={direction}>
                <DialogTitle>
                    {t(row ? 'Edit closure' : 'Add closure')}
                </DialogTitle>
                <DialogDescription>
                    {t('Times are in the branch time zone: :zone.', { zone })}{' '}
                    {t('A closure that has started cannot be changed.')}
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
                        if (row) form.put(`${url}/${row.id}`, options);
                        else form.post(url, options);
                    }}
                >
                    {(['starts_at', 'ends_at'] as const).map((field) => (
                        <div key={field}>
                            <label className="grid gap-1">
                                {t(
                                    field === 'starts_at'
                                        ? 'Starts at'
                                        : 'Ends at',
                                )}
                                <Input
                                    required
                                    type="datetime-local"
                                    dir="ltr"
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
                    ))}
                    <div>
                        <label className="grid gap-1">
                            {t('Reason')}
                            <textarea
                                required
                                rows={3}
                                maxLength={500}
                                dir="auto"
                                className="rounded-md border bg-background p-2"
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData(
                                        'reason',
                                        event.currentTarget.value,
                                    )
                                }
                            />
                        </label>
                        <InputError message={errors.reason} />
                    </div>
                    <InputError message={errors.status} />
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
