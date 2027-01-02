import { Head, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { useTrans } from '@/lib/i18n';

const labels = { pending: 'Awaiting moderation', published: 'Published', rejected: 'Rejected' };
type Row = {
    id: number;
    rating: number;
    authored_locale_code: string | null;
    moderation_status: keyof typeof labels;
    created_at: string;
    deleted_at: string | null;
};
type Detail = Row & { review_text: string | null; revision: string; consent_id: number | null };
type Props = {
    base: string;
    abilities: Record<string, boolean>;
    reviews: { data: Row[]; current_page: number; last_page: number };
    filters: Record<string, string>;
    locales: string[];
    consents: number[];
};
const field = 'rounded-md border bg-background px-3 py-2 text-sm min-w-0';
const scores = [1, 2, 3, 4, 5];

export default function PatientReviews({ base, abilities, reviews, filters, locales, consents }: Props) {
    const { direction, t } = useTrans();
    const [active, setActive] = useState<Detail | 'new' | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [checked, setChecked] = useState(false);
    const title = t(abilities.moderate ? 'Review moderation' : 'My reviews');
    const row = active && active !== 'new' ? active : null;
    const writable = !row ? abilities.create : abilities.update && !row.deleted_at;
    const visit = (params: Record<string, string | number>) => {
        setError('');
        setBusy(true);
        router.get(base, params, { onFinish: () => setBusy(false) });
    };
    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const params: Record<string, string> = {};
        new FormData(event.currentTarget).forEach((value, key) => {
            if (value) params[key] = String(value);
        });
        visit(params);
    }
    async function send(action: string, id?: number, values?: FormData) {
        setBusy(true);
        setError('');
        const read = action === 'detail';
        const path = id ? base + '/' + id : base;
        const csrf = document.cookie.split('; ').find((value) => value.startsWith('XSRF-TOKEN='))?.slice(11);
        try {
            const response = await fetch(read || values ? path : path + '/' + action, {
                method: read ? 'GET' : values ? (id ? 'PUT' : 'POST') : 'PATCH',
                cache: 'no-store',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(csrf ?? '') },
                body: read ? undefined : JSON.stringify({
                    ...(values ? Object.fromEntries(values) : {}),
                    ...(row && { revision: row.revision }),
                    ...(action === 'publish' && { privacy_checked: checked }),
                }),
            });
            if (response.status === 403 || response.status === 401) {
                setActive(null);
                setError(t('Access denied'));
            } else if (response.status === 422) {
                const { errors } = await response.json();
                setError(errors?.consent_id?.[0] ?? t('Check the review fields.'));
            } else if (!response.ok || response.redirected) {
                setActive(null);
                setError(t('Reload the review and try again.'));
            } else if (read) {
                setChecked(false);
                setActive(await response.json());
            } else {
                setActive(null);
                router.reload();
            }
        } catch {
            setError(t('Reload the review and try again.'));
        } finally {
            setBusy(false);
        }
    }
    const warning = error && <p role="alert" className="text-sm text-destructive">{error}</p>;
    const options = scores.map((score) => <option key={score} value={score}>{score} / 5</option>);
    return (
        <main className="module-index" dir={direction} aria-busy={busy}>
            <Head title={title} />
            <header className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">{title}</h1>
                {abilities.create && <Button disabled={busy || !consents.length} onClick={() => { setError(''); setActive('new'); }}>{t('Write a review')}</Button>}
            </header>
            {(abilities.create || abilities.update) && !consents.length && <p>{t('A valid review consent is required.')}</p>}
            <form onSubmit={search} className="flex flex-wrap gap-2">
                <input className={field} type="number" min="1" name="q" defaultValue={filters.q} aria-label={t('Review number')} placeholder={t('Review number')} />
                <select className={field} name="status" defaultValue={filters.status} aria-label={t('Status')}>
                    <option value="">{t('Status')}</option>
                    {Object.entries(labels).map(([key, label]) => <option key={key} value={key}>{t(label)}</option>)}
                </select>
                <select className={field} name="rating" defaultValue={filters.rating} aria-label={t('Rating')}><option value="">{t('Rating')}</option>{options}</select>
                <select className={field} name="locale" defaultValue={filters.locale} aria-label={t('Language')}>
                    <option value="">{t('Language')}</option>
                    {locales.map((code) => <option key={code}>{code}</option>)}
                </select>
                <input className={field} name="date" type="date" aria-label={t('Date')} defaultValue={filters.date} />
                <select className={field} name="order" defaultValue={filters.order} aria-label={t('Sort')}>
                    <option value="desc">{t('Newest first')}</option><option value="asc">{t('Oldest first')}</option>
                </select>
                <Button disabled={busy}>{t('Search')}</Button>
            </form>
            {!active && warning}
            {busy && <p role="status">{t('Loading...')}</p>}
            {!reviews.data.length && !busy && <p>{t('No matching reviews.')}</p>}
            <ul className="divide-y">
                {reviews.data.map((item) => (
                    <li key={item.id} className="flex flex-wrap items-center gap-4 py-4">
                        <bdi>#{item.id}</bdi>
                        <span className="font-semibold"><bdi>{item.rating} / 5</bdi></span>
                        <span>{item.deleted_at ? t('Deleted') : t(labels[item.moderation_status])}</span>
                        <bdi>{item.authored_locale_code}</bdi><time>{item.created_at.slice(0, 10)}</time>
                        <Button variant="outline" className="ms-auto" disabled={busy} onClick={() => send('detail', item.id)}>{t('View')}</Button>
                    </li>
                ))}
            </ul>
            <footer className="flex items-center justify-between">
                <Button variant="outline" disabled={busy || reviews.current_page <= 1} onClick={() => visit({ ...filters, page: reviews.current_page - 1 })}>{t('Previous')}</Button>
                <bdi>{reviews.current_page} / {reviews.last_page}</bdi>
                <Button variant="outline" disabled={busy || reviews.current_page >= reviews.last_page} onClick={() => visit({ ...filters, page: reviews.current_page + 1 })}>{t('Next')}</Button>
            </footer>
            {active && <Dialog open onOpenChange={(open) => { if (!open && !busy) { setActive(null); setError(''); } }}>
                <DialogContent dir={direction} className="max-h-[90dvh] overflow-y-auto">
                    <DialogTitle>{row ? t('Review number') + ' ' + row.id : t('Write a review')}</DialogTitle>
                    <DialogDescription>{t('Keep names and medical details out of reviews.')}</DialogDescription>
                    {warning}
                    {writable && consents.length > 0 ? (
                        <form className="grid gap-3" autoComplete="off" onSubmit={(event) => {
                            event.preventDefault();
                            void send('save', row?.id, new FormData(event.currentTarget));
                        }}>
                            <label className="grid gap-1">{t('Rating')}<select className={field} name="rating" required defaultValue={row?.rating ?? ''}><option disabled value="">—</option>{options}</select></label>
                            <label className="grid gap-1">{t('Original language')}
                                <select className={field} name="authored_locale_code" defaultValue={row?.authored_locale_code ?? ''}>
                                    <option value="">—</option>{locales.map((code) => <option key={code}>{code}</option>)}
                                </select>
                            </label>
                            <label className="grid gap-1">{t('Review consent')}
                                <select className={field} name="consent_id" required defaultValue={row?.consent_id && consents.includes(row.consent_id) ? row.consent_id : ''}>
                                    <option disabled value="">—</option>{consents.map((id) => <option key={id} value={id}>#{id}</option>)}
                                </select>
                            </label>
                            <label className="grid gap-1">{t('Review text')}
                                <textarea className={field} name="review_text" required maxLength={4000} rows={5} dir="auto" defaultValue={row?.review_text ?? ''} />
                            </label>
                            <Button disabled={busy}>{t('Submit for moderation')}</Button>
                        </form>
                    ) : row && !row.deleted_at && (
                        <article className="space-y-3">
                            <bdi>{row.rating} / 5 · {row.authored_locale_code}</bdi>
                            <p dir="auto" className="whitespace-pre-wrap break-words">{row.review_text}</p>
                        </article>
                    )}
                    {row && abilities.delete && !row.deleted_at && <Button disabled={busy} variant="destructive" onClick={() => send('delete', row.id)}>{t('Delete')}</Button>}
                    {row?.deleted_at && abilities.restore && <Button disabled={busy} onClick={() => send('restore', row.id)}>{t('Restore')}</Button>}
                    {row && abilities.moderate && row.moderation_status === 'pending' && <>
                        <label><input type="checkbox" checked={checked} onChange={(e) => setChecked(e.target.checked)} /> {t('I checked for identifying and clinical details.')}</label>
                        <Button disabled={busy || !checked} onClick={() => send('publish', row.id)}>{t('Publish')}</Button>
                        <Button disabled={busy} variant="outline" onClick={() => send('reject', row.id)}>{t('Reject')}</Button>
                    </>}
                    {row && abilities.moderate && row.moderation_status === 'published' && <Button disabled={busy} onClick={() => send('unpublish', row.id)}>{t('Unpublish')}</Button>}
                </DialogContent>
            </Dialog>}
        </main>
    );
}
