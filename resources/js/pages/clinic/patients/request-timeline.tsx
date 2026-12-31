import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';

const events: Record<string, string> = {
    created: 'Request created', submitted: 'Request submitted', accepted: 'Request accepted',
    rejected: 'Request rejected', started: 'Work started', completed: 'Request completed',
    cancelled: 'Request cancelled', expired: 'Automatic expiry',
};
const states: Record<string, string> = {
    draft: 'Draft', submitted: 'Submitted', accepted: 'Accepted', rejected: 'Rejected',
    in_progress: 'In progress', completed: 'Completed', cancelled: 'Cancelled', expired: 'Expired',
};
type Entry = {
    id: number;
    event_type: string;
    actor_user_id: number;
    from_status: string | null;
    to_status: string;
    occurred_at: string;
};
type Page = { data: Entry[]; partial: boolean; current_page: number; last_page: number };
type Props = { path: string; requestId: number; close: () => void };
const control = 'mt-1 block w-full min-w-0 rounded-md border bg-background p-2';

export default function RequestTimeline({ path, requestId, close }: Props) {
    const { t, direction } = useTrans();
    const [page, setPage] = useState<Page>();
    const [query, setQuery] = useState('page=1');
    const [retry, setRetry] = useState(0);
    const [busy, setBusy] = useState(true);
    const [error, setError] = useState('');
    const panel = useRef<HTMLElement>(null);

    useEffect(() => {
        panel.current?.focus();
        panel.current?.scrollIntoView?.({ block: 'nearest' });
    }, [path]);

    useEffect(() => {
        const controller = new AbortController();
        const signal = controller.signal;
        setBusy(true);
        setError('');
        setPage(undefined);
        async function read() {
            try {
                const response = await fetch(path + '?' + query, {
                    signal, cache: 'no-store', headers: { Accept: 'application/json' },
                });
                if (response.redirected || [401, 403, 404, 419].includes(response.status)) {
                    if (!signal.aborted) setError('Access denied');
                } else if (response.status === 422) {
                    if (!signal.aborted) setError('Check the history filters and date range.');
                } else if (response.ok) {
                    const result: Page = await response.json();
                    if (!signal.aborted) setPage(result);
                } else {
                    throw new Error();
                }
            } catch {
                if (!signal.aborted) setError('Could not load request history.');
            } finally {
                if (!signal.aborted) setBusy(false);
            }
        }
        void read();
        return () => controller.abort();
    }, [path, query, retry]);

    const flip = (number: number) => {
        const params = new URLSearchParams(query);
        params.set('page', String(number));
        setQuery(params.toString());
    };
    return (
        <section ref={panel} tabIndex={-1} dir={direction} aria-busy={busy}
            className="grid min-w-0 gap-4 rounded-xl border p-4 text-sm wrap-anywhere">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-semibold">{t('Request history')} <bdi>#{requestId}</bdi></h2>
                <Button type="button" variant="outline" onClick={close}>{t('Close')}</Button>
            </div>
            {error && <p role="alert" className="text-destructive">{t(error)}</p>}
            {error !== 'Access denied' && <form onSubmit={e => {
                e.preventDefault();
                const params = new URLSearchParams();
                new FormData(e.currentTarget).forEach((value, key) => {
                    if (value) params.set(key, String(value));
                });
                params.set('page', '1');
                if (params.toString() === query) setRetry(count => count + 1);
                else setQuery(params.toString());
            }}>
                <fieldset disabled={busy} className="grid min-w-0 items-end gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    <label className="min-w-0">{t('Event')}<select name="event" className={control}>
                        <option value="">{t('All events')}</option>
                        {Object.entries(events).map(([v, name]) => <option key={v} value={v}>{t(name)}</option>)}
                    </select></label>
                    <label className="min-w-0">{t('Resulting status')}<select name="status" className={control}>
                        <option value="">{t('All statuses')}</option>
                        {Object.entries(states).map(([v, name]) => <option key={v} value={v}>{t(name)}</option>)}
                    </select></label>
                    <label className="min-w-0">{t('From date (UTC)')}<input type="date" name="from" className={control} /></label>
                    <label className="min-w-0">{t('Through date (UTC)')}<input type="date" name="until" className={control} /></label>
                    <Button type="submit" className="h-auto whitespace-normal">{t('Filter history')}</Button>
                </fieldset>
            </form>}
            {busy && <p role="status">{t('Loading…')}</p>}
            {page?.partial && <p>{t('Earlier request history is unavailable.')}</p>}
            {page && !page.data.length && <p role="status">{t('No matching request events.')}</p>}
            {page && <ol className="grid gap-3">
                {page.data.map(row => <li key={row.id} className="border-s-2 ps-4">
                    <div className="flex flex-wrap items-baseline justify-between gap-1">
                        <strong>{t(events[row.event_type])}</strong>
                        <time dir="ltr" dateTime={row.occurred_at.replace(' ', 'T') + 'Z'}>{row.occurred_at} UTC</time>
                    </div>
                    <p>{row.from_status && <>{t(states[row.from_status])} {direction === 'rtl' ? '←' : '→'} </>}{t(states[row.to_status])}</p>
                    <p className="text-muted-foreground">{t(row.event_type === 'expired' ? 'Expiry check triggered by user' : 'Actor')}
                        {' '}<bdi>#{row.actor_user_id}</bdi></p>
                </li>)}
            </ol>}
            {page && page.last_page > 1 && <nav className="flex flex-wrap items-center justify-between gap-2">
                <Button variant="outline" disabled={page.current_page <= 1} onClick={() => flip(page.current_page - 1)}>{t('Previous')}</Button>
                <bdi>{page.current_page} / {page.last_page}</bdi>
                <Button variant="outline" disabled={page.current_page >= page.last_page} onClick={() => flip(page.current_page + 1)}>{t('Next')}</Button>
            </nav>}
        </section>
    );
}
