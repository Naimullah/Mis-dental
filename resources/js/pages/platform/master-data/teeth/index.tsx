import { CatalogEditor } from '@/components/teeth/catalog-editor';
import { Head, Link, router } from '@inertiajs/react';
import Heading from '@/components/heading';
import {
    DentalTranslationDialog,
    type ToothTranslation,
    type ToothTranslationLocale,
} from '@/components/teeth/tooth-translation-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

type Tooth = {
    id: number;
    tooth_code: string;
    display_code: string;
    tooth_name: string;
    localized_name: string | null;
    translations?: ToothTranslation[];
    dentition_type: 'permanent' | 'primary';
};

type Filters = {
    q: string;
    dentition: '' | Tooth['dentition_type'];
    sort: 'tooth_code' | 'tooth_name' | 'dentition_type';
    direction: 'asc' | 'desc';
    per_page: number;
    numbering: string;
};

const url = '/platform/master-data/teeth';
const dentitions = { permanent: 'Permanent', primary: 'Primary' } as const;
const columns = {
    tooth_code: 'FDI code',
    tooth_name: 'Tooth name',
    dentition_type: 'Dentition',
} as const;

export default function TeethIndex({
    teeth,
    filters,
    numberingSystems,
    canManageTranslations = false,
    canMaintain = false, missing = [],
    translationLocales = [],
}: {
    teeth: Paginated<Tooth>;
    filters: Filters;
    numberingSystems: {
        code: string;
        name: string;
        localized_name?: string | null;
    }[];
    canManageTranslations?: boolean;
    canMaintain?: boolean; missing?:string[];
    translationLocales?: ToothTranslationLocale[];
}) {
    const { t, direction } = useTrans();
    const selectClass = 'h-9 rounded-md border bg-background px-2';
    const alternateSystem = numberingSystems.find(
        (system) => system.code === filters.numbering && system.code !== 'fdi',
    );

    return (
        <div className="module-index" dir={direction}>
            <Head title={t('Teeth')} />
            <Heading title={t('Teeth')} />
            {canMaintain && missing.length > 0 && <CatalogEditor kind="tooth" url={url+'/complete'} label="Restore missing tooth" missing={missing} />}
            <form
                key={JSON.stringify(filters)}
                action={url}
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(
                        url,
                        Object.fromEntries(new FormData(event.currentTarget)),
                        {
                            preserveScroll: true,
                        },
                    );
                }}
            >
                <label className="grid gap-1">
                    {t('Search by FDI code or English name')}
                    <Input
                        type="search"
                        name="q"
                        defaultValue={filters.q}
                        maxLength={120}
                    />
                </label>
                <label className="grid gap-1">
                    {t('Tooth numbering system')}
                    <select
                        name="numbering"
                        defaultValue={filters.numbering}
                        className={selectClass}
                    >
                        {numberingSystems.map((system) => (
                            <option key={system.code} value={system.code}>
                                {system.localized_name ?? system.name}
                            </option>
                        ))}
                    </select>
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
                        {Object.entries(columns).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(
                                    value === 'tooth_name'
                                        ? 'English name'
                                        : label,
                                )}
                            </option>
                        ))}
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
            <div className="overflow-x-auto">
                <table className="w-full text-start text-sm">
                    <thead className="bg-muted">
                        <tr>
                            {alternateSystem && (
                                <th scope="col" className="p-3 text-start">
                                    {alternateSystem.localized_name ??
                                        alternateSystem.name}
                                </th>
                            )}
                            {Object.entries(columns).map(([column, label]) => (
                                <th
                                    key={column}
                                    scope="col"
                                    className="p-3 text-start"
                                    aria-sort={
                                        filters.sort === column
                                            ? filters.direction === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : undefined
                                    }
                                >
                                    {t(label)}
                                </th>
                            ))}
                            {(canManageTranslations || canMaintain) && (
                                <th scope="col" className="p-3 text-start">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {teeth.data.map((tooth) => (
                            <tr key={tooth.id} className="border-t">
                                {alternateSystem && (
                                    <td className="p-3">
                                        <bdi dir="ltr">
                                            {tooth.display_code}
                                        </bdi>
                                    </td>
                                )}
                                <td className="p-3">
                                    <bdi dir="ltr">{tooth.tooth_code}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>
                                        {tooth.localized_name ??
                                            tooth.tooth_name}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {t(dentitions[tooth.dentition_type])}
                                </td>
                                {(canManageTranslations || canMaintain) && (
                                    <td className="p-3">
                                        {canMaintain && <CatalogEditor kind="rename" url={url+'/'+tooth.id+'/name'} name={tooth.tooth_name} label="Edit" />}
                                        {canManageTranslations && <DentalTranslationDialog
                                            translationsUrl={`${url}/${tooth.id}/translations`}
                                            canonicalName={tooth.tooth_name}
                                            locales={translationLocales}
                                            translations={
                                                tooth.translations ?? []
                                            }
                                        />}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {teeth.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={
                                        3 +
                                        Number(Boolean(alternateSystem)) +
                                        Number(canManageTranslations || canMaintain)
                                    }
                                    className="p-4"
                                >
                                    {t('No teeth found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="module-pagination flex flex-wrap items-center gap-3">
                <span>
                    {t('Page :page of :total', {
                        page: teeth.current_page,
                        total: teeth.last_page,
                    })}
                </span>
                {teeth.prev_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={teeth.prev_page_url}>{t('Previous')}</Link>
                    </Button>
                )}
                {teeth.next_page_url && (
                    <Button variant="outline" asChild>
                        <Link href={teeth.next_page_url}>{t('Next')}</Link>
                    </Button>
                )}
            </div>
        </div>
    );
}
