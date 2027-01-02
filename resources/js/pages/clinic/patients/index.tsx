import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import { statusLabels } from './patient-fields';
import type { Context, Patient } from './patient-fields';

type Filters = {
    section?: string;
    pending_reviews?: string;
    q?: string;
    status?: string;
    sort?: string;
    direction?: string;
};

type Props = Context & {
    sectionTitle?: string;
    canReview?: boolean;
    moderationUrl?: string | null;
    patients: {
        data: Patient[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: Filters;
    errors?: Record<string, string>;
};

export default function ClinicPatients({
    base,
    branchName,
    canCreate,
    canViewSensitive,
    canReview = false,
    moderationUrl,
    sectionTitle = 'Patients',
    patients,
    filters,
    errors,
}: Props) {
    const { t, direction } = useTrans();
    const [loading, setLoading] = useState(false);

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(
            new FormData(event.currentTarget).entries(),
        );
        router.get(base, values, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    }

    return (
        <main className="module-index" dir={direction}>
            <Head title={t(sectionTitle)} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t(sectionTitle)} description={branchName} />
                {moderationUrl && (
                    <Button asChild variant="outline">
                        <a href={moderationUrl}>{t('Review moderation')}</a>
                    </Button>
                )}
                {canCreate && (
                    <Button asChild>
                        <Link href={`${base}/register`}>
                            {t('Register patient')}
                        </Link>
                    </Button>
                )}
            </div>
            {filters.section && <p className="text-sm text-muted-foreground">{t('Select a patient')}</p>}
            <form className="flex flex-wrap items-end gap-3" onSubmit={search}>
                {filters.section && <input type="hidden" name="section" value={filters.section} />}
                {canReview && (
                    <label className="flex items-center gap-2">
                        <input type="checkbox" name="pending_reviews" value="1" defaultChecked={String(filters.pending_reviews) === '1'}/>
                        {t('Pending duplicate reviews')}
                    </label>
                )}
                <label className="grid gap-1">
                    {t(
                        canViewSensitive
                            ? 'Patient number or name'
                            : 'Patient number',
                    )}
                    <Input name="q" maxLength={180} defaultValue={filters.q} />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        className="rounded border bg-background p-2"
                        name="status"
                        defaultValue={filters.status ?? ''}
                    >
                        <option value="">{t('All')}</option>
                        {Object.entries(statusLabels).map(([code, label]) => (
                            <option key={code} value={code}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        className="rounded border bg-background p-2"
                        name="sort"
                        defaultValue={filters.sort ?? 'created_at'}
                    >
                        <option value="created_at">
                            {t('Registered date')}
                        </option>
                        <option value="patient_no">
                            {t('Patient number')}
                        </option>
                        <option value="status">{t('Status')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort direction')}
                    <select
                        className="rounded border bg-background p-2"
                        name="direction"
                        defaultValue={filters.direction ?? 'desc'}
                    >
                        <option value="desc">{t('Descending')}</option>
                        <option value="asc">{t('Ascending')}</option>
                    </select>
                </label>
                <Button disabled={loading}>{t('Search')}</Button>
            </form>
            {errors &&
                Object.values(errors).map((error) => (
                    <InputError key={error} message={error} />
                ))}
            {loading && <p role="status">{t('Loading patients…')}</p>}
            {patients.data.length === 0 ? (
                <p>{t('No patients found.')}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-start">
                        <thead>
                            <tr className="border-b">
                                <th className="p-3 text-start">
                                    {t('Patient number')}
                                </th>
                                {canViewSensitive && (
                                    <th className="p-3 text-start">
                                        {t('Name')}
                                    </th>
                                )}
                                <th className="p-3 text-start">
                                    {t('Status')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {patients.data.map((patient) => (
                                <tr className="border-b" key={patient.id}>
                                    <td className="p-3">
                                        <Link
                                            className="underline"
                                            href={`${base}/${patient.id}` + (
                                                filters.section === 'medications'
                                                    ? '/medications'
                                                    : filters.section ? '?section=' + filters.section : ''
                                            )}
                                        >
                                            <bdi>{patient.patient_no}</bdi>
                                        </Link>
                                    </td>
                                    {canViewSensitive && (
                                        <td className="p-3">
                                            <bdi>
                                                {[
                                                    patient.first_name,
                                                    patient.last_name,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' ')}
                                            </bdi>
                                        </td>
                                    )}
                                    <td className="p-3">
                                        {t(statusLabels[patient.status])}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <nav className="flex gap-4" aria-label={t('Pagination')}>
                {patients.prev_page_url && (
                    <Link href={patients.prev_page_url}>{t('Previous')}</Link>
                )}
                {patients.next_page_url && (
                    <Link href={patients.next_page_url}>{t('Next')}</Link>
                )}
            </nav>
        </main>
    );
}
