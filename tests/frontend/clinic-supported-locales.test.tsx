import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicSupportedLocales from '@/pages/platform/tenants/clinics/supported-locales/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), put: vi.fn() },
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const url = '/platform/tenants/clinics/50/supported-locales';
const props = {
    clinic: { id: 50, name: 'Clinic', default_locale_code: 'en' },
    clinicSupportedLocalesUrl: url,
    clinicLocales: {
        data: [
            {
                code: 'en',
                name: 'English',
                is_active: true,
                is_enabled: true,
                is_default: true,
            },
            {
                code: 'fa-AF',
                name: 'Dari',
                is_active: true,
                is_enabled: true,
                is_default: false,
            },
            {
                code: 'ps-AF',
                name: 'Pashto',
                is_active: false,
                is_enabled: null,
                is_default: false,
            },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: url + '?page=2',
    },
    filters: { q: '', state: 'all', sort: 'code', direction: 'asc' },
    canManage: true,
};

describe('clinic supported languages', () => {
    it('shows the clinic default, supported states, filters, and pagination in RTL', () => {
        const html = renderToStaticMarkup(
            <ClinicSupportedLocales {...props} />,
        );
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Default language');
        expect(html).toContain('Disabled globally');
        expect(html).toContain('Apply filters');
        expect(html).toContain('href="' + url + '?page=2"');
    });

    it('shows actions for eligible languages only to managers', () => {
        const manager = renderToStaticMarkup(
            <ClinicSupportedLocales {...props} />,
        );
        expect(manager.match(/>Set as default</g)).toHaveLength(1);
        expect(manager.match(/>Disable</g)).toHaveLength(1);
        expect(manager).not.toContain('>Enable</button>');
        const reader = renderToStaticMarkup(
            <ClinicSupportedLocales {...props} canManage={false} />,
        );
        expect(reader).not.toContain('>Set as default<');
        expect(reader).not.toContain('>Disable<');
    });
});

describe('branch supported languages', () => {
    it('distinguishes inherited defaults from branch overrides', () => {
        const html = renderToStaticMarkup(
            <ClinicSupportedLocales
                {...props}
                branch={{
                    id: 2,
                    name: 'Central branch',
                    default_locale_code: null,
                }}
                branchSupportedLocalesUrl={url + '/branch'}
                clinicLocales={{
                    ...props.clinicLocales,
                    data: [
                        {
                            ...props.clinicLocales.data[0],
                            clinic_enabled: true,
                            override_enabled: null,
                        },
                        {
                            ...props.clinicLocales.data[1],
                            is_enabled: false,
                            clinic_enabled: true,
                            override_enabled: false,
                        },
                    ],
                }}
            />,
        );
        expect(html).toContain('Branch languages');
        expect(html).toContain('Inherited from clinic');
        expect(html).toContain('Branch override');
        expect(html).toContain('Reset to inheritance');
        expect(html).not.toContain('Inherit clinic default');
    });
});
