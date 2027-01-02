import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import PlanPrices from '@/pages/platform/subscription-plans/prices';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn(), delete: vi.fn() },
    useForm: (data: Record<string, string>) => ({
        data,
        errors: {},
        processing: false,
    }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const row = {
    id: 1,
    country_code: 'AF',
    currency_code: 'AFN',
    billing_period_months: 1,
    amount: '100.00',
    effective_from: '2090-01-01',
    effective_to: null,
    phase: 'upcoming' as const,
    started: false,
};
const props = {
    plan: { id: 3, code: 'BASIC', name: 'Basic' },
    filters: {
        country: null,
        currency: null,
        period: null,
        phase: null,
        sort: 'effective_from',
        direction: 'desc',
    },
    prices: {
        data: [row],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: '/next',
    },
    countries: [{ iso2: 'AF', english_name: 'Afghanistan', is_active: true }],
    currencies: [{ code: 'AFN', is_active: true }],
    periods: [1, 3, 6, 12],
    today: '2030-01-01',
    canManage: true,
    isRetired: false,
};
const render = (override = {}) =>
    renderToStaticMarkup(<PlanPrices {...props} {...override} />);
const started = {
    prices: { ...props.prices, data: [{ ...row, started: true }] },
};

describe('subscription plan prices', () => {
    it('lets a manager correct an upcoming price in RTL', () => {
        const html = render();
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('100.00');
        expect(html).toContain('>Add price<');
        expect(html).toContain('>Remove<');
        expect(html).toContain('href="/next"');
    });

    it('only ends a started price', () => {
        const html = render(started);
        expect(html).toContain('>End price<');
        expect(html).not.toContain('>Remove<');
        expect(html).not.toContain('>Edit<');
    });

    it('is limited for retired plans and viewers', () => {
        const retired = render({ isRetired: true });
        expect(retired).not.toContain('>Add price<');
        expect(retired).not.toContain('>Remove<');
        expect(retired).toContain('>End price<');
        const viewer = render({ canManage: false });
        expect(viewer).not.toContain('>End price<');
        expect(viewer).not.toContain('>Add price<');
    });

    it('offers restore for removed unstarted prices', () => {
        const removed = render({
            prices: {
                ...props.prices,
                data: [{ ...row, phase: 'removed' as const }],
            },
        });
        expect(removed).toContain('>Restore<');
        expect(removed).not.toContain('>Edit<');
        expect(removed).not.toContain('>Remove<');
    });
});
