import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const url = '/platform/subscription-plans';
const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const statusLabels = { draft: 'Draft', active: 'Active', retired: 'Retired' };
const sortLabels = {
    code: 'Code',
    name: 'Name',
    status: 'Status',
    created_at: 'Created at',
};
type Status = keyof typeof statusLabels;
type Plan = { id: number; code: string; name: string; status: Status };
type Filters = {
    q: string | null;
    status: string | null;
    sort: string;
    direction: string;
};

export default function SubscriptionPlans({
    filters,
    plans,
    canViewEntitlements = false,
    canEdit,
    canChangeStatus,
    canViewPrices = false,
    canViewTranslations = false,
}: {
    filters: Filters;
    plans: {
        data: Plan[];
        current_page: number;
        last_page: number;
        next_page_url: string | null;
        prev_page_url: string | null;
    };
    canViewEntitlements?: boolean;
    canEdit: boolean;
    canChangeStatus: boolean;
    canViewPrices?: boolean;
    canViewTranslations?: boolean;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Plan | null>(null);
    const [busy, setBusy] = useState(false);
    const [statusError, setStatusError] = useState('');
    const form = useForm({ code: '', name: '' });

    function edit(plan: Plan | null) {
        setEditing(plan);
        form.clearErrors();
        form.setData({ code: plan?.code ?? '', name: plan?.name ?? '' });
    }

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => edit(null) };
        if (editing) {
            form.transform(({ name }) => ({ name }));
            form.put(url + '/' + editing.id, options);
        } else {
            form.transform((data) => data);
            form.post(url, options);
        }
    }

    function change(plan: Plan, status: 'active' | 'retired') {
        if (
            status === 'retired' &&
            !window.confirm(t('Retire this plan permanently?'))
        )
            return;
        setBusy(true);
        setStatusError('');
        router.patch(
            url + '/' + plan.id + '/status',
            { status },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setStatusError(Object.values(errors).join(' ')),
                onSuccess: () => {
                    if (status === 'retired' && editing?.id === plan.id)
                        edit(null);
                },
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Subscription plans')} />
            <Heading title={t('Subscription plans')} />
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
                        {Object.entries(sortLabels).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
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
            {canEdit && (
                <form
                    id="plan-editor"
                    className="max-w-xl space-y-3 rounded-md border p-4"
                    onSubmit={save}
                >
                    <h2 className="font-medium">
                        {t(editing ? 'Rename plan' : 'Add plan')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Code')}
                        <Input
                            dir="ltr"
                            required
                            readOnly={editing !== null}
                            maxLength={32}
                            pattern="[A-Za-z0-9][A-Za-z0-9\-]{0,31}"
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
                    {form.recentlySuccessful && (
                        <p role="status">{t('Saved.')}</p>
                    )}
                </form>
            )}
            <InputError message={statusError} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-start text-sm">
                    <thead>
                        <tr className="border-b">
                            <th scope="col" className="p-3 text-start">
                                {t('Code')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Name')}
                            </th>
                            <th scope="col" className="p-3 text-start">
                                {t('Status')}
                            </th>
                            {(canViewEntitlements ||
                                canEdit ||
                                canChangeStatus) && (
                                <th scope="col" className="p-3 text-start">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {plans.data.map((plan) => (
                            <tr
                                key={plan.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>{plan.code}</bdi>
                                </th>
                                <td className="p-3">
                                    <bdi>{plan.name}</bdi>
                                    {canViewTranslations && (
                                        <Link
                                            className="block underline underline-offset-2"
                                            href={`${url}/${plan.id}/translations`}
                                        >
                                            {t('Plan translations')}
                                        </Link>
                                    )}
                                    {canViewPrices && (
                                        <Link
                                            className="block underline underline-offset-2"
                                            href={`${url}/${plan.id}/prices`}
                                        >
                                            {t('Prices')}
                                        </Link>
                                    )}
                                </td>
                                <td className="p-3">
                                    {t(statusLabels[plan.status])}
                                </td>
                                {(canViewEntitlements ||
                                    canEdit ||
                                    canChangeStatus) && (
                                    <td className="p-3">
                                        {canViewEntitlements && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <Link
                                                    href={
                                                        url +
                                                        '/' +
                                                        plan.id +
                                                        '/entitlements'
                                                    }
                                                >
                                                    {t('Entitlements')}
                                                </Link>
                                            </Button>
                                        )}
                                        {plan.status !== 'retired' && (
                                            <div className="flex flex-wrap gap-2">
                                                {canEdit && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <a
                                                            href="#plan-editor"
                                                            onClick={() =>
                                                                edit(plan)
                                                            }
                                                        >
                                                            {t('Rename plan')}
                                                        </a>
                                                    </Button>
                                                )}
                                                {canChangeStatus &&
                                                    plan.status === 'draft' && (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={busy}
                                                            onClick={() =>
                                                                change(
                                                                    plan,
                                                                    'active',
                                                                )
                                                            }
                                                        >
                                                            {t('Activate')}
                                                        </Button>
                                                    )}
                                                {canChangeStatus && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            change(
                                                                plan,
                                                                'retired',
                                                            )
                                                        }
                                                    >
                                                        {t('Retire')}
                                                    </Button>
                                                )}
                                            </div>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {plans.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={
                                        canViewEntitlements ||
                                        canEdit ||
                                        canChangeStatus
                                            ? 4
                                            : 3
                                    }
                                    className="p-3"
                                >
                                    {t('No subscription plans found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {plans.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {plans.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={plans.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {plans.current_page} / {plans.last_page}
                    </bdi>
                    {plans.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={plans.next_page_url}>{t('Next')}</Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
