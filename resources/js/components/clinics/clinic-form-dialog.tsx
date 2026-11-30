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
import type { ClinicRow, LanguageOption, Option } from '@/types/clinic';

export const CLINICS_URL = '/platform/tenants/clinics';

/** Add a clinic (always as a draft) or edit its details. Code and status are not edited here. */
export function ClinicFormDialog({
    clinic = null,
    facilityTypeOptions,
    ownershipTypeOptions,
    languageOptions,
    canChangeDefault = true,
    open,
    onOpenChange,
}: {
    clinic?: ClinicRow | null;
    facilityTypeOptions: Option[];
    ownershipTypeOptions: Option[];
    languageOptions: LanguageOption[];
    canChangeDefault?: boolean;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const isEdit = clinic !== null;
    const form = useForm({
        code: clinic?.code ?? '',
        name: clinic?.name ?? '',
        short_name: clinic?.short_name ?? '',
        facility_type: clinic?.facility_type ?? '',
        ownership_type: clinic?.ownership_type ?? '',
        default_locale_code: clinic?.default_locale_code ?? '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        };

        if (isEdit) {
            // The code is permanent, so it is never sent when editing.
            form.transform((data) => ({
                name: data.name,
                short_name: data.short_name,
                facility_type: data.facility_type,
                ownership_type: data.ownership_type,
                default_locale_code: data.default_locale_code,
            }));
            form.put(`${CLINICS_URL}/${clinic.id}`, options);
        } else {
            form.transform((data) => data);
            form.post(CLINICS_URL, options);
        }
    };

    const select = (
        id: string,
        field: 'facility_type' | 'ownership_type' | 'default_locale_code',
        label: string,
        options: { value: string; label: string }[],
        placeholder: string,
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select
                disabled={field === 'default_locale_code' && !canChangeDefault}
                value={form.data[field] === '' ? undefined : form.data[field]}
                onValueChange={(value) => form.setData(field, value)}
            >
                <SelectTrigger id={id} className="w-full">
                    <SelectValue placeholder={placeholder} />
                </SelectTrigger>
                <SelectContent>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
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
                            {isEdit ? t('Edit clinic') : t('Add clinic')}
                        </DialogTitle>
                        <DialogDescription>
                            {isEdit
                                ? t(
                                      'The clinic code cannot be changed. Use the status actions to activate, suspend or close.',
                                  )
                                : t(
                                      'New clinics start as drafts. A clinic can be activated once its main branch exists.',
                                  )}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="clinic-code">{t('Code')}</Label>
                        <Input
                            id="clinic-code"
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
                            placeholder="KBL-SMILE"
                            disabled={isEdit}
                            required={!isEdit}
                            autoComplete="off"
                        />
                        {!isEdit && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Upper-case letters, digits or hyphens. Unique and permanent.',
                                )}
                            </p>
                        )}
                        <InputError message={form.errors.code} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="clinic-name">{t('Name')}</Label>
                        <Input
                            id="clinic-name"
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
                        <Label htmlFor="clinic-short-name">
                            {t('Short name')}
                        </Label>
                        <Input
                            id="clinic-short-name"
                            dir="auto"
                            value={form.data.short_name}
                            onChange={(event) =>
                                form.setData('short_name', event.target.value)
                            }
                            maxLength={80}
                        />
                        <InputError message={form.errors.short_name} />
                    </div>

                    {select(
                        'clinic-facility-type',
                        'facility_type',
                        t('Facility type'),
                        facilityTypeOptions,
                        t('Choose a facility type'),
                    )}
                    {select(
                        'clinic-ownership-type',
                        'ownership_type',
                        t('Ownership'),
                        ownershipTypeOptions,
                        t('Choose an ownership type'),
                    )}
                    {select(
                        'clinic-default-locale',
                        'default_locale_code',
                        t('Default language'),
                        languageOptions.map((language) => ({
                            value: language.code,
                            label: `${language.name} (${language.code})`,
                        })),
                        t('Choose a language'),
                    )}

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
