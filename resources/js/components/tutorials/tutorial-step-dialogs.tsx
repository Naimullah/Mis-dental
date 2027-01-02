import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import type {
    RoleOption,
    TutorialLanguageOption,
    TutorialStepRow,
} from '@/types/tutorial';

export const TUTORIAL_STEPS_URL = '/platform/tenants/tutorial-steps';

const EVERYONE = '__everyone__';
const textareaClass =
    'w-full rounded-md border border-input bg-background px-3 py-2 text-sm';

function AudienceSelect({
    id,
    value,
    roles,
    onChange,
}: {
    id: string;
    value: string;
    roles: RoleOption[];
    onChange: (value: string) => void;
}) {
    const { t } = useTrans();

    return (
        <Select
            value={value === '' ? EVERYONE : value}
            onValueChange={(next) => onChange(next === EVERYONE ? '' : next)}
        >
            <SelectTrigger id={id} className="w-full">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={EVERYONE}>{t('Everyone')}</SelectItem>
                {roles.map((role) => (
                    <SelectItem key={role.code} value={role.code}>
                        {role.name} ({role.code})
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

/** Add a step with its first language. */
export function AddStepDialog({
    languages,
    roles,
    open,
    onOpenChange,
}: {
    languages: TutorialLanguageOption[];
    roles: RoleOption[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTrans();
    const form = useForm({
        step_code: '',
        locale_code: languages[0]?.code ?? '',
        title: '',
        description: '',
        sort_order: '0',
        applies_to_role: '',
        is_active: true,
    });
    const dir =
        languages.find((language) => language.code === form.data.locale_code)
            ?.direction ?? 'ltr';

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(TUTORIAL_STEPS_URL, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form aria-busy={form.processing} onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Add tutorial step')}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'Write the step in one language; add other languages afterwards.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="step-code">{t('Step code')}</Label>
                        <Input
                            id="step-code"
                            dir="ltr"
                            className="font-mono"
                            value={form.data.step_code}
                            onChange={(event) =>
                                form.setData(
                                    'step_code',
                                    event.target.value.toLowerCase(),
                                )
                            }
                            maxLength={40}
                            placeholder="clinic.add_branch"
                            required
                            autoComplete="off"
                        />
                        <InputError message={form.errors.step_code} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="step-language">{t('Language')}</Label>
                        <Select
                            value={form.data.locale_code || undefined}
                            onValueChange={(value) =>
                                form.setData('locale_code', value)
                            }
                        >
                            <SelectTrigger
                                id="step-language"
                                className="w-full"
                            >
                                <SelectValue
                                    placeholder={t('Choose a language')}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                {languages.map((language) => (
                                    <SelectItem
                                        key={language.code}
                                        value={language.code}
                                    >
                                        {language.name} ({language.code})
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.locale_code} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="step-title">{t('Title')}</Label>
                        <Input
                            id="step-title"
                            dir={dir}
                            value={form.data.title}
                            onChange={(event) =>
                                form.setData('title', event.target.value)
                            }
                            maxLength={180}
                            required
                        />
                        <InputError message={form.errors.title} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="step-description">
                            {t('Description')}
                        </Label>
                        <textarea
                            id="step-description"
                            required
                            className={textareaClass}
                            dir={dir}
                            rows={4}
                            maxLength={4000}
                            value={form.data.description}
                            onChange={(event) =>
                                form.setData('description', event.target.value)
                            }
                        />
                        <InputError message={form.errors.description} />
                    </div>
                    <SettingsFields
                        data={form.data}
                        errors={form.errors}
                        roles={roles}
                        setData={(field, value) =>
                            form.setData(field, value as never)
                        }
                    />
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Create')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

type Settings = {
    sort_order: string;
    applies_to_role: string;
    is_active: boolean;
};

function SettingsFields({
    data,
    errors,
    roles,
    setData,
}: {
    data: Settings;
    errors: Partial<Record<string, string>>;
    roles: RoleOption[];
    setData: (field: keyof Settings, value: string | boolean) => void;
}) {
    const { t } = useTrans();

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor="step-order">{t('Order')}</Label>
                <Input
                    id="step-order"
                    type="number"
                    dir="ltr"
                    min={0}
                    max={9999}
                    value={data.sort_order}
                    onChange={(event) =>
                        setData('sort_order', event.target.value)
                    }
                    required
                />
                <InputError message={errors.sort_order} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="step-audience">{t('Shown to')}</Label>
                <AudienceSelect
                    id="step-audience"
                    value={data.applies_to_role}
                    roles={roles}
                    onChange={(value) => setData('applies_to_role', value)}
                />
                <InputError message={errors.applies_to_role} />
            </div>
            <div className="flex items-center gap-2">
                <Checkbox
                    id="step-active"
                    checked={data.is_active}
                    onCheckedChange={(checked) =>
                        setData('is_active', checked === true)
                    }
                />
                <Label htmlFor="step-active">{t('Active')}</Label>
            </div>
        </>
    );
}

/** Change order, audience and active state for every language of a step. */
export function StepSettingsDialog({
    step,
    roles,
    onClose,
}: {
    step: TutorialStepRow;
    roles: RoleOption[];
    onClose: () => void;
}) {
    const { t } = useTrans();
    const form = useForm<Settings>({
        sort_order: String(step.sort_order),
        applies_to_role: step.applies_to_role ?? '',
        is_active: step.is_active,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(`${TUTORIAL_STEPS_URL}/${step.step_code}`, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Step settings')}</DialogTitle>
                        <DialogDescription>
                            <bdi dir="ltr">{step.step_code}</bdi> ·{' '}
                            {t('These settings apply to every language.')}
                        </DialogDescription>
                    </DialogHeader>
                    <SettingsFields
                        data={form.data}
                        errors={form.errors}
                        roles={roles}
                        setData={(field, value) =>
                            form.setData(field, value as never)
                        }
                    />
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

/** Add or edit the step's text in each active language, one language at a time. */
export function StepLanguagesDialog({
    canUpdate,
    step,
    languages,
    onClose,
}: {
    canUpdate: boolean;
    step: TutorialStepRow;
    languages: TutorialLanguageOption[];
    onClose: () => void;
}) {
    const { t } = useTrans();
    const [code, setCode] = useState(
        languages[0]?.code ?? '',
    );
    const language = languages.find((item) => item.code === code);
    const existing = step.languages.find((item) => item.locale_code === code);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('Languages')}</DialogTitle>
                    <DialogDescription>
                        <bdi dir="ltr">{step.step_code}</bdi>
                    </DialogDescription>
                </DialogHeader>
                <div className="flex flex-wrap gap-2">
                    {languages.map((item) => {
                        const written = step.languages.some(
                            (row) => row.locale_code === item.code,
                        );

                        return (
                            <Button
                                key={item.code}
                                type="button"
                                size="sm"
                                variant={
                                    item.code === code ? 'default' : 'outline'
                                }
                                aria-pressed={item.code === code}
                                onClick={() => setCode(item.code)}
                            >
                                {item.name}
                                {!written && ` · ${t('Missing')}`}
                            </Button>
                        );
                    })}
                </div>
                {language && existing && !canUpdate ? (
                    <article dir={language.direction} lang={language.code} className="break-words">
                        <h3 className="font-semibold">{existing.title}</h3>
                        <p className="whitespace-pre-wrap">{existing.description}</p>
                    </article>
                ) : language && (
                    <LanguageForm
                        key={code}
                        stepCode={step.step_code}
                        language={language}
                        title={existing?.title ?? ''}
                        description={existing?.description ?? ''}
                        onSaved={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function LanguageForm({
    stepCode,
    language,
    title,
    description,
    onSaved,
}: {
    stepCode: string;
    language: TutorialLanguageOption;
    title: string;
    description: string;
    onSaved: () => void;
}) {
    const { t } = useTrans();
    const form = useForm({ title, description });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(
            `${TUTORIAL_STEPS_URL}/${stepCode}/languages/${encodeURIComponent(language.code)}`,
            { preserveScroll: true, onSuccess: onSaved },
        );
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <InputError
                message={(form.errors as Record<string, string>).locale_code}
            />
            <div className="grid gap-2">
                <Label htmlFor="language-title">{t('Title')}</Label>
                <Input
                    id="language-title"
                    dir={language.direction}
                    lang={language.code}
                    value={form.data.title}
                    onChange={(event) =>
                        form.setData('title', event.target.value)
                    }
                    maxLength={180}
                    required
                />
                <InputError message={form.errors.title} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="language-description">{t('Description')}</Label>
                <textarea
                    id="language-description"
                    required
                    className={textareaClass}
                    dir={language.direction}
                    lang={language.code}
                    rows={5}
                    maxLength={4000}
                    value={form.data.description}
                    onChange={(event) =>
                        form.setData('description', event.target.value)
                    }
                />
                <InputError message={form.errors.description} />
            </div>
            <DialogFooter>
                <Button
                    type="submit"
                    disabled={form.processing || !form.isDirty}
                >
                    {form.processing ? t('Loading...') : t('Save')}
                </Button>
            </DialogFooter>
        </form>
    );
}
