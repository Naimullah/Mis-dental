import { Head, Link, router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import type { Paginated } from '@/types/currency';

const states = {
    pending: 'Pending',
    confirmed: 'Confirmed',
    failed: 'Failed',
    reversed: 'Reversed',
};
const actions = { confirm: 'Confirm payment', fail: 'Record failure', reverse: 'Record reversal' };
type Action = keyof typeof actions;
type Payment = {
    id: number;
    payment_reference: string;
    currency_code: string;
    amount: string;
    status: keyof typeof states;
    paid_at: string | null;
};
type Filters = { q?: string | null; status?: string | null; sort?: string };
type Props = {
    clinic: { id: number; name: string };
    term: number;
    url: string;
    payments: Paginated<Payment>;
    currencies: { code: string; minor_units: number }[];
    filters: Filters;
    canCreate: boolean;
    canUpdate: boolean;
    verificationAvailable: boolean;
};
const selectStyle = 'h-9 min-w-0 rounded-md border bg-background px-2 text-sm';
const permitted: Record<Payment['status'], Action[]> = {
    pending: ['confirm', 'fail'], confirmed: ['reverse'], failed: [], reversed: [],
};

export default function SubscriptionPayments({
    clinic, term, url, payments, currencies, filters, canCreate, canUpdate, verificationAvailable,
}: Props) {
    const { t, direction, locale } = useTrans();
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState('');
    const [search, setSearch] = useState(filters.q ?? '');
    const [adding, setAdding] = useState(false);
    const [currency, setCurrency] = useState('');
    const retryKey = useRef('');
    const visit = {
        preserveScroll: true,
        onStart: () => { setBusy(true); setNotice(''); setErrors({}); },
        onError: (messages: Record<string, string>) => setErrors(messages),
        onFinish: () => setBusy(false),
    };
    const list = (change: Filters & { page?: number }) =>
        router.get(url, { ...filters, q: search.trim(), page: 1, ...change }, { ...visit, preserveState: true });
    const transition = (row: Payment, action: Action) => {
        router.patch(url + '/' + row.id + '/' + action, {}, {
            ...visit,
            onSuccess: () => setNotice(t('Payment evidence verified.')),
        });
    };
    const title = t('Subscription payments');
    const units = currencies.find((item) => item.code === currency)?.minor_units;

    return (
        <section className="module-index" dir={direction} aria-busy={busy}>
            <Head title={title} />
            <Link href={'/platform/tenants/clinics/' + clinic.id + '/subscriptions'} className="text-sm underline">
                {t('Back to subscriptions')}
            </Link>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={title} description={clinic.name + ' · ' + t('Subscription') + ' #' + term} />
                {canCreate && !adding && (
                    <Button disabled={busy} onClick={() => setAdding(true)}>{t('Register attempt')}</Button>
                )}
            </div>
            {canUpdate && !verificationAvailable && (
                <p className="rounded-md border bg-muted p-3 text-sm">{t('Payment verification is unavailable.')}</p>
            )}
            {busy && <p role="status">{t('Loading...')}</p>}
            {notice && <p role="status">{notice}</p>}
            {(errors.payment || errors.idempotency_key || errors.q || errors.status || errors.sort) && (
                <p role="alert" className="text-destructive">{errors.payment ?? errors.idempotency_key ?? errors.q ?? errors.status ?? errors.sort}</p>
            )}
            {canCreate && adding && (
                <form className="grid gap-4 rounded-lg border p-4 md:grid-cols-3" onSubmit={(event) => {
                    event.preventDefault();
                    const data = new FormData(event.currentTarget);
                    if (!retryKey.current) {
                        retryKey.current = Array.from(crypto.getRandomValues(new Uint8Array(16)),
                            (byte) => byte.toString(16).padStart(2, '0')).join('');
                    }
                    router.post(url, {
                        payment_reference: String(data.get('payment_reference')).trim(),
                        currency_code: currency,
                        amount: String(data.get('amount')).trim(),
                        idempotency_key: retryKey.current,
                    }, {
                        ...visit,
                        onSuccess: () => {
                            retryKey.current = '';
                            setAdding(false);
                            setCurrency('');
                            setSearch('');
                            setNotice(t('Payment attempt registered.'));
                        },
                    });
                }}>
                    <label className="grid min-w-0 content-start gap-2 text-sm">
                        {t('Payment reference')}
                        <Input dir="ltr" name="payment_reference" required maxLength={40} autoComplete="off" />
                        <InputError message={errors.payment_reference} />
                    </label>
                    <label className="grid min-w-0 content-start gap-2 text-sm">
                        {t('Currency')}
                        <select required className={selectStyle} value={currency} onChange={(event) => setCurrency(event.target.value)}>
                            <option value="">—</option>
                            {currencies.map((item) => <option key={item.code} value={item.code}>{item.code}</option>)}
                        </select>
                        <InputError message={errors.currency_code} />
                    </label>
                    <label className="grid min-w-0 content-start gap-2 text-sm">
                        {t('Amount')}
                        <Input name="amount" required dir="ltr" inputMode="decimal" maxLength={28} autoComplete="off" />
                        {units !== undefined && <span className="text-xs text-muted-foreground">
                            {t('Rounded to :digits decimal places.', { digits: units })}
                        </span>}
                        <InputError message={errors.amount} />
                    </label>
                    <div className="flex flex-wrap justify-end gap-2 md:col-span-3">
                        <Button type="button" disabled={busy} variant="outline" onClick={() => {
                            setAdding(false); setErrors({}); setCurrency(''); retryKey.current = '';
                        }}>{t('Cancel')}</Button>
                        <Button type="submit" disabled={busy}>{t('Register attempt')}</Button>
                    </div>
                </form>
            )}
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); list({}); }}>
                <Input type="search" dir="auto" className="min-w-0 flex-auto sm:w-64" maxLength={40}
                    aria-label={t('Payment reference')} placeholder={t('Payment reference')}
                    value={search} onChange={(event) => setSearch(event.target.value)} />
                <select className={selectStyle} aria-label={t('Status')} value={filters.status ?? ''}
                    onChange={(event) => list({ status: event.target.value })}>
                    <option value="">{t('All statuses')}</option>
                    {Object.entries(states).map(([code, label]) => <option key={code} value={code}>{t(label)}</option>)}
                </select>
                <select className={selectStyle} aria-label={t('Sort by')} value={filters.sort ?? 'newest'}
                    onChange={(event) => list({ sort: event.target.value })}>
                    <option value="newest">{t('Newest first')}</option>
                    <option value="oldest">{t('Oldest first')}</option>
                    <option value="reference">{t('Payment reference')}</option>
                </select>
                <Button type="submit" variant="outline" disabled={busy}>{t('Search')}</Button>
            </form>
            {payments.data.length === 0 ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">{t('No subscription payments found.')}</p>
            ) : (
                <ul className="divide-y rounded-lg border">
                    {payments.data.map((payment) => (
                        <li key={payment.id} className="flex flex-wrap items-center gap-4 p-4">
                            <div className="min-w-0 flex-1 basis-44 wrap-anywhere">
                                <bdi dir="ltr" className="font-mono text-sm">{payment.payment_reference}</bdi>
                                <div className="font-medium tabular-nums"><bdi dir="ltr">{payment.currency_code} {payment.amount}</bdi></div>
                            </div>
                            <div className="grid gap-1">
                                <Badge variant={payment.status === 'confirmed' ? 'default' : 'secondary'}>{t(states[payment.status])}</Badge>
                                {payment.paid_at && <time dateTime={payment.paid_at} className="text-xs text-muted-foreground">
                                    {t('Paid at')} {new Date(payment.paid_at).toLocaleString(locale)}
                                </time>}
                            </div>
                            {canUpdate && permitted[payment.status].length > 0 && (
                                <div className="flex flex-wrap gap-2">
                                    {permitted[payment.status].map((action) => (
                                        <Button key={action} size="sm" variant="outline" disabled={busy || !verificationAvailable}
                                            onClick={() => transition(payment, action)}>{t(actions[action])}</Button>
                                    ))}
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            <nav aria-label={t('Pagination')} className="flex flex-wrap items-center justify-end gap-3 text-sm">
                <Button variant="outline" disabled={busy || payments.current_page <= 1} onClick={() => list({ page: payments.current_page - 1 })}>
                    {t('Previous')}
                </Button>
                {t('Page :current of :last', { current: payments.current_page, last: payments.last_page })}
                <Button variant="outline" disabled={busy || payments.current_page >= payments.last_page} onClick={() => list({ page: payments.current_page + 1 })}>
                    {t('Next')}
                </Button>
            </nav>
        </section>
    );
}
