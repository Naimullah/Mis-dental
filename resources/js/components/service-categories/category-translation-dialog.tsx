import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

export type CategoryTranslationLocale = {
    code: string;
    english_name: string;
    native_name: string | null;
    is_active: boolean;
};

/** Table 42: one category's display name, one language at a time. */
export function CategoryTranslationDialog({
    category,
    locales,
    close,
}: {
    category: {
        id: number;
        code: string;
        name: string;
        translations?: { locale_code: string; display_name: string }[];
    };
    locales: CategoryTranslationLocale[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const find = (locale: string) =>
        category.translations?.find(
            ({ locale_code }) => locale_code === locale,
        );
    // A disabled language stays listed while it still has a name to remove.
    const available = locales.filter(
        (locale) => locale.is_active || find(locale.code),
    );
    const [code, setCode] = useState(available[0]?.code ?? '');
    const selected = find(code);
    const active = available.some(
        (locale) => locale.code === code && locale.is_active,
    );
    const form = useForm({ display_name: selected?.display_name ?? '' });
    const errors = form.errors as Record<string, string | undefined>;
    const url = `/platform/master-data/service-categories/${category.id}/translations/${encodeURIComponent(code)}`;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent dir={direction}>
                <DialogTitle>{t('Translations')}</DialogTitle>
                <DialogDescription>
                    <bdi dir="ltr">{category.code}</bdi> ·{' '}
                    <bdi>{category.name}</bdi>
                </DialogDescription>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (active && !form.processing) {
                            form.put(url, {
                                preserveScroll: true,
                                onSuccess: close,
                            });
                        }
                    }}
                >
                    <label className="grid gap-1">
                        {t('Language')}
                        <select
                            className="h-9 rounded-md border bg-background px-2"
                            value={code}
                            disabled={form.processing}
                            onChange={(event) => {
                                const next = event.currentTarget.value;
                                setCode(next);
                                form.setData(
                                    'display_name',
                                    find(next)?.display_name ?? '',
                                );
                                form.clearErrors();
                            }}
                        >
                            {available.map((locale) => (
                                <option key={locale.code} value={locale.code}>
                                    {locale.native_name ?? locale.english_name}{' '}
                                    ({locale.code})
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="grid gap-1">
                        {t('Display name')}
                        <Input
                            required
                            maxLength={160}
                            dir="auto"
                            value={form.data.display_name}
                            disabled={!active || form.processing}
                            onChange={(event) =>
                                form.setData(
                                    'display_name',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError
                        message={errors.display_name ?? errors.locale_code}
                    />
                    <div className="flex flex-wrap justify-end gap-2">
                        {selected && (
                            <Button
                                type="button"
                                variant="destructive"
                                disabled={form.processing}
                                onClick={() => {
                                    if (
                                        window.confirm(
                                            t('Remove this translation?'),
                                        )
                                    ) {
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
                        <Button
                            type="submit"
                            disabled={!active || form.processing}
                        >
                            {t('Save')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
