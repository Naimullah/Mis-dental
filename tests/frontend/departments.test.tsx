import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import Departments from '@/pages/platform/tenants/clinics/departments/index';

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
    clinic: { id: 50, name: 'Clinic' },
    departmentsUrl: '/platform/tenants/clinics/50/departments',
    filters: { q: null, state: null, sort: 'name', direction: 'asc' },
    departments: {
        data: [
            { id: 1, name: 'Surgery', is_active: true },
            { id: 2, name: 'Lab', is_active: false },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: '/next',
    },
    canManage: true,
};

describe('departments', () => {
    it('lists departments with actions for managers in RTL', () => {
        const html = renderToStaticMarkup(<Departments {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('>Add department<');
        expect(html).toContain('>Deactivate<');
        expect(html).toContain('>Reactivate<');
        expect(html).toContain('href="/next"');
    });

    it('lists every clinic from the sidebar', () => {
        const html = renderToStaticMarkup(
            <Departments
                {...props}
                clinic={null}
                clinicOptions={[{ id: 50, name: 'Clinic' }]}
                departments={{
                    ...props.departments,
                    data: [
                        {
                            id: 1,
                            name: 'Surgery',
                            is_active: true,
                            clinic_id: 50,
                            clinic_name: 'North clinic',
                        },
                    ],
                }}
                canManage={false}
            />,
        );
        expect(html).toContain('North clinic');
        expect(html).toContain(
            'href="/platform/tenants/clinics/50/departments"',
        );
        expect(html).not.toContain('>Add department<');
    });

    it('is read only for viewers', () => {
        const html = renderToStaticMarkup(
            <Departments {...props} canManage={false} />,
        );
        expect(html).toContain('Surgery');
        expect(html).not.toContain('>Add department<');
        expect(html).not.toContain('>Deactivate<');
    });
});
