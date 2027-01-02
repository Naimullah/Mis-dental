import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type Notice = {
    id: number;
    title: string;
    body: string;
    locale_code: string | null;
    direction: string;
    branch: string | null;
    published_at: string | null;
};

export default function AnnouncementFeed({
    filters,
    announcements,
}: {
    filters: { q: string | null };
    announcements: {
        data: Notice[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}) {
    const { t, direction, locale } = useTrans();
    const [busy, setBusy] = useState(false);
    const [search, setSearch] = useState(filters.q ?? '');

    return (
        <section dir={direction} className="module-index" aria-busy={busy}>
            {busy && <p role="status">{t('Loading...')}</p>}
            <Head title={t('Announcements')} />
            <Heading title={t('Announcements')} />
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get('/announcements', { q: search }, {
                        onStart: () => setBusy(true),
                        onFinish: () => setBusy(false),
                    });
                }}
            >
                <label>
                    {t('Search')}
                    <Input
                        maxLength={100}
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                    />
                </label>
                <Button variant="outline">{t('Search')}</Button>
            </form>
            <ul className="max-w-3xl space-y-3">
                {announcements.data.map((notice) => (
                    <li key={notice.id} className="rounded-md border p-4">
                        <div dir={notice.direction}>
                            <h2 className="font-medium">{notice.title}</h2>
                            <p className="whitespace-pre-wrap">{notice.body}</p>
                        </div>
                        <p className="mt-2 text-sm text-muted-foreground">
                            <bdi>{notice.branch ?? t('Whole clinic')}</bdi>
                            {notice.published_at &&
                                ` · ${new Date(notice.published_at).toLocaleString(locale)}`}
                        </p>
                    </li>
                ))}
                {announcements.data.length === 0 && (
                    <li>{t('No announcements found.')}</li>
                )}
            </ul>
            <nav aria-label={t('Pagination')} className="flex gap-3">
                {announcements.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={announcements.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {announcements.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={announcements.next_page_url}>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
        </section>
    );
}
