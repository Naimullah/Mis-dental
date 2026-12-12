import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import Assignments from '@/pages/platform/tenants/clinics/dentists/assignments';
import Dentists from '@/pages/platform/tenants/clinics/dentists/index';

const pageErrors = vi.hoisted(() => ({}) as Record<string, string>);

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn(), put: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: { errors: pageErrors } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const page = {
    current_page: 1,
    last_page: 1,
    prev_page_url: null,
    next_page_url: null,
};
const dentist = {
    id: 1,
    clinic_id: 50,
    employee_id: 2,
    professional_registration_no: 'A-100',
    license_country_code: 'AF',
    license_type_id: 3,
    license_valid_until: '2020-01-01',
    professional_status: 'active' as const,
    employee_no: 'E-1',
    first_name: 'Zahra',
    last_name: 'Ahmadi',
    clinic_name: 'Clinic',
    license_type_name: 'Dentist license',
    is_expired: true,
};

describe('dentists', () => {
    const props = {
        clinic: { id: 50, name: 'Clinic' },
        dentistsUrl: '/platform/tenants/clinics/50/dentists',
        filters: {
            q: null,
            status: null,
            license: null,
            country: null,
            sort: 'name',
            direction: 'asc',
        },
        dentists: { ...page, data: [dentist] },
        employees: [],
        countries: [{ iso2: 'AF', english_name: 'Afghanistan' }],
        licenseTypes: [],
        canManage: true,
        canViewAssignments: true,
    };

    it('shows an expired license and links assignments in RTL', () => {
        const html = renderToStaticMarkup(<Dentists {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Expired');
        expect(html).toContain('>Add dentist<');
        expect(html).toContain(
            'href="/platform/tenants/clinics/50/dentists/1/assignments"',
        );
    });

    it('is read only across all clinics', () => {
        const html = renderToStaticMarkup(
            <Dentists {...props} clinic={null} canManage={false} />,
        );
        expect(html).toContain('Open a clinic to add or change dentists');
        expect(html).not.toContain('>Add dentist<');
    });
});

describe('dentist assignments', () => {
    const row = {
        id: 4,
        clinic_id: 50,
        dentist_id: 1,
        starts_on: '2030-01-01',
        ends_on: null,
        status: 'active' as const,
        first_name: 'Zahra',
        last_name: 'Ahmadi',
        professional_registration_no: 'A-100',
        clinic_name: 'Clinic',
        branch_name: 'Central',
    };
    const render = (status: 'active' | 'ended') =>
        renderToStaticMarkup(
            <Assignments
                clinic={{ id: 50, name: 'Clinic' }}
                dentist={{
                    id: 1,
                    professional_registration_no: 'A-100',
                    first_name: 'Zahra',
                    last_name: 'Ahmadi',
                }}
                assignmentsUrl="/assignments"
                filters={{
                    q: null,
                    status: null,
                    branch: null,
                    sort: 'starts_on',
                    direction: 'desc',
                }}
                assignments={{ ...page, data: [{ ...row, status }] }}
                branches={[{ id: 2, name: 'Central', closed: false }]}
                canManage
            />,
        );

    it('offers actions on active assignments only', () => {
        expect(render('active')).toContain('>End assignment<');
        expect(render('ended')).not.toContain('>End assignment<');
    });

    // Changing an end date is not a form submission, so its refusal is only a page error.
    it('shows an overlap refused while changing an end date', () => {
        pageErrors.starts_on = 'Already assigned in that period';
        expect(render('active')).toContain('Already assigned in that period');
        delete pageErrors.starts_on;
    });
});
