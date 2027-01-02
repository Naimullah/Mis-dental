import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

type Translation = {
    locale_code: string;
    display_name: string;
    public_description: string | null;
};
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
    is_active: boolean | number;
};

export default function SubscriptionPlanTranslations({
    plan,
    filters,
    translations,
    locales,
    canManage,
    isRetired,
}: {
    plan: { id: number; code: string; name: string };
    filters: Filters;
    translations: {
        data: Translation[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    locales: LocaleOption[];
    canManage: boolean;
    isRetired: boolean;
}) {
    const url = `/platform/subscription-plans/${plan.id}/translations`;
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [draft, setDraft] = useState({
        locale: '',
        display_name: '',
        public_description: '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [loading, setLoading] = useState(false);
    const visit = {
        onStart: () => setLoading(true),
        onFinish: () => setLoading(false),
    };
    const textDirection = (code: string) =>
        locales
            .find((locale) => locale.code === code)
            ?.text_direction.toLowerCase() === 'rtl'
            ? 'rtl'
            : 'ltr';

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Plan translations')} />
            <Link
                className="underline underline-offset-2"
                href="/platform/subscription-plans"
            >
                {t('Back to plans')}
            </Link>
            <Heading
                title={t('Plan translations')}
                description={`${plan.code} / ${plan.name}`}
            />
            <p className="text-sm text-muted-foreground">
                {t(
                    isRetired
                        ? 'This plan is retired, so its translations are read only.'
                        : 'Without a translation, the plan name is shown.',
                )}
            </p>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query, visit);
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
                        {locales.map((locale) => (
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
                            {
                                display_name: draft.display_name,
                                public_description: draft.public_description,
                            },
                            {
                                preserveScroll: true,
                                onError: setErrors,
                                onSuccess: () => {
                                    setErrors({});
                                    setDraft({
                                        locale: '',
                                        display_name: '',
                                        public_description: '',
                                    });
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
                            {locales
                                .filter((locale) => locale.is_active)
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
                            maxLength={180}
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
                    <label className="grid gap-1">
                        {t('Public description')}
                        <textarea
                            rows={4}
                            maxLength={4000}
                            dir={textDirection(draft.locale)}
                            className="rounded-md border bg-background p-2"
                            value={draft.public_description}
                            onChange={(event) =>
                                setDraft({
                                    ...draft,
                                    public_description: event.target.value,
                                })
                            }
                        />
                        <InputError message={errors.public_description} />
                    </label>
                    <Button disabled={busy}>{t('Save')}</Button>
                </form>
            )}
            {loading && <p role="status">{t('Loading…')}</p>}
            <div
                className="overflow-x-auto rounded-md border"
                aria-busy={loading}
            >
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {['Language', 'Display name', 'Public description']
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
                        {translations.data.map((row) => (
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
                                <td className="p-3">
                                    <bdi dir={textDirection(row.locale_code)}>
                                        {row.public_description ?? '—'}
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
                                                            public_description:
                                                                row.public_description ??
                                                                '',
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
                        {translations.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 4 : 3} className="p-3">
                                    {t('No translations found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav aria-label={t('Pagination')} className="flex gap-3">
                {translations.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={translations.prev_page_url} {...visit}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {translations.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={translations.next_page_url} {...visit}>
                            {t('Next')}
                        </Link>
                    </Button>
                )}
            </nav>
        </section>
    );
}
