import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const textareaStyle = 'min-h-32 rounded-md border bg-background p-3 text-sm';

type Translation = { locale_code: string; title: string; body: string };
type LocaleOption = {
    code: string;
    english_name: string;
    text_direction: string;
    available: boolean;
};

export default function AnnouncementTranslations({
    clinic,
    backUrl,
    url,
    original,
    rows,
    languageOptions,
    canManage,
}: {
    clinic: { id: number; name: string };
    backUrl: string;
    url: string;
    original: { title: string; body: string };
    rows: Translation[];
    languageOptions: LocaleOption[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [language, setLanguage] = useState('');
    const form = useForm({ title: '', body: '' });
    const errors: Record<string, string | undefined> = form.errors;
    const directionOf = (code: string) =>
        languageOptions
            .find((locale) => locale.code === code)
            ?.text_direction.toLowerCase() === 'rtl'
            ? 'rtl'
            : 'ltr';

    function choose(code: string) {
        setLanguage(code);
        form.clearErrors();
        const existing = rows.find((row) => row.locale_code === code);
        form.setData({
            title: existing?.title ?? '',
            body: existing?.body ?? '',
        });
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Announcement translations')} />
            <Link className="underline underline-offset-2" href={backUrl}>
                {t('Back to announcements')}
            </Link>
            <Heading
                title={t('Announcement translations')}
                description={clinic.name}
            />
            <div className="max-w-3xl rounded-md border p-4">
                <h2 className="font-medium">
                    <bdi>{original.title}</bdi>
                </h2>
                <p dir="auto" className="whitespace-pre-wrap">
                    {original.body}
                </p>
            </div>
            <p className="text-sm text-muted-foreground">
                {t('Without a translation, the original text is shown.')}
            </p>
            {canManage && (
                <form
                    id="translation-editor"
                    className="max-w-3xl space-y-3 rounded-md border p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.put(`${url}/${language}`, {
                            preserveScroll: true,
                            onSuccess: () => choose(''),
                        });
                    }}
                >
                    <label className="grid gap-1">
                        {t('Language')}
                        <select
                            required
                            className={selectStyle}
                            value={language}
                            onChange={(event) => choose(event.target.value)}
                        >
                            <option value="">—</option>
                            {languageOptions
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
                        {t('Title')}
                        <Input
                            required
                            maxLength={200}
                            dir={directionOf(language)}
                            value={form.data.title}
                            onChange={(event) =>
                                form.setData('title', event.target.value)
                            }
                        />
                        <InputError message={errors.title} />
                    </label>
                    <label className="grid gap-1">
                        {t('Text')}
                        <textarea
                            required
                            maxLength={10000}
                            dir={directionOf(language)}
                            className={textareaStyle}
                            value={form.data.body}
                            onChange={(event) =>
                                form.setData('body', event.target.value)
                            }
                        />
                        <InputError message={errors.body} />
                    </label>
                    <InputError message={errors.status} />
                    <Button disabled={form.processing}>{t('Save')}</Button>
                </form>
            )}
            <ul className="max-w-3xl space-y-3">
                {rows.map((row) => (
                    <li key={row.locale_code} className="rounded-md border p-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <bdi dir="ltr" className="font-mono text-sm">
                                {row.locale_code}
                            </bdi>
                            {canManage && (
                                <div className="flex gap-2">
                                    <Button variant="outline" size="sm" asChild>
                                        <a
                                            href="#translation-editor"
                                            onClick={() =>
                                                choose(row.locale_code)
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
                                            ) {
                                                router.delete(
                                                    `${url}/${row.locale_code}`,
                                                    { preserveScroll: true },
                                                );
                                            }
                                        }}
                                    >
                                        {t('Remove')}
                                    </Button>
                                </div>
                            )}
                        </div>
                        <div dir={directionOf(row.locale_code)}>
                            <h3 className="font-medium">{row.title}</h3>
                            <p className="whitespace-pre-wrap">{row.body}</p>
                        </div>
                    </li>
                ))}
                {rows.length === 0 && <li>{t('No translations found.')}</li>}
            </ul>
        </section>
    );
}
