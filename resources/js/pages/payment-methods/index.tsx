import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

type Method = {
    code: string;
    english_name: string;
    is_active: boolean;
    deleted_at: string | null;
};
type Editor =
    | { action: 'store' }
    | { action: 'update' | 'archive' | 'restore'; method: Method };
type Props = {
    methods: Paginated<Method>;
    filters: {
        q?: string | null;
        status?: string;
        sort?: string;
        direction?: string;
    };
    base: string;
    abilities: Record<Editor['action'], boolean>;
    catalogOnly: boolean;
    protectedMethods: Record<string, string>;
};

const actions = {
    store: 'Add payment method',
    update: 'Edit payment method',
    archive: 'Archive payment method',
    restore: 'Restore payment method',
};

function EditorDialog({
    editor,
    base,
    close,
    done,
}: {
    editor: Editor;
    base: string;
    close: () => void;
    done: () => void;
}) {
    const { t, direction } = useTrans();
    const method = editor.action === 'store' ? null : editor.method;
    const editing = editor.action === 'store' || editor.action === 'update';
    const form = useForm({
        code: method?.code ?? '',
        english_name: method?.english_name ?? '',
        is_active: method?.is_active ?? true,
    });
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (form.processing) return;
        const element = event.currentTarget;
        const options = {
            preserveScroll: true,
            onSuccess: done,
            onError: () => {
                requestAnimationFrame(() =>
                    element
                        .querySelector<HTMLElement>(
                            '[aria-invalid="true"],[role="alert"]',
                        )
                        ?.focus(),
                );
            },
        };
        if (editor.action === 'store') {
            form.post(base, options);
        } else if (editor.action === 'update') {
            form.transform(({ english_name, is_active }) => ({
                english_name,
                is_active,
            }));
            form.put(base + '/' + editor.method.code, options);
        } else {
            form.transform(() => ({}));
            form.patch(
                base + '/' + editor.method.code + '/' + editor.action,
                options,
            );
        }
    }
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) close();
            }}
        >
            <DialogContent
                dir={direction}
                className="max-h-[calc(100dvh-2rem)] overflow-y-auto [overflow-wrap:anywhere]"
            >
                <DialogHeader>
                    <DialogTitle>{t(actions[editor.action])}</DialogTitle>
                    <DialogDescription>
                        {editor.action === 'archive'
                            ? t(
                                  'Archived methods cannot be used for new payments.',
                              )
                            : editor.action === 'restore'
                              ? t(
                                    'Restored methods remain inactive until enabled.',
                                )
                              : t('Changes apply to all clinics.')}
                    </DialogDescription>
                </DialogHeader>
                <form
                    onSubmit={submit}
                    className="space-y-4"
                    aria-busy={form.processing}
                >
                    {method ? (
                        <p>
                            <bdi dir="ltr" className="font-mono">
                                {method.code}
                            </bdi>{' '}
                            · <bdi>{method.english_name}</bdi>
                        </p>
                    ) : (
                        <label className="block space-y-1 text-sm">
                            {t('Code')}
                            <Input
                                dir="ltr"
                                required
                                maxLength={40}
                                autoComplete="off"
                                disabled={form.processing}
                                value={form.data.code}
                                onChange={(e) =>
                                    form.setData(
                                        'code',
                                        e.target.value.toUpperCase(),
                                    )
                                }
                                aria-invalid={!!form.errors.code}
                                aria-describedby="code-hint"
                            />
                            <span
                                id="code-hint"
                                className="text-muted-foreground"
                            >
                                {t(
                                    'Start with a letter. Use A–Z, digits and underscores. Codes cannot change.',
                                )}
                            </span>
                        </label>
                    )}
                    <InputError
                        role="alert"
                        tabIndex={-1}
                        message={form.errors.code}
                    />
                    {editing && (
                        <>
                            <label className="block space-y-1 text-sm">
                                {t('English name')}
                                <Input
                                    dir="ltr"
                                    lang="en"
                                    required
                                    maxLength={160}
                                    disabled={form.processing}
                                    value={form.data.english_name}
                                    onChange={(e) =>
                                        form.setData(
                                            'english_name',
                                            e.target.value,
                                        )
                                    }
                                    aria-invalid={!!form.errors.english_name}
                                />
                            </label>
                            <InputError
                                role="alert"
                                tabIndex={-1}
                                message={form.errors.english_name}
                            />
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={form.data.is_active}
                                    disabled={form.processing}
                                    onChange={(e) =>
                                        form.setData(
                                            'is_active',
                                            e.target.checked,
                                        )
                                    }
                                />
                                {t('Active')}
                            </label>
                            <InputError
                                role="alert"
                                tabIndex={-1}
                                message={form.errors.is_active}
                            />
                        </>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                            onClick={close}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button
                            type="submit"
                            variant={
                                editor.action === 'archive'
                                    ? 'destructive'
                                    : 'default'
                            }
                            disabled={
                                form.processing ||
                                (editor.action === 'update' && !form.isDirty)
                            }
                        >
                            {form.processing
                                ? t('Saving…')
                                : editing
                                  ? t('Save')
                                  : t(
                                        editor.action === 'archive'
                                            ? 'Archive'
                                            : 'Restore',
                                    )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function PaymentMethods({
    methods,
    filters,
    base,
    abilities,
    catalogOnly,
    protectedMethods,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const [notice, setNotice] = useState('');
    const [q, setQ] = useState(filters.q ?? '');
    const [status, setStatus] = useState(filters.status ?? 'all');
    const [sort, setSort] = useState(filters.sort ?? 'code');
    const [order, setOrder] = useState(filters.direction ?? 'asc');
    function visit(url: string, data: Record<string, string> = {}) {
        setNotice('');
        router.get(url, data, {
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    }
    const select = 'h-9 min-w-0 rounded-md border bg-background px-2 text-sm';
    return (
        <section
            dir={direction}
            className="mx-auto w-full max-w-6xl min-w-0 space-y-5 p-4 md:p-6"
        >
            <Head title={t('Payment methods')} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading
                    variant="small"
                    title={t('Payment methods')}
                    description={
                        catalogOnly
                            ? t(
                                  'Available for patient payments in this branch.',
                              )
                            : t('Manage payment options shared by all clinics.')
                    }
                />
                {abilities.store && (
                    <Button
                        disabled={loading}
                        onClick={() => setEditor({ action: 'store' })}
                    >
                        {t('Add payment method')}
                    </Button>
                )}
            </div>
            <form
                role="search"
                className="grid min-w-0 grid-cols-2 gap-2 rounded-xl border bg-muted/30 p-3 lg:flex lg:flex-wrap"
                onSubmit={(e) => {
                    e.preventDefault();
                    visit(base, { q, status, sort, direction: order });
                }}
            >
                <Input
                    type="search"
                    maxLength={160}
                    aria-label={t('Search by code or English name')}
                    placeholder={t('Search by code or English name')}
                    className="col-span-2 lg:w-auto lg:flex-1"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                />
                {!catalogOnly && (
                    <select
                        aria-label={t('Status')}
                        className={select}
                        value={status}
                        onChange={(e) => setStatus(e.target.value)}
                    >
                        <option value="all">{t('All statuses')}</option>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Inactive')}</option>
                        <option value="archived">{t('Archived')}</option>
                    </select>
                )}
                <select
                    aria-label={t('Sort by')}
                    className={select}
                    value={sort}
                    onChange={(e) => setSort(e.target.value)}
                >
                    <option value="code">{t('Code')}</option>
                    <option value="english_name">{t('English name')}</option>
                    {!catalogOnly && (
                        <option value="is_active">{t('Status')}</option>
                    )}
                </select>
                <select
                    aria-label={t('Sort direction')}
                    className={select}
                    value={order}
                    onChange={(e) => setOrder(e.target.value)}
                >
                    <option value="asc">{t('Ascending')}</option>
                    <option value="desc">{t('Descending')}</option>
                </select>
                <Button disabled={loading} type="submit">
                    {t('Search')}
                </Button>
                <Button
                    disabled={loading}
                    variant="outline"
                    type="button"
                    onClick={() => visit(base)}
                >
                    {t('Reset')}
                </Button>
            </form>
            <div role="status" className="text-sm text-muted-foreground">
                {loading ? t('Loading…') : notice}
            </div>
            <ul aria-busy={loading} className="divide-y rounded-xl border">
                {methods.data.map((method) => {
                    const archived = !!method.deleted_at;
                    const standard = protectedMethods[method.code];
                    const name =
                        standard === method.english_name
                            ? t(standard)
                            : method.english_name;
                    return (
                        <li
                            key={method.code}
                            className="flex flex-wrap items-center gap-3 p-4"
                        >
                            <div className="min-w-0 flex-1 basis-48 [overflow-wrap:anywhere]">
                                <p className="font-medium">
                                    <bdi>{name}</bdi>
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    <bdi dir="ltr" className="font-mono">
                                        {method.code}
                                    </bdi>
                                    {name !== method.english_name && (
                                        <>
                                            {' '}
                                            · <bdi>{method.english_name}</bdi>
                                        </>
                                    )}
                                </p>
                            </div>
                            {!catalogOnly && (
                                <span
                                    className={
                                        method.is_active
                                            ? 'rounded-full bg-emerald-500/10 px-2 py-1 text-xs text-emerald-800 dark:text-emerald-300'
                                            : 'rounded-full bg-muted px-2 py-1 text-xs'
                                    }
                                >
                                    {t(
                                        archived
                                            ? 'Archived'
                                            : method.is_active
                                              ? 'Active'
                                              : 'Inactive',
                                    )}
                                </span>
                            )}
                            {!archived && abilities.update && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        setEditor({ action: 'update', method })
                                    }
                                >
                                    {t('Edit')}
                                </Button>
                            )}
                            {!archived &&
                                !standard &&
                                !method.is_active &&
                                abilities.archive && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            setEditor({
                                                action: 'archive',
                                                method,
                                            })
                                        }
                                    >
                                        {t('Archive')}
                                    </Button>
                                )}
                            {archived && abilities.restore && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setEditor({ action: 'restore', method })
                                    }
                                >
                                    {t('Restore')}
                                </Button>
                            )}
                        </li>
                    );
                })}
                {!methods.data.length && (
                    <li className="p-8 text-center text-muted-foreground">
                        {t('No payment methods found.')}
                    </li>
                )}
            </ul>
            <nav
                className="flex flex-wrap items-center justify-between gap-2 text-sm"
                aria-label={t('Pagination')}
            >
                <Button
                    variant="outline"
                    size="sm"
                    disabled={loading || !methods.prev_page_url}
                    onClick={() => visit(methods.prev_page_url!)}
                >
                    {t('Previous')}
                </Button>
                <span>
                    {t('Page :page of :total', {
                        page: methods.current_page,
                        total: methods.last_page,
                    })}
                </span>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={loading || !methods.next_page_url}
                    onClick={() => visit(methods.next_page_url!)}
                >
                    {t('Next')}
                </Button>
            </nav>
            {editor && (
                <EditorDialog
                    base={base}
                    editor={editor}
                    close={() => setEditor(null)}
                    done={() => {
                        setEditor(null);
                        setNotice(t('Payment method saved.'));
                    }}
                />
            )}
        </section>
    );
}
