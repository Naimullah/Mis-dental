import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/lib/i18n';
import type { BranchLegalEntity, BranchRow, CodeName } from '@/types/branch';

const NONE = '__none__';

/** Add a branch (always as a draft) or edit its details. Code, status and main flag are not edited here. */
export function BranchFormDialog({
    clinicId,
    branch = null,
    countryOptions,
    currencyOptions,
    languageOptions,
    canChangeDefault = true,
    timeZoneOptions,
    legalEntityOptions,
    open,
    onOpenChange,
}: {
    clinicId: number;
    branch?: BranchRow | null;
    countryOptions: CodeName[];
    currencyOptions: CodeName[];
    languageOptions: CodeName[];
    canChangeDefault?: boolean;
    timeZoneOptions: string[];
    legalEntityOptions: BranchLegalEntity[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const isEdit = branch !== null;
    const url = `/platform/tenants/clinics/${clinicId}/branches`;
    const currentEntity = String(branch?.legal_entity_id ?? '');
    const form = useForm({
        code: branch?.code ?? '',
        name: branch?.name ?? '',
        country_iso2: branch?.country_iso2 ?? '',
        time_zone: branch?.time_zone ?? '',
        currency_code: branch?.currency_code ?? '',
        default_locale_code: branch?.default_locale_code ?? '',
        opened_on: branch?.opened_on ?? '',
        legal_entity_id: currentEntity,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        };

        if (isEdit) {
            // The code is permanent, so it is never sent when editing.
            form.transform(({ code: _code, legal_entity_id, ...rest }) => ({
                ...rest,
                ...(legal_entity_id !== currentEntity
                    ? { legal_entity_id }
                    : {}),
            }));
            form.put(`${url}/${branch.id}`, options);
        } else {
            form.transform((data) => data);
            form.post(url, options);
        }
    };

    const select = (
        id: string,
        field: 'country_iso2' | 'currency_code' | 'default_locale_code',
        label: string,
        options: CodeName[],
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select
                disabled={field === 'default_locale_code' && !canChangeDefault}
                value={form.data[field] === '' ? NONE : form.data[field]}
                onValueChange={(value) =>
                    form.setData(field, value === NONE ? '' : value)
                }
            >
                <SelectTrigger id={id} className="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={NONE}>{t('Not set')}</SelectItem>
                    {options.map((option) => (
                        <SelectItem key={option.code} value={option.code}>
                            {option.name} ({option.code})
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <InputError message={form.errors[field]} />
        </div>
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {isEdit ? t('Edit branch') : t('Add branch')}
                        </DialogTitle>
                        <DialogDescription>
                            {isEdit
                                ? t(
                                      'The branch code cannot be changed. Use the status actions to activate, suspend or close.',
                                  )
                                : t(
                                      'New branches start as drafts. An active branch needs a registered legal entity, country, time zone, currency and language.',
                                  )}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="branch-code">{t('Code')}</Label>
                        <Input
                            id="branch-code"
                            dir="ltr"
                            className="font-mono uppercase"
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData(
                                    'code',
                                    event.target.value.toUpperCase(),
                                )
                            }
                            maxLength={32}
                            placeholder="MAIN"
                            disabled={isEdit}
                            required={!isEdit}
                            autoComplete="off"
                        />
                        {!isEdit && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Upper-case letters, digits or hyphens. Unique within the clinic and permanent.',
                                )}
                            </p>
                        )}
                        <InputError message={form.errors.code} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="branch-name">{t('Name')}</Label>
                        <Input
                            id="branch-name"
                            dir="auto"
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            maxLength={160}
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="branch-legal-entity">
                            {t('Legal entity')}
                        </Label>
                        <select
                            id="branch-legal-entity"
                            className="h-9 rounded-md border bg-background px-2"
                            value={form.data.legal_entity_id}
                            onChange={(event) =>
                                form.setData(
                                    'legal_entity_id',
                                    event.currentTarget.value,
                                )
                            }
                        >
                            <option
                                value=""
                                disabled={
                                    branch?.status === 'active' &&
                                    currentEntity !== ''
                                }
                            >
                                {t('Not set')}
                            </option>
                            {currentEntity &&
                                !legalEntityOptions.some(
                                    ({ id }) => String(id) === currentEntity,
                                ) && (
                                    <option value={currentEntity} disabled>
                                        {branch?.legal_entity_name}
                                    </option>
                                )}
                            {legalEntityOptions.map(({ id, legal_name }) => (
                                <option key={id} value={id}>
                                    {legal_name}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.legal_entity_id} />
                    </div>

                    {select(
                        'branch-country',
                        'country_iso2',
                        t('Country'),
                        countryOptions,
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor="branch-time-zone">
                            {t('Time zone')}
                        </Label>
                        <Input
                            id="branch-time-zone"
                            dir="ltr"
                            list="branch-time-zones"
                            value={form.data.time_zone}
                            onChange={(event) =>
                                form.setData('time_zone', event.target.value)
                            }
                            maxLength={64}
                            placeholder="Asia/Kabul"
                            autoComplete="off"
                        />
                        <datalist id="branch-time-zones">
                            {timeZoneOptions.map((zone) => (
                                <option key={zone} value={zone} />
                            ))}
                        </datalist>
                        <InputError message={form.errors.time_zone} />
                    </div>

                    {select(
                        'branch-currency',
                        'currency_code',
                        t('Currency'),
                        currencyOptions,
                    )}
                    {select(
                        'branch-locale',
                        'default_locale_code',
                        t('Default language'),
                        languageOptions,
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor="branch-opened-on">
                            {t('Opened on')}
                        </Label>
                        <Input
                            id="branch-opened-on"
                            type="date"
                            dir="ltr"
                            value={form.data.opened_on}
                            onChange={(event) =>
                                form.setData('opened_on', event.target.value)
                            }
                        />
                        <InputError message={form.errors.opened_on} />
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {isEdit ? t('Save') : t('Create')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
