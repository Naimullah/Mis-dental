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
const url = '/platform/master-data/services';

type Service = {
    id: number;
    code: string;
    name: string;
    category_id: number;
    category_name: string;
    category_localized_name?: string | null;
    default_duration_minutes: number | null;
    is_active: boolean;
    localized_name?: string | null;
    translations?: Translation[];
};
type CategoryOption = { id: number; name: string; is_active: boolean };
type Filters = {
    q: string | null;
    category: string | number | null;
    state: string | null;
    sort: string;
    direction: string;
};

export default function Services({
    filters,
    services,
    categoryOptions = [],
    canManage,
    canManageTranslations = false,
    translationLocales = [],
}: {
    filters: Filters;
    services: {
        data: Service[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    categoryOptions?: CategoryOption[];
    canManage: boolean;
    canManageTranslations?: boolean;
    translationLocales?: TranslationLocale[];
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Service | null>(null);
    // The id, not the row, so the dialog reads the list as it is now.
    const [translatingId, setTranslatingId] = useState<number | null>(null);
    const translating = services.data.find((row) => row.id === translatingId);
    const showActions = canManage || canManageTranslations;
    const form = useForm({
        code: '',
        category_id: '',
        name: '',
        default_duration_minutes: '',
    });
    const { errors: pageErrors } = usePage().props;
    const errors = (pageErrors ?? {}) as Record<string, string>;
    const columns = [
        'Code',
        'Name',
        'Category',
        'Default duration (minutes)',
        'Status',
    ].concat(showActions ? ['Actions'] : []);

    function edit(service: Service | null) {
        setEditing(service);
        form.clearErrors();
        form.setData({
            code: service?.code ?? '',
            category_id: service ? String(service.category_id) : '',
            name: service?.name ?? '',
            default_duration_minutes: String(
                service?.default_duration_minutes ?? '',
            ),
        });
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Services')} />
            <Heading title={t('Services')} />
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
                    {t('Category')}
                    <select
                        className={selectStyle}
                        value={query.category ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, category: event.target.value })
                        }
                    >
                        <option value="">{t('All categories')}</option>
                        {categoryOptions.map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.name}
                            </option>
                        ))}
                    </select>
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
                        <option value="name">{t('Name')}</option>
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
                    id="service-editor"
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
                            default_duration_minutes:
                                data.default_duration_minutes || null,
                        }));
                        if (editing) form.put(`${url}/${editing.id}`, options);
                        else form.post(url, options);
                    }}
                >
                    <h2 className="font-medium">
                        {t(editing ? 'Change service' : 'Add service')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Code')}
                        <Input
                            dir="ltr"
                            required
                            readOnly={editing !== null}
                            maxLength={40}
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData('code', event.target.value)
                            }
                        />
                        <InputError message={form.errors.code} />
                    </label>
                    <label className="grid gap-1">
                        {t('Category')}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.category_id}
                            onChange={(event) =>
                                form.setData('category_id', event.target.value)
                            }
                        >
                            <option value="">{t('Choose a category')}</option>
                            {categoryOptions
                                .filter(
                                    (option) =>
                                        option.is_active ||
                                        option.id === editing?.category_id,
                                )
                                .map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                        </select>
                        <InputError message={form.errors.category_id} />
                    </label>
                    <label className="grid gap-1">
                        {t('Name')}
                        <Input
                            dir="auto"
                            required
                            maxLength={180}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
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
                                        canonical={row.name}
                                        translated={
                                            row.localized_name ?? undefined
                                        }
                                    />
                                </th>
                                <td className="p-3">
                                    <CatalogName
                                        canonical={row.category_name}
                                        translated={
                                            row.category_localized_name ??
                                            undefined
                                        }
                                    />
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.default_duration_minutes ?? '—'}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {t(row.is_active ? 'Active' : 'Inactive')}
                                </td>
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
                                                            href="#service-editor"
                                                            onClick={() =>
                                                                edit(row)
                                                            }
                                                        >
                                                            {t(
                                                                'Change service',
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
                                    {t('No services found.')}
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
                    name={translating.name}
                    locales={translationLocales}
                    translations={translating.translations ?? []}
                    endpoint={`${url}/${translating.id}/translations`}
                    close={() => setTranslatingId(null)}
                />
            )}
        </section>
    );
}
