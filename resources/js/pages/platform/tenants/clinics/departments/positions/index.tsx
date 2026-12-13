import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type Position = {
    id: number;
    title: string;
    localized_title?: string | null;
    is_active: boolean;
};
type Filters = {
    q: string | null;
    state: string | null;
    sort: string;
    direction: string;
};
const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

export default function Positions({
    clinic,
    department,
    positionsUrl: url,
    positions,
    filters,
    canManage,
    canViewTranslations = false,
}: {
    clinic: { id: number; name: string };
    department: { id: number; name: string; is_active: boolean };
    positionsUrl: string;
    positions: {
        data: Position[];
        next_page_url: string | null;
        prev_page_url: string | null;
    };
    filters: Filters;
    canManage: boolean;
    canViewTranslations?: boolean;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Position | null>(null);
    const [statusError, setStatusError] = useState('');
    const form = useForm({ title: '' });

    function edit(position: Position | null) {
        setEditing(position);
        form.clearErrors();
        form.setData('title', position?.title ?? '');
    }

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => edit(null) };
        if (editing) form.put(url + '/' + editing.id, options);
        else form.post(url, options);
    }

    function setActive(row: Position) {
        setStatusError('');
        router.patch(
            url + '/' + row.id + '/status',
            { is_active: !row.is_active },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setStatusError(Object.values(errors).join(' ')),
            },
        );
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Positions')} />
            <Link
                className="underline underline-offset-2"
                href={url.replace(/\/\d+\/positions$/, '')}
            >
                {t('Back to departments')}
            </Link>
            <Heading
                title={t('Positions')}
                description={clinic.name + ' / ' + department.name}
            />
            {!department.is_active && (
                <p>{t('This department is inactive.')}</p>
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
                        <option value="title">{t('Position title')}</option>
                        <option value="is_active">{t('Status')}</option>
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
            {canManage && (department.is_active || editing) && (
                <form
                    id="position-editor"
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={save}
                >
                    <h2 className="font-medium">
                        {t(editing ? 'Rename position' : 'Add position')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Position title')}
                        <Input
                            required
                            maxLength={120}
                            dir="auto"
                            value={form.data.title}
                            onChange={(event) =>
                                form.setData('title', event.target.value)
                            }
                        />
                        <InputError message={form.errors.title} />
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
            <InputError message={statusError} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-start text-sm">
                    <thead>
                        <tr className="border-b">
                            <th scope="col" className="p-3 text-start">
                                {t('Position title')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Status')}
                            </th>
                            {canManage && (
                                <th scope="col" className="p-3 text-start">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {positions.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>
                                        {row.localized_title ?? row.title}
                                    </bdi>
                                    {canViewTranslations && (
                                        <Link
                                            className="block font-normal underline underline-offset-2"
                                            href={`${url}/${row.id}/translations`}
                                        >
                                            {t('Translations')}
                                        </Link>
                                    )}
                                </th>
                                <td className="p-3">
                                    {t(row.is_active ? 'Active' : 'Inactive')}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() => edit(row)}
                                            >
                                                {t('Rename position')}
                                            </Button>
                                            {(row.is_active ||
                                                department.is_active) && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setActive(row)
                                                    }
                                                >
                                                    {t(
                                                        row.is_active
                                                            ? 'Deactivate'
                                                            : 'Reactivate',
                                                    )}
                                                </Button>
                                            )}
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {positions.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 3 : 2} className="p-3">
                                    {t('No positions found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {(positions.prev_page_url || positions.next_page_url) && (
                <nav aria-label={t('Pagination')} className="flex gap-3">
                    {positions.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={positions.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    {positions.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={positions.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
