import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { CatalogName } from '@/components/catalog-translations-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { ServiceTranslationsDialog } from '@/components/service-translations-dialog';
import type {
    Translation,
    TranslationLocale,
} from '@/components/translation-editor';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

type ClinicService = {
    id: number;
    code: string;
    display_name: string;
    service_id: number | null;
    service_name: string | null;
    service_localized_name?: string | null;
    default_duration_minutes: number | null;
    catalog_duration_minutes: number | null;
    is_active: boolean;
    clinic_id: number;
    clinic_name: string;
    localized_name?: string | null;
    translations?: Translation[];
};
type CatalogOption = {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
};
type Filters = {
    q: string | null;
    state: string | null;
    sort: string;
    direction: string;
};

export default function ClinicServices({
    clinic,
    clinicOptions = [],
    servicesUrl: url,
    filters,
    services,
    catalogOptions = [],
    canManage,
    canManageTranslations = false,
    translationLocales = [],
    canViewPrices = false,
}: {
    clinic: { id: number; name: string } | null;
    clinicOptions?: { id: number; name: string }[];
    servicesUrl: string;
    filters: Filters;
    services: {
        data: ClinicService[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    catalogOptions?: CatalogOption[];
    canManage: boolean;
    canManageTranslations?: boolean;
    translationLocales?: TranslationLocale[];
    canViewPrices?: boolean;
}) {
    const { t, direction } = useTrans();
    const allClinics = clinic === null;
    const clinicUrl = (id: number | string) =>
        `/platform/tenants/clinics/${id}/services`;
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<ClinicService | null>(null);
    // The id, not the row, so the dialog reads the list as it is now.
    const [translatingId, setTranslatingId] = useState<number | null>(null);
    const translating = services.data.find((row) => row.id === translatingId);
    const showActions = canManage || canManageTranslations;
    const form = useForm({
        code: '',
        service_id: '',
        display_name: '',
        default_duration_minutes: '',
    });
    const { errors: pageErrors } = usePage().props;
    const errors = (pageErrors ?? {}) as Record<string, string>;
    const columns = [
        'Code',
        'Name',
        'Catalog service',
        'Default duration (minutes)',
        'Status',
    ]
        .concat(allClinics ? ['Clinic'] : [])
        .concat(showActions ? ['Actions'] : []);

    function edit(row: ClinicService | null) {
        setEditing(row);
        form.clearErrors();
        form.setData({
            code: row?.code ?? '',
            service_id: String(row?.service_id ?? ''),
            display_name: row?.display_name ?? '',
            default_duration_minutes: String(
                row?.default_duration_minutes ?? '',
            ),
        });
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Clinic services')} />
            <Heading title={t('Clinic services')} description={clinic?.name} />
            {allClinics && (
                <label className="grid max-w-sm gap-1">
                    {t('Open a clinic to add or change services')}
                    <select
                        className={selectStyle}
                        defaultValue=""
                        onChange={(event) =>
                            router.get(clinicUrl(event.target.value))
                        }
                    >
                        <option value="" disabled>
                            {t('Choose a clinic')}
                        </option>
                        {clinicOptions.map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.name}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query);
                }}
            >
                <label>
                    {t('Search')}
                    <Input
                        maxLength={100}
                        value={query.q ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, q: event.target.value })
                        }
                    />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        className={selectStyle}
                        value={query.state ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, state: event.target.value })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Inactive')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort by')}
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="display_name">{t('Name')}</option>
                        <option value="code">{t('Code')}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Sort order')}
                    <select
                        className={selectStyle}
                        value={query.direction}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                direction: event.target.value,
                            })
                        }
                    >
                        <option value="asc">{t('Ascending')}</option>
                        <option value="desc">{t('Descending')}</option>
                    </select>
                </label>
                <Button variant="outline">{t('Apply filters')}</Button>
            </form>
            {canManage && (
                <form
                    id="clinic-service-editor"
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        // The code is fixed once created, so it is not sent again.
                        form.transform(({ code, ...data }) => ({
                            ...data,
                            ...(editing ? {} : { code }),
                            service_id: data.service_id || null,
                            default_duration_minutes:
                                data.default_duration_minutes || null,
                        }));
                        if (editing) form.put(`${url}/${editing.id}`, options);
                        else form.post(url, options);
                    }}
                >
                    <h2 className="font-medium">
                        {t(
                            editing
                                ? 'Change clinic service'
                                : 'Add clinic service',
                        )}
                    </h2>
                    <label className="grid gap-1">
                        {t('Catalog service')}
                        <select
                            className={selectStyle}
                            value={form.data.service_id}
                            onChange={(event) =>
                                form.setData('service_id', event.target.value)
                            }
                        >
                            <option value="">
                                {t("None (the clinic's own service)")}
                            </option>
                            {catalogOptions
                                .filter(
                                    (option) =>
                                        option.is_active ||
                                        option.id === editing?.service_id,
                                )
                                .map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.code} · {option.name}
                                    </option>
                                ))}
                        </select>
                        <InputError message={form.errors.service_id} />
                    </label>
                    <label className="grid gap-1">
                        {t('Code')}
                        <Input
                            dir="ltr"
                            required
                            readOnly={editing !== null}
                            maxLength={50}
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData('code', event.target.value)
                            }
                        />
                        <InputError message={form.errors.code} />
                    </label>
                    <label className="grid gap-1">
                        {t('Display name')}
                        <Input
                            dir="auto"
                            required
                            maxLength={180}
                            value={form.data.display_name}
                            onChange={(event) =>
                                form.setData('display_name', event.target.value)
                            }
                        />
                        <InputError message={form.errors.display_name} />
                    </label>
                    <label className="grid gap-1">
                        {t('Default duration (minutes)')}
                        <Input
                            dir="ltr"
                            type="number"
                            min={1}
                            max={1440}
                            step={1}
                            value={form.data.default_duration_minutes}
                            onChange={(event) =>
                                form.setData(
                                    'default_duration_minutes',
                                    event.target.value,
                                )
                            }
                        />
                        <span className="text-sm text-muted-foreground">
                            {t('Empty uses the catalog service duration.')}
                        </span>
                        <InputError
                            message={form.errors.default_duration_minutes}
                        />
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={form.processing}>{t('Save')}</Button>
                        {editing && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => edit(null)}
                            >
                                {t('Cancel')}
                            </Button>
                        )}
                    </div>
                </form>
            )}
            <InputError message={errors.is_active} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {columns.map((label) => (
                                <th
                                    key={label}
                                    scope="col"
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {services.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <td className="p-3">
                                    <bdi>{row.code}</bdi>
                                </td>
                                <th scope="row" className="p-3 text-start">
                                    <CatalogName
                                        canonical={row.display_name}
                                        translated={
                                            row.localized_name ?? undefined
                                        }
                                    />
                                    {canViewPrices && (
                                        <Link
                                            className="block font-normal underline underline-offset-2"
                                            href={`${clinicUrl(row.clinic_id)}/${row.id}/prices`}
                                        >
                                            {t('Prices')}
                                        </Link>
                                    )}
                                </th>
                                <td className="p-3">
                                    {row.service_name ? (
                                        <CatalogName
                                            canonical={row.service_name}
                                            translated={
                                                row.service_localized_name ??
                                                undefined
                                            }
                                        />
                                    ) : (
                                        '—'
                                    )}
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.default_duration_minutes ??
                                            row.catalog_duration_minutes ??
                                            '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {t(row.is_active ? 'Active' : 'Inactive')}
                                </td>
                                {allClinics && (
                                    <td className="p-3">
                                        <Link
                                            className="underline underline-offset-2"
                                            href={clinicUrl(row.clinic_id)}
                                        >
                                            <bdi>{row.clinic_name}</bdi>
                                        </Link>
                                    </td>
                                )}
                                {showActions && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            {canManageTranslations && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setTranslatingId(row.id)
                                                    }
                                                >
                                                    {t('Translations')}
                                                </Button>
                                            )}
                                            {canManage && (
                                                <>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <a
                                                            href="#clinic-service-editor"
                                                            onClick={() =>
                                                                edit(row)
                                                            }
                                                        >
                                                            {t(
                                                                'Change clinic service',
                                                            )}
                                                        </a>
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            router.patch(
                                                                `${url}/${row.id}/status`,
                                                                {
                                                                    is_active:
                                                                        !row.is_active,
                                                                },
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            row.is_active
                                                                ? 'Deactivate'
                                                                : 'Reactivate',
                                                        )}
                                                    </Button>
                                                </>
                                            )}
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {services.data.length === 0 && (
                            <tr>
                                <td colSpan={columns.length} className="p-3">
                                    {t('No clinic services found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {services.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {services.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={services.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {services.current_page} / {services.last_page}
                    </bdi>
                    {services.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={services.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
            {translating && (
                <ServiceTranslationsDialog
                    key={translating.id}
                    code={translating.code}
                    name={translating.display_name}
                    locales={translationLocales}
                    translations={translating.translations ?? []}
                    endpoint={`${url}/${translating.id}/translations`}
                    close={() => setTranslatingId(null)}
                />
            )}
        </section>
    );
}
