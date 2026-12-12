import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import { demographicLabels, precisionLabels } from './patient-fields';
import type { Context, Demographics, Patient } from './patient-fields';

type Option = { code: string; english_name: string; native_name?: string };
type Props = Context & {
    patient: Patient | null;
    genders: Option[];
    preferredLocales: Option[];
};

const fields = Object.keys(demographicLabels) as (keyof Demographics)[];
const bloodGroups = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

export default function PatientEditor({
    base,
    branchName,
    patient,
    genders,
    preferredLocales,
}: Props) {
    const { t, direction } = useTrans();
    const initial: Demographics = {
        first_name: patient?.first_name ?? '',
        last_name: patient?.last_name ?? '',
        father_name: patient?.father_name ?? null,
        gender_code: patient?.gender_code ?? null,
        birth_date: patient?.birth_date?.slice(0, 10) ?? null,
        birth_date_precision: patient?.birth_date_precision ?? 'unknown',
        occupation: patient?.occupation ?? null,
        blood_group: patient?.blood_group ?? null,
        preferred_locale_code: patient?.preferred_locale_code ?? null,
    };
    const form = useForm(initial);
    const title = t(patient ? 'Edit patient' : 'Register patient');
    const back = patient ? `${base}/${patient.id}` : base;

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (patient) {
            form.transform((data) => {
                const changed = fields.filter(
                    (field) => data[field] !== initial[field],
                );
                if (
                    changed.includes('birth_date') ||
                    changed.includes('birth_date_precision')
                ) {
                    return {
                        ...Object.fromEntries(
                            changed.map((field) => [field, data[field]]),
                        ),
                        birth_date: data.birth_date,
                        birth_date_precision: data.birth_date_precision,
                    };
                }
                return Object.fromEntries(
                    changed.map((field) => [field, data[field]]),
                );
            });
            form.put(back);
        } else {
            form.post(base);
        }
    }

    const selectOptions = {
        gender_code: genders.map(({ code, english_name }) => [
            code,
            english_name,
        ]),
        preferred_locale_code: preferredLocales.map(
            ({ code, native_name, english_name }) => [
                code,
                native_name || english_name,
            ],
        ),
        blood_group: bloodGroups.map((code) => [code, code]),
        birth_date_precision: Object.entries(precisionLabels).map(
            ([code, label]) => [code, t(label)],
        ),
    };

    return (
        <main className="space-y-5 p-4 md:p-6" dir={direction}>
            <Head title={title} />
            <Link className="underline" href={back}>
                {t(patient ? 'Back to patient profile' : 'Back to patients')}
            </Link>
            <Heading title={title} description={branchName} />
            <form
                className="grid max-w-3xl gap-4 sm:grid-cols-2"
                onSubmit={submit}
                autoComplete="off"
            >
                {fields.map((field) => {
                    const value = form.data[field] ?? '';
                    const options =
                        selectOptions[field as keyof typeof selectOptions];
                    return (
                        <div key={field} className="space-y-1">
                            <label className="grid gap-1">
                                {t(demographicLabels[field])}
                                {options ? (
                                    <select
                                        className="rounded border bg-background p-2"
                                        value={value}
                                        onChange={(event) => {
                                            form.setData(
                                                field,
                                                event.target.value || null,
                                            );
                                            if (
                                                field ===
                                                    'birth_date_precision' &&
                                                event.target.value === 'unknown'
                                            ) {
                                                form.setData(
                                                    'birth_date',
                                                    null,
                                                );
                                            }
                                        }}
                                    >
                                        {field !== 'birth_date_precision' && (
                                            <option value="">
                                                {t('None')}
                                            </option>
                                        )}
                                        {value &&
                                            !options.some(
                                                ([code]) => code === value,
                                            ) && (
                                                <option value={value}>
                                                    {value}
                                                </option>
                                            )}
                                        {options.map(([code, label]) => (
                                            <option value={code} key={code}>
                                                {label}
                                            </option>
                                        ))}
                                    </select>
                                ) : (
                                    <Input
                                        type={
                                            field === 'birth_date'
                                                ? 'date'
                                                : 'text'
                                        }
                                        dir={
                                            field === 'birth_date'
                                                ? 'ltr'
                                                : 'auto'
                                        }
                                        value={value}
                                        required={
                                            field === 'first_name' ||
                                            field === 'last_name'
                                        }
                                        maxLength={
                                            field === 'occupation' ? 160 : 180
                                        }
                                        onChange={(event) =>
                                            form.setData(
                                                field,
                                                event.target.value || null,
                                            )
                                        }
                                    />
                                )}
                            </label>
                            <InputError message={form.errors[field]} />
                        </div>
                    );
                })}
                <div className="space-y-2 sm:col-span-2">
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'For month or year precision, enter the first day of that month or year.',
                        )}
                    </p>
                    {Object.entries(form.errors)
                        .filter(([field]) => !(field in demographicLabels))
                        .map(([field, error]) => (
                            <InputError key={field} message={error} />
                        ))}
                    <Button disabled={form.processing}>
                        {t(patient ? 'Save' : 'Register patient')}
                    </Button>
                </div>
            </form>
        </main>
    );
}
