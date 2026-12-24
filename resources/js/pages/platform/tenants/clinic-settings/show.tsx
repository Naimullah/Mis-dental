import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { ClinicRow } from '@/types/clinic';

type Settings = {
    online_booking_enabled: boolean;
    patient_portal_enabled: boolean;
    cross_branch_patient_access_enabled: boolean;
    require_patient_grant: boolean;
    appointment_buffer_minutes: number;
    default_dental_numbering_code: string;
    default_paper_size: string;
};

const url = '/platform/tenants/clinic-settings';
const selectClass = 'h-9 rounded-md border bg-background px-2';
const switches = {
    online_booking_enabled: 'Online booking',
    patient_portal_enabled: 'Patient portal',
} as const;

export default function ClinicSettingsShow({
    clinic,
    settings,
    numberingSystems,
    paperSizes,
    canManage,
    settingsUrl = url,
    portalActivationBlocked = false,
}: {
    clinic: Pick<ClinicRow, 'id' | 'code' | 'name'>;
    settings: Settings;
    numberingSystems: {
        code: string;
        name: string;
        localized_name: string | null;
    }[];
    paperSizes: string[];
    canManage: boolean;
    settingsUrl?: string;
    portalActivationBlocked?: boolean;
}) {
    const { t, direction } = useTrans();
    const [submitError, setSubmitError] = useState('');
    const form = useForm({
        online_booking_enabled: settings.online_booking_enabled,
        patient_portal_enabled: settings.patient_portal_enabled,
        cross_branch_patient_access_enabled:
            settings.cross_branch_patient_access_enabled,
        appointment_buffer_minutes: String(settings.appointment_buffer_minutes),
        default_dental_numbering_code: settings.default_dental_numbering_code,
        default_paper_size: settings.default_paper_size,
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Clinic settings')} />
            <Link href={settingsUrl} className="text-sm underline underline-offset-2">
                {t('Clinic settings')}
            </Link>
            <Heading title={clinic.name} description={clinic.code} />
            <form
                className="max-w-xl space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (canManage && !form.processing) {
                        const enabled =
                            form.data.cross_branch_patient_access_enabled;
                        if (
                            enabled !==
                                settings.cross_branch_patient_access_enabled &&
                            !window.confirm(
                                t(
                                    enabled
                                        ? 'Enable cross-branch patient access?'
                                        : 'Disable cross-branch patient access?',
                                ),
                            )
                        )
                            return;
                        form.put(
                            settingsUrl === url
                                ? `${url}/${clinic.id}`
                                : settingsUrl,
                            {
                            preserveScroll: true,
                            onStart: () => setSubmitError(''),
                            onHttpException: (response) => {
                                setSubmitError(
                                    t(
                                        response.status === 403
                                            ? 'Access denied'
                                            : 'Clinic settings could not be saved.',
                                    ),
                                );
                                return false;
                            },
                            onNetworkError: () => {
                                setSubmitError(
                                    t('Clinic settings could not be saved.'),
                                );
                                return false;
                            },
                            },
                        );
                    }
                }}
            >
                <fieldset
                    disabled={!canManage || form.processing}
                    className="grid gap-4"
                >
                    {(Object.keys(switches) as (keyof typeof switches)[]).map(
                        (field) => (
                            <div key={field}>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        disabled={
                                            !canManage ||
                                            form.processing ||
                                            (field === 'patient_portal_enabled' &&
                                                portalActivationBlocked)
                                        }
                                        aria-disabled={
                                            !canManage ||
                                            form.processing ||
                                            (field === 'patient_portal_enabled' &&
                                                portalActivationBlocked)
                                        }
                                        checked={form.data[field]}
                                        onChange={(event) =>
                                            form.setData(
                                                field,
                                                event.currentTarget.checked,
                                            )
                                        }
                                    />
                                    {t(switches[field])}
                                </label>
                                {field === 'patient_portal_enabled' &&
                                    portalActivationBlocked && (
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            {t(
                                                'Patient portal activation requires verified patient or guardian identity mappings.',
                                            )}
                                        </p>
                                    )}
                                <InputError message={errors[field]} />
                            </div>
                        ),
                    )}
                    <label className="grid gap-1">
                        {t('Appointment buffer (minutes)')}
                        <Input
                            type="number"
                            min={0}
                            max={120}
                            step={1}
                            required
                            value={form.data.appointment_buffer_minutes}
                            onChange={(event) =>
                                form.setData(
                                    'appointment_buffer_minutes',
                                    event.currentTarget.value,
                                )
                            }
                        />
                    </label>
                    <InputError message={errors.appointment_buffer_minutes} />
                    <label className="grid gap-1">
                        {t('Default dental numbering system')}
                        <select
                            className={selectClass}
                            value={form.data.default_dental_numbering_code}
                            onChange={(event) =>
                                form.setData(
                                    'default_dental_numbering_code',
                                    event.currentTarget.value,
                                )
                            }
                        >
                            {numberingSystems.map((system) => (
                                <option key={system.code} value={system.code}>
                                    {system.localized_name ?? system.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError
                        message={errors.default_dental_numbering_code}
                    />
                    <label className="grid gap-1">
                        {t('Default paper size')}
                        <select
                            className={selectClass}
                            value={form.data.default_paper_size}
                            onChange={(event) =>
                                form.setData(
                                    'default_paper_size',
                                    event.currentTarget.value,
                                )
                            }
                        >
                            {paperSizes.map((size) => (
                                <option key={size} value={size}>
                                    {size}
                                </option>
                            ))}
                        </select>
                    </label>
                    <InputError message={errors.default_paper_size} />
                </fieldset>
                <fieldset className="grid gap-2 rounded-md border p-3">
                    <legend className="px-1 text-sm font-medium">
                        {t('Patient access safeguards')}
                    </legend>
                    {canManage ? (
                        <label className="flex items-center gap-2">
                            <input
                                type="checkbox"
                                disabled={form.processing}
                                checked={
                                    form.data
                                        .cross_branch_patient_access_enabled
                                }
                                onChange={(event) =>
                                    form.setData(
                                        'cross_branch_patient_access_enabled',
                                        event.currentTarget.checked,
                                    )
                                }
                                aria-describedby="cross-branch-patient-explanation"
                            />
                            {t('Cross-branch patient access')}
                        </label>
                    ) : (
                        <div className="flex items-center justify-between gap-2">
                            <span>{t('Cross-branch patient access')}</span>
                            <span>
                                {t(
                                    settings.cross_branch_patient_access_enabled
                                        ? 'Enabled'
                                        : 'Disabled',
                                )}
                            </span>
                        </div>
                    )}
                    <p
                        id="cross-branch-patient-explanation"
                        className="text-sm text-muted-foreground"
                    >
                        {t(
                            'Staff need branch membership, clinical permissions, and an active patient grant to access a patient from another branch.',
                        )}
                    </p>
                    <InputError
                        message={errors.cross_branch_patient_access_enabled}
                    />
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            disabled
                            checked={settings.require_patient_grant}
                        />
                        {t('Require patient grant')}
                    </label>
                </fieldset>
                <InputError message={errors.status} />
                {submitError && (
                    <p role="alert" className="text-sm text-destructive">
                        {submitError}
                    </p>
                )}
                {canManage && (
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                )}
            </form>
        </div>
    );
}
