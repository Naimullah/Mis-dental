import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { translate, useTrans } from '@/lib/i18n';

type Status = 'pending' | 'approved' | 'rejected';
type Row = {
    id: number;
    locale_code: string;
    translation_key: string;
    message_text: string;
    review_status: Status;
    version: string;
};
type Filters = {
    q: string | null;
    locale: string | null;
    status: string | null;
    sort: string;
    direction: string;
};

const statusLabels: Record<Status, string> = {
    pending: 'Pending',
    approved: 'Approved',
    rejected: 'Rejected',
};
const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';

export default function ClinicUiTranslations({
    clinic,
    clinicUiTranslationsUrl: url,
    filters,
    overrides,
    catalog,
    eligibleLocales,
    canEdit,
    canReview,
}: {
    clinic: { id: number; name: string };
    clinicUiTranslationsUrl: string;
    filters: Filters;
    overrides: {
        data: Row[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    catalog: Record<string, string>;
    eligibleLocales: string[];
    canEdit: boolean;
    canReview: boolean;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [busy, setBusy] = useState(false);
    const [reviewError, setReviewError] = useState('');
    const form = useForm({
        locale_code: '',
        translation_key: '',
        message_text: '',
    });
    const source = catalog[form.data.translation_key];

    function review(row: Row, decision: 'approved' | 'rejected') {
        setReviewError('');
        setBusy(true);
        router.patch(
            url + '/' + row.id + '/review',
            { decision, version: row.version },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setReviewError(Object.values(errors).join(' ')),
                onFinish: () => setBusy(false),
            },
        );
    }

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.put(url, { preserveScroll: true, onSuccess: () => form.reset() });
    }

    function preview(text: string) {
        return translate({ preview: text }, 'preview', { clinic: clinic.name });
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Interface translations')} />
            <Heading
                title={t('Interface translations')}
                description={clinic.name}
            />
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
                        value={query.q ?? ''}
                        maxLength={100}
                        onChange={(event) =>
                            setQuery({ ...query, q: event.target.value })
                        }
                    />
                </label>
                <label>
                    {t('Language')}
                    <Input
                        value={query.locale ?? ''}
                        dir="ltr"
                        maxLength={20}
                        onChange={(event) =>
                            setQuery({ ...query, locale: event.target.value })
                        }
                    />
                </label>
                <label className="grid gap-1">
                    {t('Status')}
                    <select
                        className={selectStyle}
                        value={query.status ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, status: event.target.value })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        {Object.entries(statusLabels).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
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
                        <option value="updated_at">{t('Updated at')}</option>
                        <option value="translation_key">
                            {t('Translation key')}
                        </option>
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
            {canEdit && eligibleLocales.length > 0 && (
                <form
                    id="translation-editor"
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={save}
                >
                    <label className="grid gap-1">
                        {t('Language')}
                        <select
                            className={selectStyle}
                            required
                            value={form.data.locale_code}
                            onChange={(event) =>
                                form.setData('locale_code', event.target.value)
                            }
                        >
                            <option value="">{t('Choose a language')}</option>
                            {eligibleLocales.map((code) => (
                                <option key={code} value={code}>
                                    {code}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.locale_code} />
                    </label>
                    <label className="grid gap-1">
                        {t('Translation key')}
                        <select
                            className={selectStyle}
                            required
                            dir="ltr"
                            value={form.data.translation_key}
                            onChange={(event) =>
                                form.setData(
                                    'translation_key',
                                    event.target.value,
                                )
                            }
                        >
                            <option value="">
                                {t('Choose a translation key')}
                            </option>
                            {Object.keys(catalog).map((key) => (
                                <option key={key} value={key}>
                                    {key}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.translation_key} />
                    </label>
                    {source && (
                        <p className="text-sm">
                            {t('Original message')} <bdi>{source}</bdi>
                        </p>
                    )}
                    <label className="grid gap-1">
                        {t('Message')}
                        <textarea
                            className="min-h-20 rounded-md border bg-background p-2"
                            required
                            maxLength={1000}
                            dir="auto"
                            value={form.data.message_text}
                            onChange={(event) =>
                                form.setData('message_text', event.target.value)
                            }
                        />
                        <InputError message={form.errors.message_text} />
                    </label>
                    {form.data.message_text && (
                        <p>
                            {t('Preview')}{' '}
                            <bdi>{preview(form.data.message_text)}</bdi>
                        </p>
                    )}
                    <Button disabled={form.processing}>
                        {t('Submit for review')}
                    </Button>
                    {form.recentlySuccessful && (
                        <p role="status">{t('Saved.')}</p>
                    )}
                    <InputError
                        message={Object.values(form.errors).join(' ')}
                    />
                </form>
            )}
            <InputError message={reviewError} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-start text-sm">
                    <thead>
                        <tr className="border-b">
                            <th scope="col" className="p-3 text-start">
                                {t('Translation key')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Preview')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Status')}
                            </th>
                            {(canEdit || canReview) && (
                                <th scope="col" className="p-3 text-start">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {overrides.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>{row.translation_key}</bdi>{' '}
                                    <bdi>{row.locale_code}</bdi>
                                </th>
                                <td className="p-3">
                                    <bdi>{preview(row.message_text)}</bdi>
                                    {catalog[row.translation_key] && (
                                        <p className="text-muted-foreground">
                                            {t('Original message')}{' '}
                                            <bdi>
                                                {catalog[row.translation_key]}
                                            </bdi>
                                        </p>
                                    )}
                                </td>
                                <td className="p-3">
                                    {t(statusLabels[row.review_status])}
                                </td>
                                {(canEdit || canReview) && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            {canEdit &&
                                                eligibleLocales.includes(
                                                    row.locale_code,
                                                ) &&
                                                catalog[
                                                    row.translation_key
                                                ] && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <a
                                                            href="#translation-editor"
                                                            onClick={() => {
                                                                form.clearErrors();
                                                                form.setData({
                                                                    locale_code:
                                                                        row.locale_code,
                                                                    translation_key:
                                                                        row.translation_key,
                                                                    message_text:
                                                                        row.message_text,
                                                                });
                                                            }}
                                                        >
                                                            {t('Edit')}
                                                        </a>
                                                    </Button>
                                                )}
                                            {canReview &&
                                                row.review_status ===
                                                    'pending' && (
                                                    <>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={
                                                                busy ||
                                                                !eligibleLocales.includes(
                                                                    row.locale_code,
                                                                ) ||
                                                                !catalog[
                                                                    row
                                                                        .translation_key
                                                                ]
                                                            }
                                                            onClick={() =>
                                                                review(
                                                                    row,
                                                                    'approved',
                                                                )
                                                            }
                                                        >
                                                            {t('Approve')}
                                                        </Button>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={busy}
                                                            onClick={() =>
                                                                review(
                                                                    row,
                                                                    'rejected',
                                                                )
                                                            }
                                                        >
                                                            {t('Reject')}
                                                        </Button>
                                                    </>
                                                )}
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {overrides.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={canEdit || canReview ? 4 : 3}
                                    className="p-3"
                                >
                                    {t('No translation overrides found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {(overrides.prev_page_url || overrides.next_page_url) && (
                <nav aria-label={t('Pagination')} className="flex gap-3">
                    {overrides.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={overrides.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    {overrides.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={overrides.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
