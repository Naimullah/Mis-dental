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
    inactive: 'Inactive',
} as const;
const sortLabels = {
    effective_from: 'Effective from',
    currency_code: 'Currency',
    unit_price: 'Unit price',
};

type Price = {
    id: number;
    currency_code: string;
    unit_price: string;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
    phase: keyof typeof phaseLabels;
    started: boolean;
};
type Filters = {
    currency: string | null;
    phase: string | null;
    sort: string;
    direction: string;
};

export default function ClinicServicePrices({
    clinic,
    service,
    filters,
    prices,
    currencies,
    today,
    canManage,
}: {
    clinic: { id: number; name: string };
    service: {
        id: number;
        code: string;
        display_name: string;
        is_active: boolean;
    };
    filters: Filters;
    prices: {
        data: Price[];
        current_page: number;
        last_page: number;
        next_page_url: string | null;
        prev_page_url: string | null;
    };
    currencies: { code: string; is_active: boolean }[];
    today: string;
    canManage: boolean;
}) {
    const servicesUrl = `/platform/tenants/clinics/${clinic.id}/services`;
    const url = `${servicesUrl}/${service.id}/prices`;
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Price | null>(null);
    const [ending, setEnding] = useState<number | null>(null);
    const [endDate, setEndDate] = useState(today);
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const form = useForm({
        currency_code: '',
        unit_price: '',
        effective_from: today,
        effective_to: '',
    });
    const columns = [
        'Effective from',
        'Currency',
        'Unit price',
        'Effective to',
        'Period',
    ].concat(canManage ? ['Actions'] : []);

    function edit(price: Price | null) {
        setEditing(price);
        form.clearErrors();
        form.setData({
            currency_code: price?.currency_code ?? '',
            unit_price: price?.unit_price ?? '',
            effective_from: price?.effective_from ?? today,
            effective_to: price?.effective_to ?? '',
        });
    }

    function setActive(price: Price) {
        form.clearErrors();
        router.patch(
            `${url}/${price.id}/status`,
            { is_active: !price.is_active },
            { preserveScroll: true },
        );
    }

    // Errors from row actions; the editor shows its own next to each field.
    const rowError = form.hasErrors
        ? undefined
        : (errors.effective_to ?? errors.effective_from ?? errors.unit_price);

    return (
        <section dir={direction} className="space-y-5 p-4 md:p-6">
            <Head title={t('Service prices')} />
            <Link className="underline underline-offset-2" href={servicesUrl}>
                {t('Back to clinic services')}
            </Link>
            <Heading
                title={t('Service prices')}
                description={`${clinic.name} / ${service.code} / ${service.display_name}`}
            />
            <p className="text-sm text-muted-foreground">
                {t('Dates are in UTC.')} {t('The end date is not included.')}
                {!service.is_active &&
                    ` ${t('An inactive clinic service only has its prices ended or removed.')}`}
            </p>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query);
                }}
            >
                <label className="grid gap-1">
                    {t('Currency')}
                    <select
                        className={selectStyle}
                        value={query.currency ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, currency: event.target.value })
                        }
                    >
                        <option value="">{t('All')}</option>
                        {currencies.map((row) => (
                            <option key={row.code} value={row.code}>
                                {row.code}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t('Period')}
                    <select
                        className={selectStyle}
                        value={query.phase ?? ''}
                        onChange={(event) =>
                            setQuery({ ...query, phase: event.target.value })
                        }
                    >
                        <option value="">{t('All')}</option>
                        {Object.entries(phaseLabels).map(([value, label]) => (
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
            {canManage && service.is_active && (
                <form
                    id="price-editor"
                    className="grid max-w-3xl gap-3 rounded-md border p-4 md:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        if (editing) form.put(`${url}/${editing.id}`, options);
                        else form.post(url, options);
                    }}
                >
                    <h2 className="font-medium md:col-span-2">
                        {t(editing ? 'Edit price' : 'Add price')}
                    </h2>
                    <label className="grid gap-1">
                        {t('Currency')}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.currency_code}
                            onChange={(event) =>
                                form.setData(
                                    'currency_code',
                                    event.target.value,
                                )
                            }
                        >
                            <option value="">—</option>
                            {currencies
                                .filter((row) => row.is_active)
                                .map((row) => (
                                    <option key={row.code} value={row.code}>
                                        {row.code}
                                    </option>
                                ))}
                        </select>
                        <InputError message={form.errors.currency_code} />
                    </label>
                    <label className="grid gap-1">
                        {t('Unit price')}
                        <Input
                            required
                            dir="ltr"
                            inputMode="decimal"
                            pattern="[0-9]{1,11}(\.[0-9]{1,4})?"
                            value={form.data.unit_price}
                            onChange={(event) =>
                                form.setData('unit_price', event.target.value)
                            }
                        />
                        <InputError message={form.errors.unit_price} />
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
                            <InputError message={form.errors[field]} />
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
            <InputError message={rowError} />
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {columns.map((label) => (
                                <th
                                    scope="col"
                                    key={label}
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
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
                                    price.currency_code,
                                    price.unit_price,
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
                                            {!price.started && (
                                                <>
                                                    {service.is_active && (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            asChild
                                                        >
                                                            <a
                                                                href="#price-editor"
                                                                onClick={() =>
                                                                    edit(price)
                                                                }
                                                            >
                                                                {t('Edit')}
                                                            </a>
                                                        </Button>
                                                    )}
                                                    {(service.is_active ||
                                                        price.is_active) && (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setActive(price)
                                                            }
                                                        >
                                                            {t(
                                                                price.is_active
                                                                    ? 'Deactivate'
                                                                    : 'Reactivate',
                                                            )}
                                                        </Button>
                                                    )}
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
                                                            ) {
                                                                form.clearErrors();
                                                                router.delete(
                                                                    `${url}/${price.id}`,
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        {t('Remove')}
                                                    </Button>
                                                </>
                                            )}
                                            {price.is_active &&
                                                price.effective_to === null &&
                                                (ending === price.id ? (
                                                    <form
                                                        className="flex gap-2"
                                                        onSubmit={(event) => {
                                                            event.preventDefault();
                                                            form.clearErrors();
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
                                <td colSpan={columns.length} className="p-3">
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
