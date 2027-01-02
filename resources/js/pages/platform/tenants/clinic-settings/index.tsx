import { Head, Link, router } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { ClinicFilters, ClinicRow, Option } from '@/types/clinic';

type ClinicSettingsRow = Pick<ClinicRow, 'id' | 'code' | 'name' | 'status'> & {
    default_dental_numbering_code: string;
    cross_branch_patient_access_enabled: boolean;
    patient_portal_enabled: boolean;
    online_booking_enabled: boolean;
};

type NumberingSystem = {
    code: string;
    name: string;
    localized_name: string | null;
};
import type { Paginated } from '@/types/currency';

const url = '/platform/tenants/clinic-settings';
const selectClass = 'h-9 rounded-md border bg-background px-2';

export default function ClinicSettingsIndex({
    clinics,
    filters,
    statuses,
    numberingSystems,
}: {
    clinics: Paginated<ClinicSettingsRow>;
    filters: ClinicFilters & { numbering: string; sharing: string };
    statuses: Option[];
    numberingSystems: NumberingSystem[];
}) {
    const { t, direction } = useTrans();

    return (
        <div dir={direction} className="module-index">
            <Head title={t('Clinic settings')} />
            <Heading title={t('Clinic settings')} />
            <form
                key={JSON.stringify(filters)}
                action={url}
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(
                        url,
                        Object.fromEntries(new FormData(event.currentTarget)),
                    );
                }}
            >
                <label className="grid gap-1">
                    {t('Search clinics')}
                    <Input
                        type="search"
                        name="q"
                        defaultValue={filters.q}
                        maxLength={100}
                    />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        name="status"
                        defaultValue={filters.status}
                        className={selectClass}
                    >
                        <option value="all">{t('All statuses')}</option>
                        {statuses.map(({ value, label }) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Default dental numbering system')}
                    <select
                        name="numbering"
                        defaultValue={filters.numbering}
                        className={selectClass}
                    >
                        <option value="all">{t('All')}</option>
                        {numberingSystems.map((system) => (
                            <option key={system.code} value={system.code}>
                                {system.localized_name ?? system.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Cross-branch patient access')}
                    <select
                        name="sharing"
                        defaultValue={filters.sharing}
                        className={selectClass}
                    >
                        <option value="all">{t('All')}</option>
                        <option value="on">{t('Enabled')}</option>
                        <option value="off">{t('Disabled')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        name="sort"
                        defaultValue={filters.sort}
                        className={selectClass}
                    >
                        <option value="name">{t('Name')}</option>
                        <option value="code">{t('Code')}</option>
                        <option value="status">{t('Status')}</option>
                        <option value="created_at">{t('Created at')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort direction')}
                    <select
                        name="dir"
                        defaultValue={filters.dir}
                        className={selectClass}
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Rows per page')}
                    <select
                        name="per_page"
                        defaultValue={filters.per_page}
                        className={selectClass}
                    >
                        {[10, 25, 50, 100].map((size) => (
                            <option key={size} value={size}>
                                {size}
                            </option>
                        ))}
                    </select>
                </label>
                <Button type="submit">{t('Apply filters')}</Button>
            </form>
            <div className="overflow-x-auto">
                <table className="w-full text-start text-sm">
                    <thead className="bg-muted">
                        <tr>
                            <th scope="col" className="p-3 text-start">
                                {t('Code')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Name')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Status')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Default dental numbering system')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Cross-branch patient access')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Patient portal')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Online booking')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {clinics.data.map((clinic) => (
                            <tr key={clinic.id} className="border-t">
                                <td className="p-3">
                                    <bdi dir="ltr">{clinic.code}</bdi>
                                </td>
                                <td className="p-3">
                                    <Link
                                        href={`${url}/${clinic.id}`}
                                        className="underline underline-offset-2"
                                    >
                                        <bdi>{clinic.name}</bdi>
                                    </Link>
                                </td>
                                <td className="p-3">
                                    {
                                        statuses.find(
                                            ({ value }) =>
                                                value === clinic.status,
                                        )?.label
                                    }
                                </td>
                                <td className="p-3">
                                    {numberingSystems.find(
                                        ({ code }) =>
                                            code ===
                                            clinic.default_dental_numbering_code,
                                    )?.localized_name ??
                                        numberingSystems.find(
                                            ({ code }) =>
                                                code ===
                                                clinic.default_dental_numbering_code,
                                        )?.name ??
                                        clinic.default_dental_numbering_code}
                                </td>
                                {[
                                    clinic.cross_branch_patient_access_enabled,
                                    clinic.patient_portal_enabled,
                                    clinic.online_booking_enabled,
                                ].map((on, index) => (
                                    <td key={index} className="p-3">
                                        {on ? t('Yes') : t('No')}
                                    </td>
                                ))}
                            </tr>
                        ))}
                        {clinics.data.length === 0 && (
                            <tr>
                                <td colSpan={7} className="p-3">
                                    {t('No clinics found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <nav
                aria-label={t('Pagination')}
                className="flex flex-wrap items-center gap-3"
            >
                <span>
                    {t('Page :page of :total', {
                        page: clinics.current_page,
                        total: clinics.last_page,
                    })}
                </span>
                {clinics.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={clinics.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {clinics.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={clinics.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </nav>
        </div>
    );
}
