import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

type Choice = { id: number; name: string; is_active: boolean };
type Branch = { id: number; name: string; currency_code: string };
const statuses = {
    recorded: 'Recorded',
    approved: 'Approved',
    rejected: 'Rejected',
    partly_paid: 'Partly paid',
    paid: 'Paid',
    void: 'Void',
};
const actions = {
    edit: 'Edit',
    approve: 'Approve',
    reject: 'Reject',
    void: 'Void expense',
    archive: 'Archive',
    restore: 'Restore',
};
type Action = keyof typeof actions;
type Expense = {
    id: number;
    title: string;
    branch_id: number;
    category_id: number;
    supplier_id: number | null;
    account_id: number | null;
    expense_no: string;
    expense_date: string;
    currency_code: string;
    amount: string;
    description: string | null;
    status: keyof typeof statuses;
    archived: boolean;
    can_view_documents: boolean;
    can_view_payments?: boolean;
    actions: Action[];
};
type Props = {
    clinic: { id: number; name: string };
    expenses: Paginated<Expense>;
    branches: Branch[];
    categories: Choice[];
    accounts: Choice[];
    suppliers: Choice[];
    currencies: Record<string, number>;
    access: { create: number[]; update: number[]; view: number[] };
    filters: {
        q: string;
        branch: number;
        category: number;
        state: string;
        sort: string;
        dir: string;
    };
};

const selectClass =
    'h-9 w-full min-w-0 rounded-md border bg-background px-2 text-sm';
const labelClass = 'grid min-w-0 gap-1.5 text-sm font-medium';
const nameOf = (items: { id: number; name: string }[], id: number | null) =>
    items.find((item) => item.id === id)?.name ?? (id ? '#' + id : '—');

export default function Expenses({
    clinic,
    expenses,
    branches,
    categories,
    suppliers,
    accounts,
    currencies,
    access,
    filters,
}: Props) {
    const { t, direction } = useTrans();
    const base = '/clinic/' + clinic.id + '/expenses';
    const [editor, setEditor] = useState<Expense | 'new' | null>(null);
    const [pending, setPending] = useState<{
        row: Expense;
        action: Action;
    } | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [reason, setReason] = useState('');
    const editing = editor !== null && editor !== 'new';
    const available = branches.filter((b) =>
        (editing ? access.update : access.create).includes(b.id),
    );
    const blank = () => {
        const first = branches.find((b) => access.create.includes(b.id));
        return {
            branch_id: first?.id ?? 0,
            category_id: 0,
            supplier_id: null as number | null,
            account_id: null as number | null,
            expense_no: '',
            expense_date: '',
            title: '',
            amount: '',
            currency_code: first?.currency_code ?? '',
            description: '',
        };
    };
    const form = useForm(blank());
    const busy = loading || form.processing;
    const money = (row: Expense) => {
        const scale = currencies[row.currency_code] ?? 4;
        const [units, fraction = ''] = row.amount.split('.');
        return (
            units +
            (scale ? '.' + fraction.padEnd(scale, '0').slice(0, scale) : '') +
            ' ' +
            row.currency_code
        );
    };
    const close = () => {
        setEditor(null);
        setPending(null);
        setReason('');
        setError('');
        form.clearErrors();
    };
    const open = (row?: Expense) => {
        close();
        setEditor(row ?? 'new');
        form.setData(
            row
                ? {
                      branch_id: row.branch_id,
                      category_id: row.category_id,
                      supplier_id: row.supplier_id,
                      account_id: row.account_id,
                      expense_no: row.expense_no,
                      expense_date: row.expense_date,
                      title: row.title,
                      amount: row.amount,
                      currency_code: row.currency_code,
                      description: row.description ?? '',
                  }
                : blank(),
        );
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setError('');
        const options = {
            preserveScroll: true,
            onSuccess: close,
            onError: (errors: Record<string, string>) =>
                setError(errors.expense ?? ''),
        };
        if (editing) form.put(base + '/' + editor.id, options);
        else form.post(base, options);
    };
    const needsReason =
        pending?.action === 'reject' || pending?.action === 'void';
    const visits = {
        preserveScroll: true,
        onStart: () => {
            setLoading(true);
            setError('');
        },
        onFinish: () => setLoading(false),
    };
    const confirm = (event: React.FormEvent) => {
        event.preventDefault();
        if (!pending) return;
        const { action, row } = pending;
        const archive = action === 'archive';
        router.visit(base + '/' + row.id + (archive ? '' : '/' + action), {
            ...visits,
            method: archive ? 'delete' : 'post',
            data: needsReason ? { reason } : {},
            onError: (errors) => setError(Object.values(errors)[0] ?? ''),
            onSuccess: close,
        });
    };
    const choice = (
        key: 'category_id' | 'supplier_id' | 'account_id',
        label: string,
        items: Choice[],
    ) => (
        <label className={labelClass}>
            {t(label)}
            <select
                className={selectClass}
                name={key}
                required={key === 'category_id'}
                value={form.data[key] || ''}
                onChange={(e) => {
                    const value = Number(e.target.value);
                    if (key === 'category_id') form.setData(key, value);
                    else form.setData(key, value || null);
                }}
            >
                <option value="">
                    {key === 'category_id' ? t('Choose a category') : t('None')}
                </option>
                {items
                    .filter(
                        (item) => item.is_active || item.id === form.data[key],
                    )
                    .map((item) => (
                        <option
                            key={item.id}
                            value={item.id}
                            disabled={!item.is_active}
                        >
                            {item.name}
                        </option>
                    ))}
            </select>
            <InputError message={form.errors[key]} />
        </label>
    );
    const field = (
        key: 'expense_no' | 'title' | 'amount' | 'expense_date',
        label: string,
    ) => (
        <label className={labelClass}>
            {t(label)}
            <Input
                name={key}
                required
                type={key === 'expense_date' ? 'date' : 'text'}
                dir={key === 'title' ? 'auto' : 'ltr'}
                inputMode={key === 'amount' ? 'decimal' : undefined}
                maxLength={
                    key === 'expense_no'
                        ? 40
                        : key === 'title'
                          ? 180
                          : undefined
                }
                readOnly={editing && key === 'expense_no'}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
            />
            <InputError message={form.errors[key]} />
        </label>
    );
    if (!access.view.length)
        return (
            <p role="alert" dir={direction}>
                {t('Access denied')}
            </p>
        );

    return (
        <main
            className="min-w-0 space-y-5 p-4 md:p-6"
            dir={direction}
            aria-busy={busy}
        >
            <Head title={t('Expenses')} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading title={t('Expenses')} description={clinic.name} />
                {access.create.length > 0 && !editor && !pending && (
                    <Button disabled={busy} onClick={() => open()}>
                        {t('Record expense')}
                    </Button>
                )}
            </div>
            <p className="text-sm text-muted-foreground">
                {t('Recording an expense does not make a payment.')}
            </p>
            {busy && <p role="status">{t('Loading…')}</p>}
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {editor && (
                <form
                    onSubmit={save}
                    className="space-y-4 rounded-xl border p-4"
                >
                    <h2 className="font-semibold">
                        {t(editing ? 'Edit expense' : 'Record expense')}
                    </h2>
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        {field('expense_no', 'Expense number')}
                        {field('expense_date', 'Expense date')}
                        <label className={labelClass}>
                            {t('Branch')}
                            <select
                                className={selectClass}
                                name="branch_id"
                                required
                                value={form.data.branch_id}
                                onChange={(e) => {
                                    const id = Number(e.target.value);
                                    const currency = available.find(
                                        (b) => b.id === id,
                                    )?.currency_code;
                                    form.setData({
                                        ...form.data,
                                        branch_id: id,
                                        currency_code:
                                            editing || !currency
                                                ? form.data.currency_code
                                                : currency,
                                    });
                                }}
                            >
                                {available.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.name}
                                    </option>
                                ))}
                            </select>
                            <InputError message={form.errors.branch_id} />
                        </label>
                        {field('title', 'Title')}
                        {choice('category_id', 'Category', categories)}
                        {choice('supplier_id', 'Supplier', suppliers)}
                        {choice('account_id', 'Expense account', accounts)}
                        {field('amount', 'Amount')}
                        <label className={labelClass}>
                            {t('Currency')}
                            <select
                                className={selectClass}
                                name="currency_code"
                                required
                                value={form.data.currency_code}
                                onChange={(e) =>
                                    form.setData(
                                        'currency_code',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="">
                                    {t('Choose a currency')}
                                </option>
                                {Object.keys(currencies).map((code) => (
                                    <option key={code} value={code}>
                                        {code}
                                    </option>
                                ))}
                            </select>
                            <InputError message={form.errors.currency_code} />
                        </label>
                        <label className={labelClass + ' col-span-full'}>
                            {t('Description')}
                            <textarea
                                dir="auto"
                                className="rounded-md border bg-background p-2"
                                name="description"
                                value={form.data.description}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                            />
                            <InputError message={form.errors.description} />
                        </label>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={busy} type="submit">
                            {t('Save')}
                        </Button>
                        <Button
                            disabled={busy}
                            type="button"
                            variant="outline"
                            onClick={close}
                        >
                            {t('Cancel')}
                        </Button>
                    </div>
                </form>
            )}
            {!editor && (
                <>
                    <form
                        key={JSON.stringify(filters)}
                        className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            const data = Object.fromEntries(
                                new FormData(event.currentTarget).entries(),
                            );
                            router.get(base, data, visits);
                        }}
                    >
                        <Input
                            type="search"
                            dir="auto"
                            name="q"
                            defaultValue={filters.q}
                            aria-label={t('Search by number or title')}
                            placeholder={t('Search by number or title')}
                        />
                        <select
                            className={selectClass}
                            aria-label={t('Branch')}
                            name="branch"
                            defaultValue={filters.branch}
                        >
                            <option value="0">{t('All branches')}</option>
                            {branches.map((b) => (
                                <option key={b.id} value={b.id}>
                                    {b.name}
                                </option>
                            ))}
                        </select>
                        <select
                            className={selectClass}
                            aria-label={t('Category')}
                            name="category"
                            defaultValue={filters.category}
                        >
                            <option value="0">{t('All categories')}</option>
                            {categories.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </select>
                        <select
                            className={selectClass}
                            aria-label={t('Status')}
                            name="state"
                            defaultValue={filters.state}
                        >
                            {Object.entries({
                                all: 'All',
                                ...statuses,
                                archived: 'Archived',
                            }).map(([v, label]) => (
                                <option key={v} value={v}>
                                    {t(label)}
                                </option>
                            ))}
                        </select>
                        <select
                            className={selectClass}
                            aria-label={t('Sort by')}
                            name="sort"
                            defaultValue={filters.sort}
                        >
                            {Object.entries({
                                expense_date: 'Expense date',
                                expense_no: 'Expense number',
                                title: 'Title',
                                amount: 'Amount',
                            }).map(([v, label]) => (
                                <option key={v} value={v}>
                                    {t(label)}
                                </option>
                            ))}
                        </select>
                        <select
                            className={selectClass}
                            aria-label={t('Order')}
                            name="dir"
                            defaultValue={filters.dir}
                        >
                            <option value="desc">{t('Descending')}</option>
                            <option value="asc">{t('Ascending')}</option>
                        </select>
                        <Button disabled={busy || !!pending} type="submit">
                            {t('Search')}
                        </Button>
                        <Button
                            disabled={busy || !!pending}
                            type="button"
                            variant="outline"
                            onClick={() => router.get(base, {}, visits)}
                        >
                            {t('Reset')}
                        </Button>
                    </form>
                    {!expenses.data.length && !busy && (
                        <p
                            role="status"
                            className="rounded-xl border p-8 text-center text-muted-foreground"
                        >
                            {t('No expenses found.')}
                        </p>
                    )}
                    {expenses.data.map((row) => (
                        <article
                            key={row.id}
                            className="space-y-3 rounded-xl border p-4"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                                        <bdi>{row.expense_no}</bdi>
                                        <time dir="ltr">
                                            {row.expense_date}
                                        </time>
                                        <span className="rounded-md bg-muted px-2 py-1 text-foreground">
                                            {t(statuses[row.status])}
                                        </span>
                                        {row.archived && (
                                            <span>{t('Archived')}</span>
                                        )}
                                    </div>
                                    <h2
                                        dir="auto"
                                        className="mt-2 font-semibold wrap-anywhere"
                                    >
                                        {row.title}
                                    </h2>
                                </div>
                                <strong
                                    dir="ltr"
                                    className="text-lg tabular-nums"
                                >
                                    {money(row)}
                                </strong>
                            </div>
                            <dl className="grid grid-cols-2 gap-3 text-sm lg:grid-cols-4">
                                {[
                                    [
                                        t('Branch'),
                                        nameOf(branches, row.branch_id),
                                    ],
                                    [
                                        t('Category'),
                                        nameOf(categories, row.category_id),
                                    ],
                                    [
                                        t('Supplier'),
                                        nameOf(suppliers, row.supplier_id),
                                    ],
                                    [
                                        t('Expense account'),
                                        nameOf(accounts, row.account_id),
                                    ],
                                ].map(([label, value]) => (
                                    <div key={label} className="min-w-0">
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd className="wrap-anywhere">
                                            <bdi>{value}</bdi>
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                            {row.description && (
                                <p
                                    dir="auto"
                                    className="text-sm wrap-anywhere whitespace-pre-wrap"
                                >
                                    {row.description}
                                </p>
                            )}
                            {pending?.row.id === row.id ? (
                                <form
                                    onSubmit={confirm}
                                    className="space-y-2 border-t pt-3"
                                >
                                    {needsReason && (
                                        <label className={labelClass}>
                                            {t('Reason')}
                                            <Input
                                                dir="auto"
                                                name="reason"
                                                required
                                                maxLength={500}
                                                value={reason}
                                                onChange={(e) =>
                                                    setReason(e.target.value)
                                                }
                                            />
                                        </label>
                                    )}
                                    <div className="flex flex-wrap gap-2">
                                        <Button disabled={busy} type="submit">
                                            {t(actions[pending.action])}
                                        </Button>
                                        <Button
                                            disabled={busy}
                                            variant="outline"
                                            type="button"
                                            onClick={close}
                                        >
                                            {t('Cancel')}
                                        </Button>
                                    </div>
                                    {error && <InputError message={error} />}
                                </form>
                            ) : (
                                <div className="flex flex-wrap gap-2">
                                    {row.can_view_documents && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={busy || !!pending}
                                            onClick={() =>
                                                router.get(
                                                    base +
                                                        '/' +
                                                        row.id +
                                                        '/documents',
                                                    {},
                                                    visits,
                                                )
                                            }
                                        >
                                            {t('Documents')}
                                        </Button>
                                    )}
                                    {row.can_view_payments && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={busy || !!pending}
                                            onClick={() => router.get(base + '/' + row.id + '/payments', {}, visits)}
                                        >
                                            {t('Payments')}
                                        </Button>
                                    )}
                                    {row.actions.map((action) => (
                                        <Button
                                            key={action}
                                            size="sm"
                                            variant={
                                                action === 'approve'
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            disabled={busy || !!pending}
                                            onClick={() => {
                                                if (action === 'edit')
                                                    open(row);
                                                else {
                                                    setError('');
                                                    setPending({ row, action });
                                                }
                                            }}
                                        >
                                            {t(actions[action])}
                                        </Button>
                                    ))}
                                </div>
                            )}
                        </article>
                    ))}
                    {expenses.last_page > 1 && (
                        <nav className="flex flex-wrap items-center justify-between gap-2">
                            <Button
                                variant="outline"
                                disabled={
                                    busy || !!pending || !expenses.prev_page_url
                                }
                                onClick={() =>
                                    expenses.prev_page_url &&
                                    router.get(
                                        expenses.prev_page_url,
                                        {},
                                        visits,
                                    )
                                }
                            >
                                {t('Previous')}
                            </Button>
                            <span dir="ltr">
                                {expenses.current_page} / {expenses.last_page}
                            </span>
                            <Button
                                variant="outline"
                                disabled={
                                    busy || !!pending || !expenses.next_page_url
                                }
                                onClick={() =>
                                    expenses.next_page_url &&
                                    router.get(
                                        expenses.next_page_url,
                                        {},
                                        visits,
                                    )
                                }
                            >
                                {t('Next')}
                            </Button>
                        </nav>
                    )}
                </>
            )}
        </main>
    );
}
