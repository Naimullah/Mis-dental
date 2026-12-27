import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { FileText, Upload, Download } from 'lucide-react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const types = {
    receipt: 'Receipt',
    invoice: 'Invoice',
    contract: 'Contract document',
    other: 'Other',
};
type Document = {
    id: number;
    document_type: keyof typeof types;
    uploader: string;
    created_at: string;
};
type Filters = {
    q: string;
    type: string;
    state: 'active' | 'archived';
    sort: 'document_type' | 'created_at';
    dir: 'asc' | 'desc';
};
type Props = {
    clinic: { id: number; name: string };
    expense: { id: number; expense_no: string; title: string };
    documents: Paginated<Document>;
    filters: Filters;
    canCreate: boolean;
    canUpdate: boolean;
};
const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-background px-2 text-sm';
const labelClass = 'grid min-w-0 gap-1.5 text-sm font-medium';

export default function ExpenseDocuments({
    clinic,
    expense,
    documents,
    filters,
    canCreate,
    canUpdate,
}: Props) {
    const { t, direction, locale } = useTrans();
    const expenses = '/clinic/' + clinic.id + '/expenses';
    const base = expenses + '/' + expense.id + '/documents';
    const archived = filters.state === 'archived';
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [editing, setEditing] = useState<number | null>(null);
    const [picker, setPicker] = useState(0);
    const upload = useForm<{ document_type: string; file: File | null }>({
        document_type: '',
        file: null,
    });
    const busy = loading || upload.processing;
    const typeOptions = Object.entries(types).map(([value, label]) => (
        <option key={value} value={value}>
            {t(label)}
        </option>
    ));
    const options = {
        preserveScroll: true,
        onStart: () => {
            setLoading(true);
            setError('');
        },
        onFinish: () => setLoading(false),
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0] ?? ''),
        onSuccess: () => setEditing(null),
    };
    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        setError('');
        upload.post(base, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                upload.reset();
                setPicker((n) => n + 1);
                setEditing(null);
            },
        });
    };
    const date = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });

    return (
        <main
            className="mx-auto w-full max-w-5xl min-w-0 space-y-5 p-4 md:p-6"
            dir={direction}
            aria-busy={busy}
        >
            <Head title={t('Expense documents')} />
            <Link
                href={expenses}
                className="text-sm text-muted-foreground underline underline-offset-4"
            >
                {t('Back to expenses')}
            </Link>
            <header className="mt-4">
                <Heading
                    title={t('Expense documents')}
                    description={clinic.name}
                />
                <div className="flex flex-wrap items-center gap-2 text-sm">
                    <bdi className="rounded-md bg-muted px-2 py-1 font-mono wrap-anywhere">
                        {expense.expense_no}
                    </bdi>
                    <bdi className="min-w-0 font-medium wrap-anywhere">
                        {expense.title}
                    </bdi>
                </div>
            </header>
            {canCreate && (
                <form
                    onSubmit={submit}
                    className="space-y-3 rounded-xl border p-4"
                >
                    <h2 className="font-semibold">{t('Upload document')}</h2>
                    <div className="grid items-start gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_2fr_auto]">
                        <label className={labelClass}>
                            {t('Document type')}
                            <select
                                className={selectClass}
                                name="document_type"
                                value={upload.data.document_type}
                                required
                                onChange={(event) =>
                                    upload.setData(
                                        'document_type',
                                        event.target.value,
                                    )
                                }
                            >
                                <option value="">
                                    {t('Choose a document type.')}
                                </option>
                                {typeOptions}
                            </select>
                            <InputError message={upload.errors.document_type} />
                        </label>
                        <label className={labelClass}>
                            {t('File')}
                            <Input
                                key={picker}
                                type="file"
                                name="file"
                                required
                                accept=".pdf,.jpg,.jpeg,.png"
                                aria-describedby="file-hint"
                                onChange={(event) =>
                                    upload.setData(
                                        'file',
                                        event.target.files?.[0] ?? null,
                                    )
                                }
                            />
                            <InputError message={upload.errors.file} />
                        </label>
                        <Button
                            type="submit"
                            className="lg:mt-6"
                            disabled={busy}
                        >
                            <Upload aria-hidden />
                            {t('Upload')}
                        </Button>
                    </div>
                    <p id="file-hint" className="text-sm text-muted-foreground">
                        {t('Choose a PDF, JPG or PNG up to 2 MB.')}
                    </p>
                </form>
            )}
            <section className="space-y-3">
                <form
                    key={JSON.stringify(filters)}
                    className="grid min-w-0 gap-2 sm:grid-cols-2 lg:grid-cols-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        router.get(
                            base,
                            Object.fromEntries(
                                new FormData(event.currentTarget).entries(),
                            ),
                            options,
                        );
                    }}
                >
                    <Input
                        type="search"
                        dir="auto"
                        name="q"
                        defaultValue={filters.q}
                        aria-label={t('Search by type or uploader')}
                        placeholder={t('Search by type or uploader')}
                        className="lg:col-span-2"
                    />
                    <select
                        className={selectClass}
                        name="type"
                        aria-label={t('Document type')}
                        defaultValue={filters.type}
                    >
                        <option value="">{t('All types')}</option>
                        {typeOptions}
                    </select>
                    <select
                        className={selectClass}
                        name="state"
                        aria-label={t('Status')}
                        defaultValue={filters.state}
                    >
                        <option value="active">{t('Active')}</option>
                        <option value="archived">{t('Archived')}</option>
                    </select>
                    <select
                        className={selectClass}
                        name="sort"
                        aria-label={t('Sort by')}
                        defaultValue={filters.sort}
                    >
                        <option value="created_at">{t('Upload date')}</option>
                        <option value="document_type">
                            {t('Document type')}
                        </option>
                    </select>
                    <select
                        className={selectClass}
                        name="dir"
                        aria-label={t('Order')}
                        defaultValue={filters.dir}
                    >
                        <option value="desc">{t('Descending')}</option>
                        <option value="asc">{t('Ascending')}</option>
                    </select>
                    <Button type="submit" disabled={busy}>
                        {t('Search')}
                    </Button>
                    <Button
                        type="button"
                        disabled={busy}
                        variant="outline"
                        onClick={() => router.get(base, {}, options)}
                    >
                        {t('Reset')}
                    </Button>
                </form>
                {busy && <p role="status">{t('Loading…')}</p>}
                {error && (
                    <p role="alert" className="text-sm text-destructive">
                        {error}
                    </p>
                )}
                {!busy && !documents.data.length && (
                    <p
                        role="status"
                        className="rounded-xl border border-dashed p-8 text-center text-muted-foreground"
                    >
                        {t('No expense documents found.')}
                    </p>
                )}
                <ul className="divide-y rounded-xl border empty:hidden">
                    {documents.data.map((row) => {
                        const url = base + '/' + row.id;
                        return (
                            <li
                                key={row.id}
                                className="flex flex-wrap items-center justify-between gap-3 p-4"
                            >
                                <div className="flex min-w-0 items-center gap-3">
                                    <FileText
                                        className="size-5 shrink-0 text-muted-foreground"
                                        aria-hidden
                                    />
                                    <div className="min-w-0">
                                        <h3 className="font-medium">
                                            {t(types[row.document_type])}{' '}
                                            <bdi className="text-sm text-muted-foreground">
                                                #{row.id}
                                            </bdi>
                                        </h3>
                                        <p className="text-sm wrap-anywhere text-muted-foreground">
                                            <bdi>{row.uploader}</bdi> ·{' '}
                                            <time dateTime={row.created_at}>
                                                {date.format(
                                                    new Date(row.created_at),
                                                )}
                                            </time>
                                        </p>
                                    </div>
                                </div>
                                {editing === row.id &&
                                canUpdate &&
                                !archived ? (
                                    <form
                                        className="flex min-w-0 flex-wrap gap-2"
                                        onSubmit={(event) => {
                                            event.preventDefault();
                                            const value = new FormData(
                                                event.currentTarget,
                                            ).get('document_type');
                                            router.put(
                                                url,
                                                {
                                                    document_type:
                                                        String(value),
                                                },
                                                options,
                                            );
                                        }}
                                    >
                                        <select
                                            className={selectClass}
                                            name="document_type"
                                            defaultValue={row.document_type}
                                            aria-label={t('Document type')}
                                        >
                                            {typeOptions}
                                        </select>
                                        <Button type="submit" disabled={busy}>
                                            {t('Save')}
                                        </Button>
                                        <Button
                                            type="button"
                                            disabled={busy}
                                            variant="outline"
                                            onClick={() => {
                                                setEditing(null);
                                                setError('');
                                            }}
                                        >
                                            {t('Cancel')}
                                        </Button>
                                    </form>
                                ) : (
                                    <div className="flex flex-wrap gap-2">
                                        {!archived && (
                                            <Button
                                                asChild
                                                size="sm"
                                                variant="outline"
                                            >
                                                <a href={url + '/download'}>
                                                    <Download aria-hidden />
                                                    {t('Download')}
                                                </a>
                                            </Button>
                                        )}
                                        {canUpdate &&
                                            (archived ? (
                                                <Button
                                                    size="sm"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        router.post(
                                                            url + '/restore',
                                                            {},
                                                            options,
                                                        )
                                                    }
                                                >
                                                    {t('Restore')}
                                                </Button>
                                            ) : (
                                                <>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={busy}
                                                        onClick={() => {
                                                            setError('');
                                                            setEditing(row.id);
                                                        }}
                                                    >
                                                        {t('Change type')}
                                                    </Button>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            router.delete(
                                                                url,
                                                                options,
                                                            )
                                                        }
                                                    >
                                                        {t('Archive')}
                                                    </Button>
                                                </>
                                            ))}
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
                {documents.last_page > 1 && (
                    <nav className="flex flex-wrap items-center justify-between gap-2">
                        <Button
                            variant="outline"
                            disabled={busy || !documents.prev_page_url}
                            onClick={() =>
                                documents.prev_page_url &&
                                router.get(documents.prev_page_url, {}, options)
                            }
                        >
                            {t('Previous')}
                        </Button>
                        <span dir="ltr">
                            {documents.current_page} / {documents.last_page}
                        </span>
                        <Button
                            variant="outline"
                            disabled={busy || !documents.next_page_url}
                            onClick={() =>
                                documents.next_page_url &&
                                router.get(documents.next_page_url, {}, options)
                            }
                        >
                            {t('Next')}
                        </Button>
                    </nav>
                )}
            </section>
        </main>
    );
}
