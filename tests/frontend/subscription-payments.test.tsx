import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import SubscriptionPayments from '@/pages/platform/tenants/clinics/subscriptions/payments';

vi.mock('@inertiajs/react', () => ({ Head: () => null, Link: 'a', router: {} }));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', locale: 'fa-AF', t: (key: string) => key }),
}));

function render(status: 'pending' | 'confirmed' | 'reversed' | 'failed' | null, manage = true, available = true) {
    const data = status ? [{
        id: 8, currency_code: 'USD', payment_reference: 'PAY-8', amount: '1.2000', status, paid_at: null,
    }] : [];
    return renderToStaticMarkup(
        <SubscriptionPayments
            clinic={{ id: 50, name: 'Demo' }}
            term={7}
            url="/payments"
            payments={{ data, current_page: 1, last_page: 1, from: 1, to: 1,
                per_page: 15, total: data.length, prev_page_url: null, next_page_url: null }}
            currencies={[{ code: 'USD', minor_units: 2 }]}
            filters={{}}
            canCreate={manage}
            canUpdate={manage}
            verificationAvailable={available}
        />,
    );
}

describe('Subscription payments', () => {
    it('shows only permitted transitions and exact amounts', () => {
        const pending = render('pending');
        expect(pending).toContain('USD 1.2000');
        expect(pending).toContain('Confirm payment');
        expect(pending).toContain('Record failure');
        expect(pending).not.toContain('Record reversal');
        const confirmed = render('confirmed');
        expect(confirmed).toContain('Record reversal');
        expect(confirmed).not.toContain('Confirm payment');
        for (const status of ['reversed', 'failed'] as const) {
            expect(render(status)).not.toMatch(/Record reversal|Confirm payment|Record failure/);
        }
    });

    it('shows RTL and empty states and hides unauthorized actions', () => {
        expect(render(null)).toContain('dir="rtl"');
        expect(render(null)).toContain('No subscription payments found.');
        expect(render('pending', false)).not.toMatch(/Register attempt|Confirm payment|Record failure/);
    });

    it('disables verification without a trusted adapter', () => {
        const html = render('pending', true, false);
        expect(html).toContain('Payment verification is unavailable.');
        expect(html).toMatch(/<button[^>]*disabled[^>]*>Confirm payment/);
    });
});
