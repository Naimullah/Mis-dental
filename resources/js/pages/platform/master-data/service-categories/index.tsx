import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { CatalogName } from '@/components/catalog-translations-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { CategoryTranslationDialog } from '@/components/service-categories/category-translation-dialog';
import type { CategoryTranslationLocale } from '@/components/service-categories/category-translation-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const url = '/platform/master-data/service-categories';

type Category = {
    id: number;
    code: string;
    name: string;
    parent_id: number | null;
    parent_name?: string | null;
    localized_name?: string | null;
    parent_localized_name?: string | null;
    translations?: { locale_code: string; display_name: string }[];
    is_active: boolean;
};
type ParentOption = {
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

export default function ServiceCategories({
    filters,
    categories,
    parentOptions = [],
    canManage,
    canManageTranslations = false,
    translationLocales = [],
}: {
    filters: Filters;
    categories: {
        data: Category[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    parentOptions?: ParentOption[];
    canManage: boolean;
    canManageTranslations?: boolean;
    translationLocales?: CategoryTranslationLocale[];
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Category | null>(null);
    const [translating, setTranslating] = useState<Category | null>(null);
    const form = useForm({ code: '', name: '', parent_id: '' });
    const { errors: pageErrors } = usePage().props;
    const errors = (pageErrors ?? {}) as Record<string, string>;

    function edit(category: Category | null) {
        setEditing(category);
        form.clearErrors();
        form.setData({
            code: category?.code ?? '',
            name: category?.name ?? '',
            parent_id: category?.parent_id ? String(category.parent_id) : '',
        });
    }

    const translatable = (row: Category) =>
        canManageTranslations &&
        (translationLocales.some((locale) => locale.is_active) ||
            Boolean(row.translations?.length));
    const showActions = canManage || canManageTranslations;

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Service categories')} />
            <Heading title={t('Service categories')} />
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
                    id="category-editor"
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        // The code is fixed once created, so it is not sent again.
                        if (editing) {
                            form.transform(({ code, ...data }) => {
                                void code;
                                return data;
                            });
                            form.put(`${url}/${editing.id}`, options);
                        } else {
                            form.transform((data) => data);
                            form.post(url, options);
                        }
                    }}
                >
                    <h2 className="font-medium">
                        {t(
                            editing
                                ? 'Change service category'
                                : 'Add service category',
                        )}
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
                        {t('Name')}
                        <Input
                            dir="auto"
                            required
                            maxLength={160}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </label>
                    <label className="grid gap-1">
                        {t('Parent category')}
                        <select
                            className={selectStyle}
                            value={form.data.parent_id}
                            onChange={(event) =>
                                form.setData('parent_id', event.target.value)
                            }
                        >
                            <option value="">{t('No parent')}</option>
                            {parentOptions
                                .filter(
                                    (option) =>
                                        option.id !== editing?.id &&
                                        (option.is_active ||
                                            String(option.id) ===
                                                form.data.parent_id),
                                )
                                .map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                        </select>
                        <InputError message={form.errors.parent_id} />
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
                            {['Code', 'Name', 'Parent category', 'Status']
                                .concat(showActions ? ['Actions'] : [])
                                .map((label) => (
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
                        {categories.data.map((row) => (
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
                                    {row.parent_name ? (
                                        <CatalogName
                                            canonical={row.parent_name}
                                            translated={
                                                row.parent_localized_name ??
                                                undefined
                                            }
                                        />
                                    ) : (
                                        '—'
                                    )}
                                </td>
                                <td className="p-3">
                                    {t(row.is_active ? 'Active' : 'Inactive')}
                                </td>
                                {showActions && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            {translatable(row) && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setTranslating(row)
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
                                                            href="#category-editor"
                                                            onClick={() =>
                                                                edit(row)
                                                            }
                                                        >
                                                            {t(
                                                                'Change service category',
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
                        {categories.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={showActions ? 5 : 4}
                                    className="p-3"
                                >
                                    {t('No service categories found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {categories.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {categories.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={categories.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {categories.current_page} / {categories.last_page}
                    </bdi>
                    {categories.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={categories.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
            {translating && (
                <CategoryTranslationDialog
                    category={translating}
                    locales={translationLocales}
                    close={() => setTranslating(null)}
                />
            )}
        </section>
    );
}
