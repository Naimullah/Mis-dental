import { Head, router, setLayoutProps } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const url = '/platform/tenants/tutorial-progress';
const selectStyle = 'h-9 min-w-0 rounded-md border bg-background px-2 text-sm';

type Row = {
    id: number;
    name: string;
    user_id: number;
    step_code: string;
    completed_at: string | null;
    deleted_at: string | null;
};
type Filters = { q?: string | null; status?: string; sort?: string };
type Props = {
    clinicId: number;
    rows: Paginated<Row>;
    filters: Filters;
    abilities: Record<'view' | 'create' | 'update' | 'archive' | 'restore', boolean>;
    members: { id: number; name: string }[];
    codes: string[];
    protectedCodes: string[];
};

export default function TutorialProgressIndex({
    clinicId, rows, filters, abilities, members, codes, protectedCodes,
}: Props) {
    const { t, direction, locale } = useTrans();
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [adding, setAdding] = useState(false);
    const [query, setQuery] = useState(filters.q ?? '');
    const [notice, setNotice] = useState('');
    const title = t('Tutorial progress');
    const status = filters.status ?? 'all';
    useEffect(() => {
        setLayoutProps({ breadcrumbs: [{ title, href: url }] });
    }, [title]);

    const visit = {
        preserveScroll: true,
        onStart: () => { setBusy(true); setErrors([]); setNotice(''); },
        onError: (messages: Record<string, string>) => setErrors(Object.values(messages)),
        onFinish: () => setBusy(false),
    };
    const saved = () => {
        setAdding(false);
        setNotice(t('Progress saved.'));
    };
    const list = (change: Filters & { page?: number }) =>
        router.get(url, { ...filters, q: query.trim(), page: 1, ...change }, { ...visit, preserveState: true });
    const changeRow = (row: Row, action: 'update' | 'archive' | 'restore') => {
        const path = url + '/' + row.id + (action === 'update' ? '' : '/' + action);
        const data = action === 'update' ? { completed: !row.completed_at } : {};
        router.patch(path, data, { ...visit, onSuccess: saved });
    };
    const date = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' });
    return (
        <>
            <Head title={title} />
            <div className="module-index" dir={direction} aria-busy={busy}>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <Heading title={title} description={t('Clinic') + ' #' + clinicId} />
                    {abilities.create && !adding && (
                        <Button disabled={busy} onClick={() => setAdding(true)}>{t('Add progress')}</Button>
                    )}
                </div>
                {busy && <p role="status">{t('Loading...')}</p>}
                {notice && <p role="status">{notice}</p>}
                {errors.length > 0 && <div role="alert" className="text-sm text-destructive">{errors.join(' ')}</div>}
                {abilities.create && adding && (
                    <form className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2" onSubmit={(event) => {
                        event.preventDefault();
                        const form = new FormData(event.currentTarget);
                        router.post(url, {
                            user_id: Number(form.get('user_id')),
                            step_code: String(form.get('step_code')),
                            completed: form.has('completed'),
                        }, { ...visit, onSuccess: () => { saved(); setQuery(''); } });
                    }}>
                        <label className="grid min-w-0 gap-2 text-sm">
                            {t('Clinic member')}
                            <select className={selectStyle} name="user_id" required defaultValue="">
                                <option value="">{t('Choose a current clinic member.')}</option>
                                {members.map((user) => <option key={user.id} value={user.id}>{user.name} #{user.id}</option>)}
                            </select>
                        </label>
                        <label className="grid min-w-0 gap-2 text-sm">
                            {t('Step code')}
                            <select className={selectStyle} name="step_code" required defaultValue="">
                                <option value="">{t('Choose a tutorial step')}</option>
                                {codes.map((code) => <option key={code} dir="ltr">{code}</option>)}
                            </select>
                        </label>
                        <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="completed" />{t('Completed')}
                        </label>
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button type="button" disabled={busy} variant="outline" onClick={() => { setAdding(false); setErrors([]); }}>{t('Cancel')}</Button>
                            <Button type="submit" disabled={busy || !codes.length || !members.length}>{t('Save')}</Button>
                        </div>
                    </form>
                )}
                <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); list({}); }}>
                    <Input className="min-w-0 flex-auto sm:w-64" type="search" dir="auto" maxLength={100}
                        aria-label={t('Search by member or step code')} placeholder={t('Search by member or step code')}
                        value={query} onChange={(event) => setQuery(event.target.value)} />
                    <select className={selectStyle} aria-label={t('Status')} value={status}
                        onChange={(event) => list({ status: event.target.value })}>
                        <option value="all">{t('All current records')}</option>
                        <option value="completed">{t('Completed')}</option>
                        <option value="incomplete">{t('Incomplete')}</option>
                        <option value="archived">{t('Archived')}</option>
                    </select>
                    <select className={selectStyle} aria-label={t('Sort by')} value={filters.sort ?? 'newest'}
                        onChange={(event) => list({ sort: event.target.value })}>
                        <option value="newest">{t('Newest first')}</option>
                        <option value="step_code">{t('Step code')}</option>
                        <option value="completed_at">{t('Recently completed')}</option>
                    </select>
                    <Button disabled={busy} type="submit" variant="outline">{t('Search')}</Button>
                </form>
                {!rows.data.length ? (
                    <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">{t('No tutorial progress found.')}</p>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {rows.data.map((row) => (
                            <li className="flex flex-wrap items-center gap-4 p-4" key={row.id}>
                                <div className="min-w-0 flex-1 basis-44 wrap-anywhere">
                                    <p className="font-medium"><bdi>{row.name}</bdi> <span className="text-xs text-muted-foreground">#{row.user_id}</span></p>
                                    <bdi dir="ltr" className="font-mono text-sm">{row.step_code}</bdi>
                                </div>
                                <div className="grid gap-1">
                                    <Badge variant="secondary">{row.deleted_at ? t('Archived') : row.completed_at ? t('Completed') : t('Incomplete')}</Badge>
                                    {row.completed_at && <time className="text-xs text-muted-foreground" dateTime={row.completed_at}>{date.format(new Date(row.completed_at))}</time>}
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {!row.deleted_at && abilities.update && (
                                        <Button disabled={busy} variant="outline" size="sm" onClick={() => changeRow(row, 'update')}>
                                            {row.completed_at ? t('Mark incomplete') : t('Mark complete')}
                                        </Button>
                                    )}
                                    {!protectedCodes.includes(row.step_code) && (row.deleted_at
                                        ? abilities.restore && <Button disabled={busy} size="sm" onClick={() => changeRow(row, 'restore')}>{t('Restore')}</Button>
                                        : abilities.archive && <Button disabled={busy} size="sm" variant="outline" onClick={() => changeRow(row, 'archive')}>{t('Archive')}</Button>)}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                <nav aria-label={t('Pagination')} className="flex flex-wrap items-center justify-end gap-3 text-sm">
                    <Button variant="outline" disabled={busy || rows.current_page <= 1} onClick={() => list({ page: rows.current_page - 1 })}>{t('Previous')}</Button>
                    {t('Page :current of :last', { current: rows.current_page, last: rows.last_page })}
                    <Button variant="outline" disabled={busy || rows.current_page >= rows.last_page} onClick={() => list({ page: rows.current_page + 1 })}>{t('Next')}</Button>
                </nav>
            </div>
        </>
    );
}
