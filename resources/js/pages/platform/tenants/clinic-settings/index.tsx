import { Head, Link, router } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { ClinicFilters, ClinicRow, Option } from '@/types/clinic';
import type { Paginated } from '@/types/currency';

const url = '/platform/tenants/clinic-settings';
const selectClass = 'h-9 rounded-md border bg-background px-2';

export default function ClinicSettingsIndex({
    clinics,
    filters,
    statuses,
}: {
    clinics: Paginated<Pick<ClinicRow, 'id' | 'code' | 'name' | 'status'>>;
    filters: ClinicFilters;
    statuses: Option[];
}) {
    const { t, direction } = useTrans();

    return (
        <div dir={direction} className="space-y-4 p-4">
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
            <div className="overflow-x-auto rounded-md border">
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
                            </tr>
                        ))}
                        {clinics.data.length === 0 && (
                            <tr>
                                <td colSpan={3} className="p-3">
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
