import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicLicensesIndex from '@/pages/platform/tenants/clinic-licenses/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    setLayoutProps: vi.fn(),
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        transform: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
    }),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({
        direction: 'ltr',
        t: (message: string, params: Record<string, string | number> = {}) =>
            Object.entries(params).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
    }),
}));

const clinics = [
    { id: 1, name: 'Smile Dental', status: 'draft' },
    { id: 2, name: 'Old Clinic', status: 'closed' },
];
const entities = [
    { id: 5, clinic_id: 1, legal_name: 'Smile Ltd', country_code: 'AF' },
];
const types = [{ id: 9, country_code: 'AF', name: 'Clinic license' }];
const statuses = [
    { value: 'pending', label: 'Pending' },
    { value: 'verified', label: 'Verified' },
    { value: 'rejected', label: 'Rejected' },
];
const filters = {
    q: '',
    clinic: '' as const,
    type: '' as const,
    status: '',
    expiry: '',
    sort: 'expires_on',
    dir: 'asc',
    per_page: 25,
};
const row = (
    id: number,
    clinic: (typeof clinics)[number],
    status: 'pending' | 'verified' | 'rejected',
    expires: string | null,
) => ({
    id,
    clinic_id: clinic.id,
    clinic,
    legal_entity_id: 5,
    legal_entity: { id: 5, legal_name: 'Smile Ltd' },
    license_type_id: 9,
    license_type_name: 'Clinic license',
    license_number: `LIC-${id}`,
    issued_on: '2000-01-01',
    expires_on: expires,
    verification_status: status,
    document_storage_key: null,
});
const page = (data: object[]) => ({
    data,
    current_page: 1,
    last_page: 1,
    prev_page_url: null,
    next_page_url: null,
});

function render(canManage: boolean, canVerify: boolean, data: object[]) {
    return renderToStaticMarkup(
        <ClinicLicensesIndex
            licenses={page(data) as never}
            filters={filters}
            clinics={clinics}
            legalEntities={entities}
            licenseTypes={types}
            statuses={statuses}
            canManage={canManage}
            canVerify={canVerify}
        />,
    );
}

describe('clinic licenses page', () => {
    it('offers edit and decisions only for pending licenses of open clinics', () => {
        const html = render(true, true, [
            row(1, clinics[0], 'pending', '2999-01-01'),
            row(2, clinics[0], 'verified', null),
            row(3, clinics[1], 'pending', '2000-02-01'),
        ]);

        expect(html).toContain('LIC-1');
        expect(html).toContain('Add license');
        expect(html.match(/>Edit<\/button>/g)).toHaveLength(1);
        expect(html.match(/>Verify<\/button>/g)).toHaveLength(1);
        expect(html.match(/>Reject<\/button>/g)).toHaveLength(1);
        expect(html).toContain('Expired');
        expect(html).not.toContain('Delete');
    });

    it('lets a verify-only user decide but not edit', () => {
        const html = render(false, true, [row(1, clinics[0], 'pending', null)]);

        expect(html).not.toContain('Add license');
        expect(html).not.toMatch(/>Edit<\/button>/);
        expect(html).toContain('>Verify</button>');
    });

    it('hides all actions for a view-only user and shows the empty state', () => {
        const html = render(false, false, [
            row(1, clinics[0], 'pending', null),
        ]);

        expect(html).not.toContain('Actions');
        expect(html).not.toMatch(/>(Edit|Verify|Reject)<\/button>/);
        expect(render(true, true, [])).toContain('No licenses found.');
    });
});
