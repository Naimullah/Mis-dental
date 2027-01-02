import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const textareaStyle = 'min-h-32 rounded-md border bg-background p-3 text-sm';

type Translation = { locale_code: string; title: string | null; body: string | null };
type LocaleOption = {
    code: string;
    english_name: string;
    text_direction: string;
    available: boolean;
};

type EditorProps = {
    url: string;
    rows: Translation[];
    languageOptions: LocaleOption[];
    abilities: Record<'view' | 'create' | 'update' | 'remove' | 'restore', boolean>;
    readOnly: boolean;
};

export type TranslationEditor = Omit<EditorProps, 'rows' | 'url'> & {
    byPost: Record<number, Translation[]>;
};

export default function AnnouncementTranslations({
    clinic, backUrl, original, ...editor
}: EditorProps & {
    clinic: { id: number; name: string };
    backUrl: string;
    original: { title: string; body: string };
}) {
    const { t, direction } = useTrans();
    return (
        <section dir={direction} className="module-index">
            <Head title={t('Announcement translations')} />
            <Link className="underline underline-offset-2" href={backUrl}>
                {t('Back to announcements')}
            </Link>
            <Heading title={t('Announcement translations')} description={clinic.name} />
            <div className="max-w-3xl rounded-md border p-4 wrap-anywhere">
                <h2 className="font-medium"><bdi>{original.title}</bdi></h2>
                <p dir="auto" className="whitespace-pre-wrap">{original.body}</p>
            </div>
            <TranslationFields {...editor} />
        </section>
    );
}

export function TranslationFields({ url, rows, languageOptions, abilities, readOnly }: EditorProps) {
    const { t, direction } = useTrans();
    const [language, setLanguage] = useState('');
    const [editing, setEditing] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const form = useForm({ title: '', body: '' });
    const errors: Record<string, string | undefined> = form.errors;
    const pending = busy || form.processing;
    const active = languageOptions.filter((option) => option.available);
    const unused = active.filter((option) => !rows.some((row) => row.locale_code === option.code));
    const directionOf = (code: string) =>
        languageOptions.find((option) => option.code === code)?.text_direction.toLowerCase() === 'rtl'
            ? 'rtl' : 'ltr';

    function choose(code: string, row?: Translation) {
        setLanguage(code);
        setEditing(Boolean(row));
        setError('');
        form.clearErrors();
        form.setData({ title: row?.title ?? '', body: row?.body ?? '' });
    }

    function change(code: string, restore: boolean) {
        const path = url + '/' + code;
        const options = {
            preserveScroll: true,
            onStart: () => { setBusy(true); setError(''); },
            onSuccess: () => { if (language === code) choose(''); },
            onError: (messages: Record<string, string>) => setError(Object.values(messages).join(' ')),
            onFinish: () => setBusy(false),
        };
        if (restore) {
            router.patch(path + '/restore', {}, options);
        } else if (window.confirm(t('Remove this translation?'))) {
            router.delete(path, options);
        }
    }

    if (!abilities.view) return null;

    return (
        <section dir={direction} className="max-w-3xl space-y-3" aria-busy={pending}>
            <h2 className="font-medium">{t('Translations')}</h2>
            <p className="text-sm text-muted-foreground">
                {t('If a reader’s language is unavailable, the clinic default is tried before the original text.')}
            </p>
            {pending && <p role="status">{t('Loading...')}</p>}
            {error && <p role="alert" className="text-destructive">{error}</p>}
            {!readOnly && (editing ? abilities.update : abilities.create && unused.length > 0) && (
                <form id="translation-editor" className="space-y-3 rounded-md border p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = { preserveScroll: true, onSuccess: () => choose('') };
                        const path = url + '/' + language;
                        if (editing) form.put(path, options);
                        else form.post(path, options);
                    }}>
                    <label className="grid gap-1">
                        {t('Language')}
                        <select required disabled={pending || editing} className={selectStyle}
                            value={language} onChange={(event) => choose(event.target.value)}>
                            <option value="">—</option>
                            {(editing ? active : unused).map((option) => (
                                <option key={option.code} value={option.code}>{option.english_name}</option>
                            ))}
                        </select>
                        <InputError message={errors.locale_code} />
                    </label>
                    <label className="grid gap-1">
                        {t('Title')}
                        <Input required maxLength={200} dir={directionOf(language)}
                            value={form.data.title} onChange={(event) => form.setData('title', event.target.value)} />
                        <InputError message={errors.title} />
                    </label>
                    <label className="grid gap-1">
                        {t('Text')}
                        <textarea required maxLength={10000} dir={directionOf(language)}
                            className={textareaStyle} value={form.data.body}
                            onChange={(event) => form.setData('body', event.target.value)} />
                        <InputError message={errors.body} />
                    </label>
                    <InputError message={errors.status} />
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={pending || !language}>{t('Save')}</Button>
                        {editing && <Button type="button" disabled={pending} variant="outline"
                            onClick={() => choose('')}>{t('Cancel')}</Button>}
                    </div>
                </form>
            )}
            <ul className="space-y-3">
                {rows.map((row) => {
                    const code = row.locale_code;
                    const removed = row.title === null;
                    const available = active.some((option) => option.code === code);
                    return (
                        <li key={code} className="space-y-2 rounded-md border p-4 wrap-anywhere">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <bdi dir="ltr" className="font-mono text-sm">{code}</bdi>
                                {removed && <span className="text-muted-foreground">{t('Removed')}</span>}
                                {!readOnly && <div className="flex flex-wrap gap-2">
                                    {removed && available && abilities.restore && (
                                        <Button size="sm" disabled={pending} onClick={() => change(code, true)}>{t('Restore')}</Button>
                                    )}
                                    {!removed && available && abilities.update && (
                                        <Button variant="outline" size="sm" disabled={pending} onClick={() => {
                                            choose(code, row);
                                            requestAnimationFrame(() => document.querySelector<HTMLInputElement>('#translation-editor input')?.focus());
                                        }}>{t('Edit')}</Button>
                                    )}
                                    {!removed && abilities.remove && (
                                        <Button variant="outline" size="sm" disabled={pending}
                                            onClick={() => change(code, false)}>{t('Remove')}</Button>
                                    )}
                                </div>}
                            </div>
                            {!removed && <div dir={directionOf(code)}>
                                <h3 className="font-medium">{row.title}</h3>
                                <p className="whitespace-pre-wrap">{row.body}</p>
                            </div>}
                        </li>
                    );
                })}
                {rows.length === 0 && <li>{t('No translations found.')}</li>}
            </ul>
        </section>
    );
}
