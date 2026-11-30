import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import BranchMemberships from '@/pages/platform/tenants/clinics/branches/memberships/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: vi.fn(),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const url = '/platform/tenants/clinics/50/branches/2/memberships';
const row = {
    id: 1,
    user_name: 'Zahra',
    username: 'zahra',
    user_is_active: true,
    starts_at: '2040-01-01T09:00',
    ends_at: null,
    status: 'active' as const,
    is_primary: true,
    created_at: '2040-01-01 09:00',
};
const props = {
    clinic: { id: 50, name: 'Clinic' },
    branch: { id: 2, name: 'Central', time_zone: 'Asia/Kabul' },
    branchMembershipsUrl: url,
    memberships: {
        data: [
            row,
            { ...row, id: 2, status: 'suspended' as const },
            { ...row, id: 3, status: 'revoked' as const },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: url + '?page=2',
    },
    filters: {
        q: '',
        status: '',
        period: '',
        primary: '',
        sort: 'starts_at',
        dir: 'desc',
        per_page: 20,
    },
    statuses: [{ value: 'active', label: 'Active' }],
    users: [],
    canManage: true,
    isOpen: true,
};

describe('branch memberships', () => {
    it('lists members with filters and pagination in RTL', () => {
        const html = renderToStaticMarkup(<BranchMemberships {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Zahra');
        expect(html).toContain('2040-01-01 09:00');
        expect(html).toContain('Apply filters');
        expect(html).toContain('href="' + url + '?page=2"');
    });

    it('offers only the actions each status allows', () => {
        const html = renderToStaticMarkup(<BranchMemberships {...props} />);
        expect(html.match(/>Suspend</g)).toHaveLength(1);
        expect(html.match(/>Reactivate</g)).toHaveLength(1);
        expect(html.match(/>Revoke</g)).toHaveLength(2);
        const reader = renderToStaticMarkup(
            <BranchMemberships {...props} canManage={false} />,
        );
        expect(reader).not.toContain('>Revoke<');
        expect(reader).not.toContain('>Add membership<');
    });

    it('keeps only access-removing actions on a closed branch', () => {
        const html = renderToStaticMarkup(
            <BranchMemberships {...props} isOpen={false} />,
        );
        expect(html).not.toContain('>Add membership<');
        expect(html).not.toContain('>Reactivate<');
        expect(html).toContain('>Revoke<');
    });
});
