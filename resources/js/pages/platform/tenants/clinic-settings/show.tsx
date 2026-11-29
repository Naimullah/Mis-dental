import { Head, Link, useForm } from '@inertiajs/react';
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
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        online_booking_enabled: settings.online_booking_enabled,
        patient_portal_enabled: settings.patient_portal_enabled,
        appointment_buffer_minutes: String(settings.appointment_buffer_minutes),
        default_dental_numbering_code: settings.default_dental_numbering_code,
        default_paper_size: settings.default_paper_size,
    });
    const errors: Record<string, string | undefined> = form.errors;

    return (
        <div dir={direction} className="space-y-4 p-4">
            <Head title={t('Clinic settings')} />
            <Link href={url} className="text-sm underline underline-offset-2">
                {t('Clinic settings')}
            </Link>
            <Heading title={clinic.name} description={clinic.code} />
            <form
                className="max-w-xl space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (canManage && !form.processing) {
                        form.put(`${url}/${clinic.id}`, {
                            preserveScroll: true,
                        });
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
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            disabled
                            checked={
                                settings.cross_branch_patient_access_enabled
                            }
                        />
                        {t('Cross-branch patient access')}
                    </label>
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
                {canManage && (
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                )}
            </form>
        </div>
    );
}
