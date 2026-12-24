import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { useTrans } from '@/lib/i18n';
import type {
    AreaRow,
    TranslationAbilities,
    TranslationLocale,
} from '@/types/administrative-area';

type Change =
    | { locale_code: string; action: 'create'; display_name: string }
    | {
          locale_code: string;
          action: 'update';
          display_name: string;
          expected_name: string;
      }
    | {
          locale_code: string;
          action: 'remove' | 'restore';
          expected_name: string;
      };

export function TranslationFields({
    area,
    locales,
    abilities,
    url,
}: {
    area: AreaRow;
    locales: TranslationLocale[];
    abilities: TranslationAbilities;
    url: string;
}) {
    const { t } = useTrans();
    const [names, setNames] = useState(area.translations ?? {});
    const [removed, setRemoved] = useState(area.removed_translations ?? {});
    const [draft, setDraft] = useState<Record<string, string>>({});
    const [selected, setSelected] = useState<Record<string, boolean>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [reload, setReload] = useState(false);

    if (!abilities.view) {
        return (
            <p role="alert" className="text-sm text-muted-foreground">
                {t('You do not have permission to view area translations.')}
            </p>
        );
    }

    const changes: Change[] = [];
    for (const { code } of locales) {
        const original = names[code];
        const value = draft[code];
        if (selected[code] && abilities.update && (original || removed[code])) {
            changes.push({
                locale_code: code,
                action: original ? 'remove' : 'restore',
                expected_name: original ?? removed[code],
            });
        } else if (
            value !== undefined &&
            original &&
            value !== original &&
            abilities.update
        ) {
            changes.push({
                locale_code: code,
                action: 'update',
                display_name: value,
                expected_name: original,
            });
        } else if (
            value?.trim() &&
            !original &&
            !removed[code] &&
            abilities.create
        ) {
            changes.push({
                locale_code: code,
                action: 'create',
                display_name: value,
            });
        }
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        if (!changes.length || saving || reload) return;
        setErrors({});
        setSaving(true);
        router.put(
            url,
            { translations: changes },
            {
                preserveScroll: true,
                onError: (messages) => {
                    const mapped: Record<string, string> = {};
                    for (const [field, message] of Object.entries(messages)) {
                        const index = field.match(/^translations\.(\d+)/)?.[1];
                        const code =
                            index === undefined
                                ? undefined
                                : changes[Number(index)]?.locale_code;
                        mapped[code ?? '_form'] = message;
                    }
                    setErrors(mapped);
                },
                onSuccess: (page) => {
                    const list = page.props.areas as { data: AreaRow[] } | null;
                    const current = list?.data.find(
                        (row) => row.id === area.id,
                    );
                    if (current?.translations) {
                        setNames(current.translations);
                        setRemoved(current.removed_translations ?? {});
                    } else {
                        // A change can remove the area from a filtered result.
                        setReload(true);
                    }
                    setDraft({});
                    setSelected({});
                },
                onFinish: () => setSaving(false),
            },
        );
    }

    return (
        <form
            onSubmit={submit}
            className="flex flex-col gap-3"
            aria-busy={saving}
        >
            <Separator />
            <h3 className="text-sm font-medium">{t('Translations')}</h3>
            <p className="text-xs text-muted-foreground">
                {t(
                    'Missing names use the default language or the canonical name.',
                )}
            </p>
            {locales.length === 0 && (
                <p role="status">{t('No enabled languages are available.')}</p>
            )}
            {reload && (
                <p role="status">
                    {t('Reopen the area to see the saved names.')}
                </p>
            )}
            {!reload &&
                locales.map((locale) => {
                    const code = locale.code;
                    const archived = !!removed[code];
                    const existing = !!names[code];
                    const editable = existing
                        ? abilities.update
                        : abilities.create;
                    return (
                        <div key={code} className="grid gap-1">
                            <div className="flex items-center justify-between gap-2">
                                <Label htmlFor={`area-translation-${code}`}>
                                    <bdi dir="ltr" className="font-mono">
                                        {code}
                                    </bdi>{' '}
                                    <bdi>
                                        {locale.native_name ??
                                            locale.english_name}
                                    </bdi>
                                </Label>
                                {abilities.update && (existing || archived) && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        aria-pressed={!!selected[code]}
                                        disabled={saving}
                                        onClick={() => {
                                            setSelected({
                                                ...selected,
                                                [code]: !selected[code],
                                            });
                                            setErrors({});
                                        }}
                                    >
                                        {selected[code]
                                            ? t('Undo')
                                            : archived
                                              ? t('Restore')
                                              : t('Remove')}
                                    </Button>
                                )}
                            </div>
                            <Input
                                id={`area-translation-${code}`}
                                dir={
                                    locale.text_direction === 'RTL'
                                        ? 'rtl'
                                        : 'ltr'
                                }
                                lang={code}
                                value={
                                    archived
                                        ? removed[code]
                                        : (draft[code] ?? names[code] ?? '')
                                }
                                readOnly={
                                    !editable ||
                                    archived ||
                                    !!selected[code] ||
                                    saving
                                }
                                maxLength={180}
                                aria-invalid={!!errors[code]}
                                onChange={(event) => {
                                    setDraft({
                                        ...draft,
                                        [code]: event.target.value,
                                    });
                                    setErrors({ ...errors, [code]: '' });
                                }}
                            />
                            {selected[code] ? (
                                <p className="text-sm" role="status">
                                    {archived
                                        ? t('Will be restored on save.')
                                        : t('Will be removed on save.')}
                                </p>
                            ) : (
                                archived && (
                                    <p className="text-sm text-muted-foreground">
                                        {t('Removed')}
                                    </p>
                                )
                            )}
                            <InputError message={errors[code]} />
                        </div>
                    );
                })}
            <InputError message={errors._form} />
            {!reload &&
                locales.length > 0 &&
                (abilities.create || abilities.update) && (
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={!changes.length || saving}
                    >
                        {saving
                            ? t('Saving translations…')
                            : t('Save translations')}
                    </Button>
                )}
        </form>
    );
}
