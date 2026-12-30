// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SupplierPayments from '@/pages/clinic/supplier-payments/index';

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
}));
const lang = vi.hoisted(() => ({
    messages: {} as Record<string, string>,
    direction: 'ltr',
}));
vi.mock('@inertiajs/react', () => ({ router, Head: () => null, Link: 'a' }));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        direction: lang.direction,
        t: (key: string) => lang.messages[key] ?? key,
    }),
}));

const payment = {
    id: 8,
    financial_account_id: 3,
    account: 'Cash',
    payment_no: 'PAY-1',
    amount: '45.2000',
    paid_at: '2026-02-01T10:00:00Z',
    status: 'pending' as const,
    journal_entry_id: null,
    edit: true,
    post: true,
    reverse: false,
};
const props = {
    clinic: { id: 50, name: 'Clinic' },
    invoice: {
        id: 1,
        supplier_invoice_no: 'SUP-1',
        currency_code: 'AFN',
        minor_units: 2,
        total_amount: '100.0000',
        paid: '0.0000',
        outstanding: '100.0000',
    },
    accounts: [{ id: 3, name: 'Cash', create: true, update: true }],
    ledger: [
        { id: 4, name: 'Laboratory', code: '500', account_class: 'expense' },
        { id: 5, name: 'Bank', code: '101', account_class: 'asset' },
    ],
    filters: { q: '', status: 'all', sort: 'paid_at', dir: 'desc' },
    payments: {
        data: [payment],
        current_page: 1,
        last_page: 2,
        per_page: 25,
        total: 26,
    },
    create: true,
};
let container: HTMLDivElement;
let root: ReturnType<typeof createRoot>;
const url = '/clinic/50/supplier-invoices/1/payments';
const show = (over = {}) =>
    act(() => root.render(<SupplierPayments {...props} {...over} />));
const button = (label: string) =>
    [...container.querySelectorAll('button')].find(
        (el) => el.textContent === label,
    );
const click = (label: string) => act(() => button(label)!.click());
const fill = (name: string, value: string) => {
    container.querySelector<HTMLInputElement | HTMLSelectElement>(
        `[name="${name}"]`,
    )!.value = value;
};

beforeEach(() => {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = 'ltr';
});
afterEach(() => {
    act(() => root.unmount());
    container.remove();
});

describe('supplier payments', () => {
    it('sends a stable key on retry, shows validation and disables writes while loading', () => {
        show();
        click('Add payment');
        fill('payment_no', 'NEW');
        fill('financial_account_id', '3');
        fill('paid_at', '2026-02-01T10:00');
        click('Save');
        const [endpoint, data, options] = router.post.mock.calls[0];
        expect(endpoint).toBe(url);
        expect(data.get('idempotency_key')).toBeTruthy();
        expect(data.get('paid_at')).toBe('2026-02-01T10:00:00Z');
        act(() => options.onStart());
        expect(button('Save')?.disabled).toBe(true);
        expect(container.querySelector('[role=status]')).toBeTruthy();
        act(() => {
            options.onError({ amount: 'Check the amount' });
            options.onFinish();
        });
        expect(container.querySelector('[role=alert]')?.textContent).toContain(
            'Check the amount',
        );
        click('Save');
        expect(router.post.mock.calls[1][1].get('idempotency_key')).toBe(
            data.get('idempotency_key'),
        );
    });

    it('limits edits to the three editable fields and posts with explicit ledger accounts', () => {
        show();
        expect(button('Reverse payment')).toBeUndefined();
        click('Edit payment');
        fill('amount', '49');
        click('Save');
        expect(router.put).toHaveBeenCalledWith(
            url + '/8',
            {
                amount: '49',
                paid_at: payment.paid_at,
                financial_account_id: '3',
            },
            expect.anything(),
        );
        click('Cancel');
        click('Post payment');
        fill('debit_account_id', '4');
        fill('asset_account_id', '5');
        act(() =>
            container
                .querySelector<HTMLButtonElement>('button[type=submit]')!
                .click(),
        );
        expect(router.patch).toHaveBeenCalledWith(
            url + '/8/post',
            { debit_account_id: '4', asset_account_id: '5' },
            expect.anything(),
        );
    });

    it('asks for a reversal date and reason and hides write actions from readers', () => {
        show({
            create: false,
            payments: {
                ...props.payments,
                data: [
                    {
                        ...payment,
                        status: 'posted',
                        edit: false,
                        post: false,
                        reverse: true,
                    },
                ],
            },
        });
        expect(button('Edit payment')).toBeUndefined();
        click('Reverse payment');
        fill('reason', 'Correction');
        fill('accounting_date', '2026-02-02');
        act(() =>
            container
                .querySelector<HTMLButtonElement>('button[type=submit]')!
                .click(),
        );
        expect(router.patch).toHaveBeenCalledWith(
            url + '/8/reverse',
            { reason: 'Correction', accounting_date: '2026-02-02' },
            expect.anything(),
        );
        click('Cancel');
        show({ create: false, payments: { ...props.payments, data: [] } });
        expect(button('Add payment')).toBeUndefined();
        expect(container.textContent).toContain('No supplier payments found.');
    });

    it.each(['fa-AF', 'ps-AF'])(
        'renders translated controls and isolated numbers in %s',
        (locale) => {
            lang.direction = 'rtl';
            lang.messages = JSON.parse(
                readFileSync('lang/' + locale + '.json', 'utf8'),
            );
            show();
            expect(container.firstElementChild?.getAttribute('dir')).toBe(
                'rtl',
            );
            expect(container.querySelector('bdi[dir=ltr]')?.textContent).toBe(
                '2026-02-01 10:00:00',
            );
            expect(container.textContent).toContain('45.20 AFN');
            expect(button(lang.messages['Post payment'])).toBeDefined();
            click(lang.messages['Post payment']);
            expect(container.textContent).toContain(
                lang.messages['Expense or inventory account'],
            );
            expect(container.textContent).toContain(
                lang.messages['Paying asset account'],
            );
        },
    );
});
