import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ClinicAddressesIndex from '@/pages/platform/tenants/clinic-addresses/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn() },
    setLayoutProps: vi.fn(),
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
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
const countries = [{ iso2: 'AF', english_name: 'Afghanistan' }];
const types = [
    { value: 'head_office', label: 'Head office' },
    { value: 'correspondence', label: 'Correspondence' },
];
const filters = {
    q: '',
    clinic: '' as const,
    country: '',
    type: '',
    sort: 'locality_name',
    dir: 'asc',
    per_page: 25,
};
const row = (id: number, clinic: (typeof clinics)[number]) => ({
    id,
    clinic_id: clinic.id,
    clinic,
    country_code: 'AF',
    administrative_area_id: null,
    administrative_area: null,
    address_type: 'head_office' as const,
    locality_name: 'Kabul',
    street_address: 'Street 1',
    building: null,
    postal_code: '1001',
    landmark: null,
    latitude: null,
    longitude: null,
});
const page = (data: object[]) => ({
    data,
    current_page: 1,
    last_page: 1,
    prev_page_url: null,
    next_page_url: null,
});

function render(canManage: boolean, data: object[]) {
    return renderToStaticMarkup(
        <ClinicAddressesIndex
            addresses={page(data) as never}
            filters={filters}
            clinics={clinics}
            countries={countries}
            types={types}
            canManage={canManage}
        />,
    );
}

describe('clinic addresses page', () => {
    it('lists addresses with edit only for open clinics', () => {
        const html = render(true, [row(1, clinics[0]), row(2, clinics[1])]);

        expect(html).toContain('Smile Dental');
        expect(html).toContain('Head office');
        expect(html).toContain('Add address');
        expect(html.match(/>Edit<\/button>/g)).toHaveLength(1);
        expect(html).not.toContain('Delete');
    });

    it('hides write actions without manage permission', () => {
        const html = render(false, [row(1, clinics[0])]);

        expect(html).not.toContain('Add address');
        expect(html).not.toMatch(/>Edit<\/button>/);
        expect(html).not.toContain('Actions');
    });

    it('shows the empty state', () => {
        expect(render(true, [])).toContain('No addresses found.');
    });
});
