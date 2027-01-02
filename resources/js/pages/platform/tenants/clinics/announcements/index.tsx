import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import { TranslationFields, type TranslationEditor } from './translations';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const textareaStyle = 'min-h-32 rounded-md border bg-background p-3 text-sm';

type Announcement = {
    id: number;
    branch_id: number | null;
    branch: string | null;
    title: string;
    body: string;
    status: 'draft' | 'published' | 'archived';
    published_at: string | null;
    expires_at: string | null;
    created_by: string | null;
    translation_count: number;
};
type Filters = {
    q: string | null;
    status: string | null;
    branch_id: number | string | null;
    sort: string;
    direction: string;
};

const blank = {
    title: '',
    body: '',
    branch_id: '',
    expires_at: '',
};

const statusLabel = {
    draft: 'Draft',
    published: 'Published',
    archived: 'Archived',
};

/** A stored UTC time as the value a datetime-local field expects, in the browser's zone. */
function localInput(iso: string | null): string {
    if (!iso) {
        return '';
    }

    const date = new Date(iso);

    return new Date(date.getTime() - date.getTimezoneOffset() * 60000)
        .toISOString()
        .slice(0, 16);
}

function utc(value: string): string | null {
    return value === '' ? null : new Date(value).toISOString();
}

export default function Announcements({
    clinic,
    url,
    filters,
    announcements,
    branches,
    canManage,
    canCreate,
    canPostClinicWide,
    translationEditor,
}: {
    clinic: { id: number; name: string };
    url: string;
    filters: Filters;
    announcements: {
        data: Announcement[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    branches: { id: number; name: string }[];
    canManage: boolean;
    canCreate: boolean;
    canPostClinicWide: boolean;
    translationEditor: TranslationEditor;
}) {
    const { t, direction, locale } = useTrans();
    const [busy, setBusy] = useState(false);
    const visit = {
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
    };
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Announcement | null>(null);
    const [publishAt, setPublishAt] = useState('');
    const form = useForm(blank);
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const formErrors: Record<string, string | undefined> = form.errors;

    function edit(row: Announcement | null) {
        setEditing(row);
        form.clearErrors();
        form.setData(
            row
                ? {
                      title: row.title,
                      body: row.body,
                      branch_id: row.branch_id ? String(row.branch_id) : '',
                      expires_at: localInput(row.expires_at),
                  }
                : blank,
        );
    }

    const when = (iso: string | null) =>
        iso ? new Date(iso).toLocaleString(locale) : '—';

    return (
        <section dir={direction} className="module-index" aria-busy={busy || form.processing}>
            {(busy || form.processing) && <p role="status">{t('Loading...')}</p>}
            <Head title={t('Announcements')} />
            <Link
                className="underline underline-offset-2"
                href="/platform/tenants/clinics"
            >
                {t('Back to clinics')}
            </Link>
            <Heading title={t('Announcements')} description={clinic.name} />
            <p className="text-sm text-muted-foreground">
                {t(
                    'Internal notices for clinic users. They are not published on a public website.',
                )}
            </p>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query, visit);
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
                        value={query.status ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, status: event.target.value })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        {Object.entries(statusLabel).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Branch')}
                    <select
                        className={selectStyle}
                        value={query.branch_id ?? ''}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                branch_id: event.target.value,
                            })
                        }
                    >
                        <option value="">{t('All')}</option>
                        {branches.map((branch) => (
                            <option key={branch.id} value={branch.id}>
                                {branch.name}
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
                        <option value="id">{t('Newest')}</option>
                        <option value="title">{t('Title')}</option>
                        <option value="status">{t('Status')}</option>
                        <option value="published_at">
                            {t('Publication time')}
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
            {(editing ? canManage : canCreate) && (
                <form
                    id="announcement-editor"
                    className="max-w-3xl space-y-3 rounded-md border p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        form.transform((data) => ({
                            title: data.title,
                            body: data.body,
                            branch_id: data.branch_id || null,
                            expires_at: utc(data.expires_at),
                        }));

                        if (editing) {
                            form.put(`${url}/${editing.id}`, options);
                        } else {
                            form.post(url, options);
                        }
                    }}
                >
                    <h2 className="font-medium">
                        {t(editing ? 'Edit announcement' : 'Add announcement')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Title')}
                        <Input
                            required
                            dir="auto"
                            maxLength={180}
                            value={form.data.title}
                            onChange={(event) =>
                                form.setData('title', event.target.value)
                            }
                        />
                        <InputError message={formErrors.title} />
                    </label>
                    <label className="grid gap-1">
                        {t('Text')}
                        <textarea
                            required
                            dir="auto"
                            maxLength={10000}
                            className={textareaStyle}
                            value={form.data.body}
                            onChange={(event) =>
                                form.setData('body', event.target.value)
                            }
                        />
                        <InputError message={formErrors.body} />
                    </label>
                    <label className="grid gap-1">
                        {t('Audience')}
                        <select
                            className={selectStyle}
                            required={!canPostClinicWide}
                            disabled={editing?.status === 'published'}
                            value={form.data.branch_id}
                            onChange={(event) =>
                                form.setData('branch_id', event.target.value)
                            }
                        >
                            {canPostClinicWide ? (
                                <option value="">{t('Whole clinic')}</option>
                            ) : (
                                <option value="" disabled>{t('Choose a branch')}</option>
                            )}
                            {branches.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.name}
                                </option>
                            ))}
                        </select>
                        <InputError message={formErrors.branch_id} />
                    </label>
                    <label className="grid gap-1">
                        {t('Expires at')}
                        <Input
                            type="datetime-local"
                            value={form.data.expires_at}
                            onChange={(event) =>
                                form.setData('expires_at', event.target.value)
                            }
                        />
                        <InputError message={formErrors.expires_at} />
                    </label>
                    <InputError message={formErrors.status} />
                    <div className="flex gap-2">
                        <Button disabled={busy || form.processing}>{t('Save')}</Button>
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
            {editing && (
                <TranslationFields
                    key={editing.id}
                    {...translationEditor}
                    rows={translationEditor.byPost[editing.id] ?? []}
                    readOnly={translationEditor.readOnly || editing.status === 'archived'}
                    url={url + '/' + editing.id + '/translations'}
                />
            )}
            {canManage && (
                <label className="grid max-w-xs gap-1">
                    {t('Publish at (empty means now)')}
                    <Input
                        type="datetime-local"
                        value={publishAt}
                        onChange={(event) => setPublishAt(event.target.value)}
                    />
                    <InputError message={errors.published_at} />
                </label>
            )}
            <InputError message={errors.status ?? errors.expires_at} />
            <div className="min-w-0 overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                'Title',
                                'Audience',
                                'Status',
                                'Publication time',
                                'Expires at',
                                'Created by',
                                'Actions',
                            ].map((label) => (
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
                        {announcements.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>{row.title}</bdi>
                                </th>
                                <td className="p-3">
                                    <bdi>{row.branch ?? t('Whole clinic')}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(statusLabel[row.status])}
                                </td>
                                <td className="p-3">
                                    {when(row.published_at)}
                                </td>
                                <td className="p-3">{when(row.expires_at)}</td>
                                <td className="p-3">
                                    <bdi>{row.created_by}</bdi>
                                </td>
                                <td className="p-3">
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            asChild
                                        >
                                            <Link
                                                href={`${url}/${row.id}/translations`}
                                            >
                                                {t('Translations')} (
                                                {row.translation_count})
                                            </Link>
                                        </Button>
                                        {canManage &&
                                            row.status !== 'archived' && (
                                                <>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <a
                                                            href="#announcement-editor"
                                                            onClick={() =>
                                                                edit(row)
                                                            }
                                                        >
                                                            {t('Edit')}
                                                        </a>
                                                    </Button>
                                                    {row.status === 'draft' && (
                                                        <Button
                                                            disabled={busy}
                                                            size="sm"
                                                            onClick={() =>
                                                                router.patch(
                                                                    `${url}/${row.id}/publish`,
                                                                    {
                                                                        published_at:
                                                                            utc(
                                                                                publishAt,
                                                                            ),
                                                                    },
                                                                    {
                                                                        ...visit,
                                                                        preserveScroll: true,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            {t('Publish')}
                                                        </Button>
                                                    )}
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={busy}
                                                        onClick={() => {
                                                            if (
                                                                window.confirm(
                                                                    t(
                                                                        'Archive this announcement? This cannot be undone.',
                                                                    ),
                                                                )
                                                            ) {
                                                                router.patch(
                                                                    `${url}/${row.id}/archive`,
                                                                    {},
                                                                    {
                                                                        ...visit,
                                                                        preserveScroll: true,
                                                                    },
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        {t('Archive')}
                                                    </Button>
                                                </>
                                            )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {announcements.data.length === 0 && (
                            <tr>
                                <td colSpan={7} className="p-3">
                                    {t('No announcements found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {announcements.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex flex-wrap items-center gap-3"
                >
                    {announcements.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={announcements.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {announcements.current_page} / {announcements.last_page}
                    </bdi>
                    {announcements.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={announcements.next_page_url}>
                                {t('Next')}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
