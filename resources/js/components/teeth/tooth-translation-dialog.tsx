import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

export type ToothTranslationLocale = {
    code: string;
    english_name: string;
    native_name: string | null;
    is_active: boolean;
};

export type ToothTranslation = {
    locale_code: string;
    display_name: string;
};

type Props = {
    translationsUrl: string;
    canonicalName: string;
    locales: ToothTranslationLocale[];
    translations: ToothTranslation[];
    maxLength?: number;
};

export function DentalTranslationDialog(props: Props) {
    const { t, direction } = useTrans();
    const [open, setOpen] = useState(false);
    const available = props.locales.filter(
        (locale) =>
            locale.is_active ||
            props.translations.some((item) => item.locale_code === locale.code),
    );

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={!available.length}
                >
                    {t('Translations')}
                </Button>
            </DialogTrigger>
            {open && (
                <DialogContent dir={direction}>
                    <DialogTitle>{t('Translations')}</DialogTitle>
                    <DialogDescription>
                        <bdi>{props.canonicalName}</bdi>
                    </DialogDescription>
                    <TranslationForm
                        {...props}
                        locales={available}
                        close={() => setOpen(false)}
                    />
                </DialogContent>
            )}
        </Dialog>
    );
}

function TranslationForm({
    translationsUrl,
    locales,
    translations,
    maxLength = 120,
    close,
}: Props & { close: () => void }) {
    const { t } = useTrans();
    const [code, setCode] = useState(locales[0]?.code ?? '');
    const existingName = (localeCode: string) =>
        translations.find((item) => item.locale_code === localeCode)
            ?.display_name;
    const form = useForm<{ display_name: string; locale_code?: string; expected_name?: string }>({
        display_name: existingName(code) ?? '',
    });
    const active = locales.some(
        (locale) => locale.code === code && locale.is_active,
    );
    const url = `${translationsUrl}/${encodeURIComponent(code)}`;
    const error = form.errors.display_name ?? form.errors.locale_code;

    return (
        <form
            className="grid gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                if (active) {
                    form.transform(data => ({ ...data, expected_name: existingName(code) ?? '' }));
                    form.put(url, { preserveScroll: true, onSuccess: close });
                }
            }}
        >
            <label className="grid gap-1">
                {t('Language')}
                <select
                    value={code}
                    disabled={form.processing}
                    className="h-9 rounded-md border bg-background px-2"
                    onChange={(event) => {
                        const selected = event.currentTarget.value;
                        setCode(selected);
                        form.setData(
                            'display_name',
                            existingName(selected) ?? '',
                        );
                        form.clearErrors();
                    }}
                >
                    {locales.map((locale) => (
                        <option value={locale.code} key={locale.code}>
                            {locale.native_name ?? locale.english_name} (
                            {locale.code})
                        </option>
                    ))}
                </select>
            </label>
            <label className="grid gap-1">
                {t('Display name')}
                <Input
                    dir="auto"
                    required
                    maxLength={maxLength}
                    value={form.data.display_name}
                    onChange={(event) =>
                        form.setData('display_name', event.target.value)
                    }
                    disabled={!active || form.processing}
                    aria-invalid={Boolean(error)}
                />
            </label>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            <div className="flex flex-wrap justify-end gap-2">
                {existingName(code) !== undefined && (
                    <Button
                        type="button"
                        variant="destructive"
                        disabled={form.processing}
                        onClick={() => {
                            if (window.confirm(t('Remove this translation?'))) {
                                form.delete(url, {
                                    preserveScroll: true,
                                    onSuccess: close,
                                });
                            }
                        }}
                    >
                        {t('Remove')}
                    </Button>
                )}
                <Button type="submit" disabled={!active || form.processing}>
                    {t('Save')}
                </Button>
            </div>
        </form>
    );
}
