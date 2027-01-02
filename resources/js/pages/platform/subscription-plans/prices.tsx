import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

const selectStyle = 'h-9 rounded-md border bg-background px-3 text-sm';
const phaseLabels = {
    upcoming: 'Upcoming',
    current: 'Current',
    ended: 'Ended',
    removed: 'Removed',
} as const;
const sortLabels = {
    effective_from: 'Effective from',
    country_code: 'Country',
    currency_code: 'Currency',
    billing_period_months: 'Billing period (months)',
    amount: 'Amount',
};

type Price = {
    id: number;
    country_code: string;
    currency_code: string;
    billing_period_months: number;
    amount: string;
    effective_from: string;
    effective_to: string | null;
    phase: keyof typeof phaseLabels;
    started: boolean;
};
type Filters = {
    country: string | null;
    currency: string | null;
    period: number | string | null;
    phase: string | null;
    sort: string;
    direction: string;
};
type Country = { iso2: string; english_name: string; is_active: boolean };
type Currency = { code: string; is_active: boolean };

export default function SubscriptionPlanPrices({
    plan,
    filters,
    prices,
    countries,
    currencies,
    periods,
    today,
    canManage,
    isRetired,
}: {
    plan: { id: number; code: string; name: string };
    filters: Filters;
    prices: {
        data: Price[];
        current_page: number;
        last_page: number;
        next_page_url: string | null;
        prev_page_url: string | null;
    };
    countries: Country[];
    currencies: Currency[];
    periods: number[];
    today: string;
    canManage: boolean;
    isRetired: boolean;
}) {
    const url = `/platform/subscription-plans/${plan.id}/prices`;
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Price | null>(null);
    const [ending, setEnding] = useState<number | null>(null);
    const [endDate, setEndDate] = useState(today);
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const form = useForm({
        country_code: '',
        currency_code: '',
        billing_period_months: '1',
        amount: '',
        effective_from: today,
        effective_to: '',
    });
    const formErrors: Record<string, string | undefined> = form.errors;

    function edit(price: Price | null) {
        setEditing(price);
        form.clearErrors();
        form.setData({
            country_code: price?.country_code ?? '',
            currency_code: price?.currency_code ?? '',
            billing_period_months: String(price?.billing_period_months ?? 1),
            amount: price?.amount ?? '',
            effective_from: price?.effective_from ?? today,
            effective_to: price?.effective_to ?? '',
        });
    }

    const choices = {
        country: countries.map((row) => [row.iso2, row.english_name]),
        currency: currencies.map((row) => [row.code, row.code]),
        period: periods.map((value) => [String(value), String(value)]),
        phase: Object.entries(phaseLabels).map(([value, label]) => [
            value,
            t(label),
        ]),
    };
    const filterLabels = {
        country: 'Country',
        currency: 'Currency',
        period: 'Billing period (months)',
        phase: 'Period',
    };

    return (
        <section dir={direction} className="module-index">
            <Head title={t('Plan prices')} />
            <Link
                className="underline underline-offset-2"
                href="/platform/subscription-plans"
            >
                {t('Back to plans')}
            </Link>
            <Heading
                title={t('Plan prices')}
                description={`${plan.code} / ${plan.name}`}
            />
            <p className="text-sm text-muted-foreground">
                {t('Dates are in UTC.')} {t('The end date is not included.')}
                {isRetired &&
                    ` ${t('A retired plan can only have prices ended.')}`}
            </p>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query);
                }}
            >
                {(
                    Object.keys(filterLabels) as (keyof typeof filterLabels)[]
                ).map((name) => (
                    <label key={name} className="grid gap-1">
                        {t(filterLabels[name])}
                        <select
                            className={selectStyle}
                            value={query[name] ?? ''}
                            onChange={(event) =>
                                setQuery({
                                    ...query,
                                    [name]: event.target.value,
                                })
                            }
                        >
                            <option value="">{t('All')}</option>
                            {choices[name].map(([value, label]) => (
                                <option key={value} value={value}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </label>
                ))}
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
            {canManage && !isRetired && (
                <form
                    id="price-editor"
                    className="grid max-w-3xl gap-3 rounded-md border p-4 md:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => {
                                edit(null);
                            },
                        };
                        if (editing) form.put(`${url}/${editing.id}`, options);
                        else form.post(url, options);
                    }}
                >
                    <h2 className="font-medium md:col-span-2">
                        {t(editing ? 'Edit price' : 'Add price')}
                    </h2>
                    {(
                        [
                            ['country_code', 'Country'],
                            ['currency_code', 'Currency'],
                            [
                                'billing_period_months',
                                'Billing period (months)',
                            ],
                        ] as const
                    ).map(([field, label]) => (
                        <label key={field} className="grid gap-1">
                            {t(label)}
                            <select
                                required
                                className={selectStyle}
                                value={form.data[field]}
                                onChange={(event) =>
                                    form.setData(field, event.target.value)
                                }
                            >
                                {field !== 'billing_period_months' && (
                                    <option value="">—</option>
                                )}
                                {field === 'country_code' &&
                                    countries
                                        .filter((row) => row.is_active)
                                        .map((row) => (
                                            <option
                                                key={row.iso2}
                                                value={row.iso2}
                                            >
                                                {row.english_name}
                                            </option>
                                        ))}
                                {field === 'currency_code' &&
                                    currencies
                                        .filter((row) => row.is_active)
                                        .map((row) => (
                                            <option
                                                key={row.code}
                                                value={row.code}
                                            >
                                                {row.code}
                                            </option>
                                        ))}
                                {field === 'billing_period_months' &&
                                    periods.map((value) => (
                                        <option key={value} value={value}>
                                            {value}
                                        </option>
                                    ))}
                            </select>
                            <InputError message={formErrors[field]} />
                        </label>
                    ))}
                    <label className="grid gap-1">
                        {t('Amount')}
                        <Input
                            required
                            dir="ltr"
                            inputMode="decimal"
                            pattern="[0-9]{1,11}(\.[0-9]{1,4})?"
                            value={form.data.amount}
                            onChange={(event) =>
                                form.setData('amount', event.target.value)
                            }
                        />
                        <InputError message={formErrors.amount} />
                    </label>
                    {(
                        [
                            ['effective_from', 'Effective from'],
                            ['effective_to', 'Effective to'],
                        ] as const
                    ).map(([field, label]) => (
                        <label key={field} className="grid gap-1">
                            {t(label)}
                            <Input
                                required={field === 'effective_from'}
                                type="date"
                                dir="ltr"
                                min={today}
                                value={form.data[field]}
                                onChange={(event) =>
                                    form.setData(field, event.target.value)
                                }
                            />
                            <InputError message={formErrors[field]} />
                        </label>
                    ))}
                    <div className="flex gap-2 md:col-span-2">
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
            <InputError message={errors.effective_to ?? errors.amount} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                ...Object.values(sortLabels),
                                'Effective to',
                                'Period',
                            ].map((label) => (
                                <th
                                    scope="col"
                                    key={label}
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
                            {canManage && (
                                <th scope="col" className="p-3 text-start">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {prices.data.map((price) => (
                            <tr
                                key={price.id}
                                className="border-b last:border-b-0"
                            >
                                {[
                                    price.effective_from,
                                    price.country_code,
                                    price.currency_code,
                                    price.billing_period_months,
                                    price.amount,
                                    price.effective_to ?? '—',
                                ].map((value, index) => (
                                    <td key={index} className="p-3">
                                        <bdi dir="ltr">{value}</bdi>
                                    </td>
                                ))}
                                <td className="p-3">
                                    {t(phaseLabels[price.phase])}
                                </td>
                                {canManage && (
                                    <td className="p-3">
                                        <div className="flex flex-wrap gap-2">
                                            {!isRetired && price.phase === 'removed' && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        router.patch(
                                                            `${url}/${price.id}/restore`,
                                                            {},
                                                            { preserveScroll: true },
                                                        )
                                                    }
                                                >
                                                    {t('Restore')}
                                                </Button>
                                            )}
                                            {!isRetired && price.phase !== 'removed' && !price.started && (
                                                <>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            edit(price)
                                                        }
                                                    >
                                                        {t('Edit')}
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => {
                                                            if (
                                                                window.confirm(
                                                                    t(
                                                                        'Remove this price?',
                                                                    ),
                                                                )
                                                            )
                                                                router.delete(
                                                                    `${url}/${price.id}`,
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                );
                                                        }}
                                                    >
                                                        {t('Remove')}
                                                    </Button>
                                                </>
                                            )}
                                            {price.effective_to === null &&
                                                (ending === price.id ? (
                                                    <form
                                                        className="flex gap-2"
                                                        onSubmit={(event) => {
                                                            event.preventDefault();
                                                            router.patch(
                                                                `${url}/${price.id}/end`,
                                                                {
                                                                    effective_to:
                                                                        endDate,
                                                                },
                                                                {
                                                                    preserveScroll: true,
                                                                    onSuccess:
                                                                        () =>
                                                                            setEnding(
                                                                                null,
                                                                            ),
                                                                },
                                                            );
                                                        }}
                                                    >
                                                        <Input
                                                            required
                                                            type="date"
                                                            dir="ltr"
                                                            min={today}
                                                            aria-label={t(
                                                                'End date',
                                                            )}
                                                            value={endDate}
                                                            onChange={(event) =>
                                                                setEndDate(
                                                                    event.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                        <Button size="sm">
                                                            {t('Save')}
                                                        </Button>
                                                    </form>
                                                ) : (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setEnding(price.id)
                                                        }
                                                    >
                                                        {t('End price')}
                                                    </Button>
                                                ))}
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {prices.data.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 8 : 7} className="p-3">
                                    {t('No prices found.')}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {prices.last_page > 1 && (
                <nav
                    aria-label={t('Pagination')}
                    className="flex items-center gap-3"
                >
                    {prices.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={prices.prev_page_url}>
                                {t('Previous')}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {prices.current_page} / {prices.last_page}
                    </bdi>
                    {prices.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={prices.next_page_url}>{t('Next')}</Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
