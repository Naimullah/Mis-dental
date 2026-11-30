import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicSubscriptions from '@/pages/platform/tenants/clinics/subscriptions/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const current = {
    id: 1,
    plan: { code: 'START', name: 'Start' },
    starts_at: '2030-01-02T00:00:00+00:00',
    expires_at: '2030-02-01T00:00:00+00:00',
    grace_until: null,
    auto_renew: false,
    state: 'current' as const,
};
const props = {
    clinic: { id: 50, name: 'Clinic' },
    clinicSubscriptionsUrl: '/platform/tenants/clinics/50/subscriptions',
    filters: { q: null, status: null, sort: 'starts_at', direction: 'desc' },
    terms: {
        data: [current, { ...current, id: 2, state: 'scheduled' as const }],
        prev_page_url: null,
        next_page_url: null,
    },
    coverage: current,
    plans: [{ id: 1, code: 'START', name: 'Start' }],
    canManage: false,
};

describe('clinic subscriptions', () => {
    it('renders coverage and UTC dates in RTL for viewers', () => {
        const html = renderToStaticMarkup(<ClinicSubscriptions {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('2030-02-01 00:00');
        expect(html).toContain('Current');
        expect(html).not.toContain('Assign subscription');
    });

    it('shows the transition form and only cancels scheduled terms for managers', () => {
        const html = renderToStaticMarkup(
            <ClinicSubscriptions {...props} canManage />,
        );
        expect(html).toContain('End the current term when this one starts');
        expect(html).toContain('Enter dates and times in UTC.');
        expect(html.match(/>Cancel term</g)).toHaveLength(1);
    });
});
