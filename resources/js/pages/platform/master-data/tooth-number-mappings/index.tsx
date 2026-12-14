import { Head, Link, router } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

type Mapping = {
    id: number;
    tooth_code: string;
    tooth_name: string;
    dentition_type: 'permanent' | 'primary';
    codes: Record<string, string>;
};

type System = { code: string; name: string; is_active: boolean };

type Filters = {
    q: string;
    dentition: '' | Mapping['dentition_type'];
    sort: 'tooth_code' | 'tooth_name' | 'dentition_type';
    direction: 'asc' | 'desc';
    per_page: number;
};

const url = '/platform/master-data/tooth-number-mappings';
const dentitions = { permanent: 'Permanent', primary: 'Primary' } as const;

export default function ToothNumberMappingsIndex({
    mappings,
    filters,
    systems,
}: {
    mappings: Paginated<Mapping>;
    filters: Filters;
    systems: System[];
}) {
    const { t, direction } = useTrans();
    const selectClass = 'h-9 rounded-md border bg-background px-2';

    return (
        <div className="space-y-4 p-4" dir={direction}>
            <Head title={t('Tooth number mapping')} />
            <Heading title={t('Tooth number mapping')} />
            <p className="text-sm text-muted-foreground">
                {t('Read-only. Mappings change only through migrations.')}
            </p>
            <form
                key={JSON.stringify(filters)}
                action={url}
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(
                        url,
                        Object.fromEntries(new FormData(event.currentTarget)),
                        { preserveScroll: true },
                    );
                }}
            >
                <label className="grid gap-1">
                    {t('Search by tooth name or any numbering code')}
                    <Input
                        type="search"
                        name="q"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
                </label>
                <label className="grid gap-1">
                    {t('Dentition')}
                    <select
                        name="dentition"
                        defaultValue={filters.dentition}
                        className={selectClass}
                    >
                        <option value="">{t('All')}</option>
                        <option value="permanent">{t('Permanent')}</option>
                        <option value="primary">{t('Primary')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        name="sort"
                        defaultValue={filters.sort}
                        className={selectClass}
                    >
                        <option value="tooth_code">{t('FDI code')}</option>
                        <option value="tooth_name">{t('English name')}</option>
                        <option value="dentition_type">{t('Dentition')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort direction')}
                    <select
                        name="direction"
                        defaultValue={filters.direction}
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
                        {[10, 25, 50].map((size) => (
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
                                {t('Tooth name')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Dentition')}
                            </th>
                            {systems.map((system) => (
                                <th
                                    key={system.code}
                                    scope="col"
                                    className="p-3 text-start"
                                >
                                    {system.name}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {mappings.data.map((tooth) => (
                            <tr key={tooth.id} className="border-t">
                                <td className="p-3">
                                    <bdi>{tooth.tooth_name}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(dentitions[tooth.dentition_type])}
                                </td>
                                {systems.map((system) => (
                                    <td key={system.code} className="p-3">
                                        <bdi dir="ltr">
                                            {tooth.codes[system.code] ?? '—'}
                                        </bdi>
                                    </td>
                                ))}
                            </tr>
                        ))}
                        {mappings.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={2 + systems.length}
                                    className="p-4"
                                >
                                    {t('No tooth mappings found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <span>
                    {t('Page :page of :total', {
                        page: mappings.current_page,
                        total: mappings.last_page,
                    })}
                </span>
                {mappings.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={mappings.prev_page_url}>
                            {t('Previous')}
                        </Link>
                    </Button>
                )}
                {mappings.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={mappings.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </div>
        </div>
    );
}
