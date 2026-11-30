import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicUsers from '@/pages/platform/tenants/clinic-users/index';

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

const props = {
    filters: { q: null, status: null, sort: 'name', direction: 'asc' },
    accounts: {
        data: [
            {
                id: 1,
                username: 'zahra',
                name: 'Zahra',
                email: 'zahra@example.test',
                locale_code: null,
                is_active: true,
                clinic_name: null,
            },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: '/next',
    },
    languageOptions: [{ code: 'en', english_name: 'English' }],
    canManage: true,
};

describe('clinic users', () => {
    it('lists accounts and offers the create form in RTL', () => {
        const html = renderToStaticMarkup(<ClinicUsers {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Not assigned to a clinic yet');
        expect(html).toContain('>Add clinic user<');
        expect(html).toContain('type="password"');
        expect(html).toContain('href="/next"');
    });

    it('is read only for viewers', () => {
        const html = renderToStaticMarkup(
            <ClinicUsers {...props} canManage={false} />,
        );
        expect(html).toContain('Zahra');
        expect(html).not.toContain('type="password"');
        expect(html).not.toContain('>Deactivate<');
    });
});
