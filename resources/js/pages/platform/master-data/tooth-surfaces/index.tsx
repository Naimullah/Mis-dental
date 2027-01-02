import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { CatalogEditor } from '@/components/teeth/catalog-editor';
import {
    DentalTranslationDialog,
    type ToothTranslation,
    type ToothTranslationLocale,
} from '@/components/teeth/tooth-translation-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const base = '/platform/master-data/tooth-surfaces';
type Surface = {
    id: number;
    code: string;
    name: string;
    localized_name?: string;
    translations?: ToothTranslation[];
};
type Props = {
    surfaces: Paginated<Surface>;
    filters: { q?: string; sort?: string; dir?: string };
    locales: ToothTranslationLocale[] | null;
    create: boolean;
    update: boolean;
};

export default function ToothSurfaces({ surfaces, filters, locales, create, update }: Props) {
    const { t, direction } = useTrans();
    const [busy, setBusy] = useState(false);
    return (
        <main className="module-index" dir={direction} aria-busy={busy}>
            <Head title={t('Tooth surfaces')} />
            <header className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t('Tooth surfaces')} />
                {create && <CatalogEditor kind="surface" url={base} label="Add surface" />}
            </header>
            <form
                className="flex flex-wrap gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    setBusy(true);
                    router.get(base, Object.fromEntries(new FormData(event.currentTarget)), {
                        onFinish: () => setBusy(false),
                    });
                }}
            >
                <Input
                    type="search"
                    className="max-w-sm"
                    name="q"
                    maxLength={100}
                    defaultValue={filters.q}
                    aria-label={t('Search')}
                    placeholder={t('Search')}
                />
                <select
                    name="sort"
                    defaultValue={filters.sort}
                    aria-label={t('Sort')}
                    className="rounded-md border bg-background px-2"
                >
                    <option value="code">{t('Code')}</option>
                    <option value="name">{t('Name')}</option>
                </select>
                <select
                    name="dir"
                    defaultValue={filters.dir}
                    aria-label={t('Direction')}
                    className="rounded-md border bg-background px-2"
                >
                    <option value="asc">{t('Ascending')}</option>
                    <option value="desc">{t('Descending')}</option>
                </select>
                <Button disabled={busy}>{t('Search')}</Button>
            </form>
            {busy && <p role="status">{t('Loading...')}</p>}
            {!busy && !surfaces.data.length && <p>{t('No tooth surfaces found.')}</p>}
            <ul className="divide-y">
                {surfaces.data.map((row) => (
                    <li key={row.id} className="flex flex-wrap items-center gap-3 py-3">
                        <bdi className="min-w-10 rounded bg-muted px-2 py-1 text-center font-mono">
                            {row.code}
                        </bdi>
                        <div className="min-w-0 flex-1 break-words">
                            <bdi>{row.localized_name ?? row.name}</bdi>
                            {row.localized_name && row.localized_name !== row.name && (
                                <p className="text-sm text-muted-foreground">
                                    <bdi>{row.name}</bdi>
                                </p>
                            )}
                        </div>
                        {update && (
                            <CatalogEditor
                                kind="rename"
                                url={base + '/' + row.id}
                                label="Edit"
                                name={row.name}
                            />
                        )}
                        {locales && (
                            <DentalTranslationDialog
                                translationsUrl={base + '/' + row.id + '/translations'}
                                canonicalName={row.name}
                                locales={locales}
                                translations={row.translations ?? []}
                                maxLength={180}
                            />
                        )}
                    </li>
                ))}
            </ul>
            <footer className="flex items-center justify-between">
                {surfaces.prev_page_url ? (
                    <Link href={surfaces.prev_page_url}>{t('Previous')}</Link>
                ) : (
                    <span />
                )}
                <bdi>
                    {surfaces.current_page} / {surfaces.last_page}
                </bdi>
                {surfaces.next_page_url && <Link href={surfaces.next_page_url}>{t('Next')}</Link>}
            </footer>
        </main>
    );
}
