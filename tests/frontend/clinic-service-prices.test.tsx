import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicServicePrices from '@/pages/platform/tenants/clinics/services/prices';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn(), delete: vi.fn() },
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        hasErrors: false,
    }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const price = {
    id: 1,
    currency_code: 'AFN',
    unit_price: '1500.00',
    effective_from: '2027-01-01',
    effective_to: null,
    is_active: true,
    phase: 'upcoming' as const,
    started: false,
};
const props = {
    clinic: { id: 7, name: 'Kabul Clinic' },
    service: {
        id: 3,
        code: 'CS-RCT',
        display_name: 'Root canal',
        is_active: true,
    },
    filters: {
        currency: null,
        phase: null,
        sort: 'effective_from',
        direction: 'desc',
    },
    prices: {
        data: [price],
        current_page: 1,
        last_page: 1,
        next_page_url: null,
        prev_page_url: null,
    },
    currencies: [
        { code: 'AFN', is_active: true },
        { code: 'OLD', is_active: false },
    ],
    today: '2026-12-07',
    canManage: true,
};
const started = {
    ...price,
    id: 2,
    phase: 'current' as const,
    started: true,
};

describe('clinic service prices', () => {
    it('offers every action on an upcoming price, in RTL', () => {
        const html = renderToStaticMarkup(<ClinicServicePrices {...props} />);
        expect(html).toContain('dir="rtl"');
        for (const label of [
            'Add price',
            'Edit',
            'Deactivate',
            'Remove',
            'End price',
        ]) {
            expect(html).toContain(`>${label}<`);
        }
        expect(html).toContain('href="/platform/tenants/clinics/7/services"');
        // A retired currency can be filtered on but not chosen.
        expect(html.match(/>OLD<\/option>/g)).toHaveLength(1);
    });

    it('only lets a started price be ended', () => {
        const html = renderToStaticMarkup(
            <ClinicServicePrices
                {...props}
                prices={{ ...props.prices, data: [started] }}
            />,
        );
        expect(html).toContain('>End price<');
        expect(html).not.toContain('>Remove<');
        expect(html).not.toContain('>Deactivate<');
    });

    it('limits an inactive service and hides actions from viewers', () => {
        const inactive = renderToStaticMarkup(
            <ClinicServicePrices
                {...props}
                service={{ ...props.service, is_active: false }}
            />,
        );
        expect(inactive).not.toContain('Add price');
        expect(inactive).not.toContain('>Edit<');
        expect(inactive).toContain('>Remove<');
        const viewer = renderToStaticMarkup(
            <ClinicServicePrices {...props} canManage={false} />,
        );
        expect(viewer).not.toContain('Add price');
        expect(viewer).not.toContain('>Actions<');
    });
});
