import { Head, router, setLayoutProps, useForm } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import {
    DentalTranslationDialog,
    type ToothTranslationLocale,
} from '@/components/teeth/tooth-translation-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';
import type { ToothNumberingSystemRow } from '@/types/tooth-numbering';

const URL = '/platform/master-data/tooth-numbering-systems';

export default function ToothNumberingSystemsIndex({
    systems,
    canManage,
    canTranslate = false,
    translationLocales = [],
}: {
    systems: ToothNumberingSystemRow[];
    canManage: boolean;
    canTranslate?: boolean;
    translationLocales?: ToothTranslationLocale[];
}) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<ToothNumberingSystemRow | null>(
        null,
    );
    const [toggling, setToggling] = useState<ToothNumberingSystemRow | null>(
        null,
    );
    const [toggleError, setToggleError] = useState('');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        setLayoutProps({
            breadcrumbs: [
                { title: t('Master data'), href: URL },
                { title: t('Tooth numbering systems'), href: URL },
            ],
        });
    }, [t]);

    const confirmToggle = () => {
        if (!toggling) {
            return;
        }

        setBusy(true);
        setToggleError('');
        router.patch(
            `${URL}/${toggling.code}/status`,
            { is_active: !toggling.is_active },
            {
                preserveScroll: true,
                onSuccess: () => setToggling(null),
                onError: (errors) =>
                    setToggleError(Object.values(errors).join(' ')),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <>
            <Head title={t('Tooth numbering systems')} />

            <div className="flex flex-col gap-4 p-4">
                <Heading
                    title={t('Tooth numbering systems')}
                    description={t(
                        'FDI is the default. Turning a system off removes it from the numbering choices; teeth are always stored with their FDI code.',
                    )}
                />

                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                <th className="px-3 py-2 text-start font-medium">
                                    {t('Code')}
                                </th>
                                <th className="px-3 py-2 text-start font-medium">
                                    {t('Name')}
                                </th>
                                <th className="px-3 py-2 text-start font-medium">
                                    {t('Status')}
                                </th>
                                {(canManage || canTranslate) && (
                                    <th className="px-3 py-2 text-start font-medium">
                                        {t('Actions')}
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {systems.map((system) => (
                                <tr
                                    key={system.code}
                                    className="border-t align-top"
                                >
                                    <td
                                        className="px-3 py-2 font-mono"
                                        dir="ltr"
                                    >
                                        {system.code}
                                    </td>
                                    <td className="px-3 py-2">
                                        <bdi>
                                            {system.localized_name ??
                                                system.name}
                                        </bdi>
                                        {system.is_default && (
                                            <Badge
                                                className="ms-2"
                                                variant="outline"
                                            >
                                                {t('Default')}
                                            </Badge>
                                        )}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge
                                            variant={
                                                system.is_active
                                                    ? 'default'
                                                    : 'secondary'
                                            }
                                        >
                                            {system.is_active
                                                ? t('Active')
                                                : t('Inactive')}
                                        </Badge>
                                    </td>
                                    {(canManage || canTranslate) && (
                                        <td className="px-3 py-2">
                                            <div className="flex flex-wrap gap-2">
                                                {canManage && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setEditing(system)
                                                        }
                                                    >
                                                        <Pencil aria-hidden />
                                                        {t('Edit')}
                                                    </Button>
                                                )}
                                                {canTranslate && (
                                                    <DentalTranslationDialog
                                                        translationsUrl={`${URL}/${system.code}/translations`}
                                                        canonicalName={
                                                            system.name
                                                        }
                                                        locales={
                                                            translationLocales
                                                        }
                                                        translations={
                                                            system.translations ??
                                                            []
                                                        }
                                                    />
                                                )}
                                                {canManage &&
                                                    !system.is_default &&
                                                    (system.is_active ||
                                                        system.has_mapping) && (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() => {
                                                                setToggleError(
                                                                    '',
                                                                );
                                                                setToggling(
                                                                    system,
                                                                );
                                                            }}
                                                        >
                                                            {system.is_active
                                                                ? t('Turn off')
                                                                : t('Turn on')}
                                                        </Button>
                                                    )}
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            {canManage && (
                <RenameDialog
                    key={editing ? `edit-${editing.code}` : 'edit-closed'}
                    system={editing}
                    onClose={() => setEditing(null)}
                />
            )}

            <Dialog
                open={toggling !== null}
                onOpenChange={(open) => !open && !busy && setToggling(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {toggling?.is_active ? t('Turn off') : t('Turn on')}
                        </DialogTitle>
                        <DialogDescription>
                            {toggling?.is_active
                                ? t(
                                      'Users will no longer be able to choose :code. Saved teeth are not affected.',
                                      {
                                          code: toggling.code,
                                      },
                                  )
                                : t(
                                      'Users will be able to choose :code to view tooth numbers.',
                                      {
                                          code: toggling?.code ?? '',
                                      },
                                  )}
                        </DialogDescription>
                    </DialogHeader>
                    <InputError message={toggleError} />
                    <DialogFooter>
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => setToggling(null)}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button disabled={busy} onClick={confirmToggle}>
                            {t('Confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

function RenameDialog({
    system,
    onClose,
}: {
    system: ToothNumberingSystemRow | null;
    onClose: () => void;
}) {
    const { t } = useTrans();
    const form = useForm({ name: system?.name ?? '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (system) {
            form.put(`${URL}/${system.code}`, {
                preserveScroll: true,
                onSuccess: onClose,
            });
        }
    };

    return (
        <Dialog
            open={system !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent>
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {t('Edit tooth numbering system')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('The code cannot be changed.')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="numbering-name">{t('Name')}</Label>
                        <Input
                            id="numbering-name"
                            dir="auto"
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            maxLength={120}
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
