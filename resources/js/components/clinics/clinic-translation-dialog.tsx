import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CLINICS_URL } from '@/components/clinics/clinic-form-dialog';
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
import type { ClinicRow, ClinicTranslationLocale } from '@/types/clinic';

export function ClinicTranslationDialog({
    clinic,
    locales,
    close,
}: {
    clinic: ClinicRow;
    locales: ClinicTranslationLocale[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const translations = clinic.translations ?? [];
    const available = locales.filter(
        (locale) =>
            locale.is_active ||
            translations.some(
                (translation) => translation.locale_code === locale.code,
            ),
    );
    const [code, setCode] = useState(available[0]?.code ?? '');
    const find = (locale: string) =>
        translations.find(({ locale_code }) => locale_code === locale);
    const selected = find(code);
    const active = available.some(
        (locale) => locale.code === code && locale.is_active,
    );
    const form = useForm<{
        display_name: string;
        public_description: string;
        locale_code?: string;
        status?: string;
    }>({
        display_name: selected?.display_name ?? '',
        public_description: selected?.public_description ?? '',
    });
    const url = `${CLINICS_URL}/${clinic.id}/translations/${encodeURIComponent(code)}`;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent
                dir={direction}
                className="max-h-[90vh] overflow-y-auto"
            >
                <DialogTitle>{t('Translations')}</DialogTitle>
                <DialogDescription>
                    <bdi>{clinic.name}</bdi>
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
                                const translation = find(next);
                                setCode(next);
                                form.setData({
                                    display_name:
                                        translation?.display_name ?? '',
                                    public_description:
                                        translation?.public_description ?? '',
                                });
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
                    <InputError message={form.errors.display_name} />
                    <label className="grid gap-1">
                        {t('Public description')}
                        <textarea
                            className="rounded-md border bg-background p-2"
                            dir="auto"
                            rows={5}
                            maxLength={4000}
                            value={form.data.public_description}
                            disabled={!active || form.processing}
                            onChange={(event) =>
                                form.setData(
                                    'public_description',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError
                        message={
                            form.errors.public_description ??
                            form.errors.locale_code ??
                            form.errors.status
                        }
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
