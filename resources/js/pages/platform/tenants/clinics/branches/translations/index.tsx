import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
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

type Locale = {
    code: string;
    english_name: string;
    native_name: string | null;
    is_active: boolean;
};
type Translation = {
    locale_code: string;
    display_name: string;
    public_description: string | null;
};

export default function BranchTranslationsIndex({
    clinic,
    branch,
    branchTranslationsUrl: url,
    translationLocales,
    branchTranslationRows,
    canManage,
}: {
    clinic: { id: number; name: string };
    branch: { id: number; name: string };
    branchTranslationsUrl: string;
    translationLocales: Locale[];
    branchTranslationRows: Translation[];
    canManage: boolean;
}) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Locale | null>(null);
    const [error, setError] = useState('');
    const find = (code: string) =>
        branchTranslationRows.find((row) => row.locale_code === code);

    function remove(locale: Locale) {
        if (!window.confirm(t('Remove this translation?'))) return;
        setError('');
        router.delete(`${url}/${encodeURIComponent(locale.code)}`, {
            preserveScroll: true,
            onError: (errors) => setError(Object.values(errors).join(' ')),
        });
    }

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Branch translations')} />
            <Link
                className="underline underline-offset-2"
                href={`/platform/tenants/clinics/${clinic.id}/branches`}
            >
                {t('Back to branches')}
            </Link>
            <Heading
                title={t('Branch translations')}
                description={`${clinic.name} / ${branch.name}`}
            />
            <InputError message={error} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {[
                                'Language',
                                'Display name',
                                'Public description',
                                ...(canManage ? ['Actions'] : []),
                            ].map((label) => (
                                <th
                                    scope="col"
                                    key={label}
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {translationLocales.map((locale) => {
                            const row = find(locale.code);

                            return (
                                <tr key={locale.code} className="border-t">
                                    <td className="p-3">
                                        <bdi>
                                            {locale.native_name ??
                                                locale.english_name}
                                        </bdi>{' '}
                                        (<bdi dir="ltr">{locale.code}</bdi>)
                                    </td>
                                    <td className="p-3">
                                        <bdi>{row?.display_name ?? '—'}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>
                                            {row?.public_description ?? '—'}
                                        </bdi>
                                    </td>
                                    {canManage && (
                                        <td className="p-3">
                                            <div className="flex flex-wrap gap-2">
                                                {locale.is_active && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setEditing(locale)
                                                        }
                                                    >
                                                        {t(
                                                            row
                                                                ? 'Edit'
                                                                : 'Add',
                                                        )}
                                                    </Button>
                                                )}
                                                {row && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            remove(locale)
                                                        }
                                                    >
                                                        {t('Remove')}
                                                    </Button>
                                                )}
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            );
                        })}
                        {translationLocales.length === 0 && (
                            <tr>
                                <td className="p-3" colSpan={canManage ? 4 : 3}>
                                    {t('No enabled languages.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {editing !== null && (
                <TranslationEditor
                    locale={editing}
                    row={find(editing.code) ?? null}
                    url={url}
                    close={() => setEditing(null)}
                />
            )}
        </div>
    );
}

function TranslationEditor({
    locale,
    row,
    url,
    close,
}: {
    locale: Locale;
    row: Translation | null;
    url: string;
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        display_name: row?.display_name ?? '',
        public_description: row?.public_description ?? '',
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !form.processing && close()}
        >
            <DialogContent dir={direction}>
                <DialogTitle>{t('Branch translations')}</DialogTitle>
                <DialogDescription>
                    <bdi>{locale.native_name ?? locale.english_name}</bdi> (
                    <bdi dir="ltr">{locale.code}</bdi>)
                </DialogDescription>
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (form.processing) return;
                        form.put(`${url}/${encodeURIComponent(locale.code)}`, {
                            preserveScroll: true,
                            onSuccess: close,
                        });
                    }}
                >
                    <label className="grid gap-1">
                        {t('Display name')}
                        <Input
                            required
                            maxLength={180}
                            dir="auto"
                            value={form.data.display_name}
                            onChange={(event) =>
                                form.setData(
                                    'display_name',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.display_name} />
                    <label className="grid gap-1">
                        {t('Public description')}
                        <textarea
                            className="rounded-md border bg-background p-2"
                            dir="auto"
                            rows={5}
                            maxLength={4000}
                            value={form.data.public_description}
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
                            errors.public_description ??
                            errors.locale_code ??
                            errors.status
                        }
                    />
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
