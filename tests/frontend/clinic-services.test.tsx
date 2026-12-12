import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicServices from '@/pages/platform/tenants/clinics/services/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const row = {
    id: 1,
    code: 'RCT',
    display_name: 'Molar root canal',
    service_id: 4,
    service_name: 'Root canal',
    service_localized_name: 'درمان کانال',
    default_duration_minutes: null,
    catalog_duration_minutes: 60,
    is_active: true,
    clinic_id: 7,
    clinic_name: 'Kabul Clinic',
};
const props = {
    clinic: { id: 7, name: 'Kabul Clinic' },
    servicesUrl: '/platform/tenants/clinics/7/services',
    filters: { q: null, state: null, sort: 'display_name', direction: 'asc' },
    services: {
        data: [
            row,
            {
                ...row,
                id: 2,
                service_id: null,
                service_name: null,
                catalog_duration_minutes: null,
                is_active: false,
            },
        ],
        current_page: 1,
        last_page: 1,
        prev_page_url: null,
        next_page_url: null,
    },
    catalogOptions: [
        { id: 4, code: 'RCT', name: 'Root canal', is_active: true },
        { id: 5, code: 'OLD', name: 'Retired', is_active: false },
    ],
    canManage: true,
};

describe('clinic services', () => {
    it('lists one clinic with the editor, in RTL', () => {
        const html = renderToStaticMarkup(<ClinicServices {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('>Add clinic service<');
        expect(html).toContain('درمان کانال');
        // The empty duration falls back to the catalog value.
        expect(html).toContain('<bdi dir="ltr">60</bdi>');
        expect(html).toContain('>Reactivate<');
        expect(html).not.toContain('Retired');
    });

    it('shows no editor or actions to viewers', () => {
        const html = renderToStaticMarkup(
            <ClinicServices {...props} canManage={false} />,
        );
        expect(html).not.toContain('Add clinic service');
        expect(html).not.toContain('Deactivate');
    });

    it('offers translating on its own and shows the translated name', () => {
        const html = renderToStaticMarkup(
            <ClinicServices
                {...props}
                canManage={false}
                canManageTranslations
                services={{
                    ...props.services,
                    data: [{ ...row, localized_name: 'تداوی ریشه' }],
                }}
            />,
        );
        expect(html).toContain('>Translations<');
        expect(html).toContain('تداوی ریشه');
        expect(html).not.toContain('Deactivate');
    });

    it('links each row to its clinic on the all-clinics page', () => {
        const html = renderToStaticMarkup(
            <ClinicServices
                {...props}
                clinic={null}
                clinicOptions={[{ id: 7, name: 'Kabul Clinic' }]}
                canManage={false}
            />,
        );
        expect(html).toContain('href="/platform/tenants/clinics/7/services"');
        expect(html).toContain('Choose a clinic');
    });
});
