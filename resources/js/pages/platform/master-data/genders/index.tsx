import Heading from '@/components/heading';
import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type Gender = { code: string; english_name: string; is_active: boolean };
type Filters = {
    q: string | null;
    state: string;
    sort: string;
    direction: string;
    per_page: number;
};
type Page = {
    data: Gender[];
    prev_page_url: string | null;
    next_page_url: string | null;
};

export default function Genders({
    genders,
    filters,
    selected,
    base,
    canManage,
}: {
    genders: Page;
    filters: Filters;
    selected: Gender | null;
    base: string;
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const query = useForm({ ...filters, q: filters.q ?? '' });
    const form = useForm<Gender>({
        code: '',
        english_name: '',
        is_active: true,
    });
    const status = useForm({ is_active: false });
    const [editor, setEditor] = useState<Gender | 'create' | null>(null);
    const busy = query.processing || form.processing || status.processing;

    function open(row: Gender | 'create') {
        form.clearErrors();
        status.clearErrors();
        form.setData(
            row === 'create'
                ? { code: '', english_name: '', is_active: true }
                : row,
        );
        setEditor(row);
    }

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditor(null),
        };
        if (editor === 'create') {
            form.transform((data) => data);
            form.post(base, options);
        } else if (editor) {
            form.transform(({ english_name, is_active }) => ({
                english_name,
                is_active,
            }));
            form.put(`${base}/${editor.code}`, options);
        }
    }

    function changeStatus(row: Gender) {
        status.transform(() => ({ is_active: !row.is_active }));
        status.patch(`${base}/${row.code}/status`, { preserveScroll: true });
    }

    return (
        <main dir={direction} className="module-index">
            <Head title={t('Genders')} />
            <Heading title={t('Genders')} />
            {selected && (
                <p>
                    <bdi>{selected.code}</bdi> — {selected.english_name} (
                    {t(selected.is_active ? 'Active' : 'Inactive')})
                </p>
            )}
            <form
                className="flex flex-wrap gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    query.get(base, { preserveState: true });
                }}
            >
                <label className="grid gap-1">
                    {t('Search')}
                    <Input
                        name="q"
                        type="search"
                        value={query.data.q}
                        onChange={(event) =>
                            query.setData('q', event.target.value)
                        }
                    />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        name="state"
                        value={query.data.state}
                        onChange={(event) =>
                            query.setData('state', event.target.value)
                        }
                    >
                        <option value="all">{t('All')}</option>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Inactive')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        name="sort"
                        value={query.data.sort}
                        onChange={(event) =>
                            query.setData('sort', event.target.value)
                        }
                    >
                        <option value="code">{t('Code')}</option>
                        <option value="english_name">
                            {t('English name')}
                        </option>
                        <option value="is_active">{t('Status')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort direction')}
                    <select
                        name="direction"
                        value={query.data.direction}
                        onChange={(event) =>
                            query.setData('direction', event.target.value)
                        }
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Per page')}
                    <select
                        name="per_page"
                        value={query.data.per_page}
                        onChange={(event) =>
                            query.setData(
                                'per_page',
                                Number(event.target.value),
                            )
                        }
                    >
                        {[10, 25, 50].map((count) => (
                            <option key={count} value={count}>
                                {count}
                            </option>
                        ))}
                    </select>
                </label>
                <Button type="submit" disabled={busy}>
                    {t('Apply filters')}
                </Button>
            </form>
            <InputError
                message={
                    Object.values(query.errors)[0] || status.errors.is_active
                }
            />
            {canManage && (
                <Button onClick={() => open('create')} disabled={busy}>
                    {t('Add gender')}
                </Button>
            )}
            {canManage && editor && (
                <form
                    className="max-w-md space-y-3 rounded-md border p-4"
                    onSubmit={save}
                >
                    <h2>
                        {t(editor === 'create' ? 'Add gender' : 'Edit gender')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Code')}
                        <Input
                            name="code"
                            value={form.data.code}
                            readOnly={editor !== 'create'}
                            required
                            maxLength={40}
                            onChange={(event) =>
                                form.setData('code', event.target.value)
                            }
                        />
                    </label>
                    <InputError message={form.errors.code} />
                    <label className="grid gap-1">
                        {t('English name')}
                        <Input
                            name="english_name"
                            required
                            maxLength={160}
                            value={form.data.english_name}
                            onChange={(event) =>
                                form.setData('english_name', event.target.value)
                            }
                        />
                    </label>
                    <InputError message={form.errors.english_name} />
                    <label className="flex gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_active}
                            onChange={(event) =>
                                form.setData('is_active', event.target.checked)
                            }
                        />
                        {t('Active')}
                    </label>
                    <InputError message={form.errors.is_active} />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={busy}>
                            {t('Save')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => setEditor(null)}
                        >
                            {t('Cancel')}
                        </Button>
                    </div>
                </form>
            )}
            {busy && <p role="status">{t('Loading…')}</p>}
            <div className="overflow-x-auto" aria-busy={busy}>
                {genders.data.length === 0 ? (
                    <p>{t('No genders found.')}</p>
                ) : (
                    <table className="w-full text-start">
                        <thead>
                            <tr>
                                <th scope="col" className="p-2 text-start">
                                    {t('Code')}
                                </th>
                                <th scope="col" className="p-2 text-start">
                                    {t('English name')}
                                </th>
                                <th scope="col" className="p-2 text-start">
                                    {t('Status')}
                                </th>
                                {canManage && (
                                    <th scope="col" className="p-2 text-start">
                                        {t('Actions')}
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {genders.data.map((row) => (
                                <tr key={row.code} className="border-t">
                                    <td className="p-2">
                                        <Link href={`${base}/${row.code}`}>
                                            <bdi>{row.code}</bdi>
                                        </Link>
                                    </td>
                                    <td className="p-2">{row.english_name}</td>
                                    <td className="p-2">
                                        {t(
                                            row.is_active
                                                ? 'Active'
                                                : 'Inactive',
                                        )}
                                    </td>
                                    {canManage && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-1">
                                                <Button
                                                    variant="outline"
                                                    onClick={() => open(row)}
                                                    disabled={busy}
                                                >
                                                    {t('Edit')}
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    onClick={() =>
                                                        changeStatus(row)
                                                    }
                                                    disabled={busy}
                                                >
                                                    {t(
                                                        row.is_active
                                                            ? 'Deactivate'
                                                            : 'Activate',
                                                    )}
                                                </Button>
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
            <nav className="flex gap-3" aria-label={t('Pagination')}>
                {genders.prev_page_url && (
                    <Link href={genders.prev_page_url}>{t('Previous')}</Link>
                )}
                {genders.next_page_url && (
                    <Link href={genders.next_page_url}>{t('Next')}</Link>
                )}
            </nav>
        </main>
    );
}
