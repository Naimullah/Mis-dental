import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

type Translation = { locale_code: string; display_name: string };
type Filters = {
    q: string | null;
    locale: string | null;
    sort: string;
    direction: string;
};
type LocaleOption = {
    code: string;
    english_name: string;
    text_direction: string;
    available: boolean;
};

export default function HrNameTranslations({
    clinic,
    type,
    original,
    backUrl,
    translationsUrl: url,
    filters,
    nameTranslationRows,
    nameTranslationLocales,
    canManage,
}: {
    clinic: { id: number; name: string };
    type: 'department' | 'position';
    original: string;
    backUrl: string;
    translationsUrl: string;
    filters: Filters;
    nameTranslationRows: {
        data: Translation[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    nameTranslationLocales: LocaleOption[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [draft, setDraft] = useState({ locale: '', display_name: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const title = t(
        type === 'department'
            ? 'Department translations'
            : 'Position translations',
    );
    const textDirection = (code: string) =>
        nameTranslationLocales
            .find((locale) => locale.code === code)
            ?.text_direction.toLowerCase() === 'rtl'
            ? 'rtl'
            : 'ltr';

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={title} />
            <Link className="underline underline-offset-2" href={backUrl}>
                {t(
                    type === 'department'
                        ? 'Back to departments'
                        : 'Back to positions',
                )}
            </Link>
            <Heading
                title={title}
                description={`${clinic.name} / ${original}`}
            />
            <p className="text-sm text-muted-foreground">
                {t('Without a translation, the original name is shown.')}
            </p>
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
                    {t('Language')}
                    <select
                        className={selectStyle}
                        value={query.locale ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, locale: event.target.value })
                        }
                    >
                        <option value="">{t('All')}</option>
                        {nameTranslationLocales.map((locale) => (
                            <option key={locale.code} value={locale.code}>
                                {locale.english_name}
                            </option>
                        ))}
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
                        <option value="locale_code">{t('Language')}</option>
                        <option value="display_name">{t('Name')}</option>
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
            {canManage && (
                <form
                    id="translation-editor"
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        setBusy(true);
                        router.put(
                            `${url}/${draft.locale}`,
                            { display_name: draft.display_name },
                            {
                                preserveScroll: true,
                                onError: setErrors,
                                onSuccess: () => {
                                    setErrors({});
                                    setDraft({ locale: '', display_name: '' });
                                },
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    <h2 className="font-medium">
                        {t('Add or edit a translation')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Language')}
                        <select
                            required
                            className={selectStyle}
                            value={draft.locale}
                            onChange={(event) =>
                                setDraft({
                                    ...draft,
                                    locale: event.target.value,
                                })
                            }
                        >
                            <option value="">—</option>
                            {nameTranslationLocales
                                .filter((locale) => locale.available)
                                .map((locale) => (
                                    <option
                                        key={locale.code}
                                        value={locale.code}
                                    >
                                        {locale.english_name}
                                    </option>
                                ))}
                        </select>
                        <InputError message={errors.locale_code} />
                    </label>
                    <label className="grid gap-1">
                        {t('Display name')}
                        <Input
                            required
                            maxLength={160}
                            dir={textDirection(draft.locale)}
                            value={draft.display_name}
                            onChange={(event) =>
                                setDraft({
                                    ...draft,
                                    display_name: event.target.value,
                                })
                            }
                        />
                        <InputError message={errors.display_name} />
                    </label>
                    <Button disabled={busy}>{t('Save')}</Button>
                </form>
            )}
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {['Language', 'Display name']
                                .concat(canManage ? ['Actions'] : [])
                                .map((label) => (
                                    <th
                                        key={label}
                                        scope="col"
                                        className="p-3 text-start"
                                    >
                                        {t(label)}
                                    </th>
                                ))}
                        </tr>
                    </thead>
                    <tbody>
                        {nameTranslationRows.data.map((row) => (
                            <tr
                                key={row.locale_code}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi dir="ltr">{row.locale_code}</bdi>
                                </th>
                                <td className="p-3">
                                    <bdi dir={textDirection(row.locale_code)}>
                                        {row.display_name}
                                    </bdi>
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <a
                                                    href="#translation-editor"
                                                    onClick={() =>
                                                        setDraft({
                                                            locale: row.locale_code,
                                                            display_name:
                                                                row.display_name,
                                                        })
                                                    }
                                                >
                                                    {t('Edit')}
                                                </a>
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() => {
                                                    if (
                                                        window.confirm(
                                                            t(
                                                                'Remove this translation?',
                                                            ),
                                                        )
                                                    )
                                                        router.delete(
                                                            `${url}/${row.locale_code}`,
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        );
                                                }}
                                            >
                                                {t('Remove')}
                                            </Button>
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {nameTranslationRows.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 3 : 2} className="p-3">
                                    {t('No translations found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav aria-label={t('Pagination')} className="flex gap-3">
                {nameTranslationRows.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={nameTranslationRows.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {nameTranslationRows.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={nameTranslationRows.next_page_url}>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
        </section>
    );
}
