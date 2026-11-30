import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import BranchRoles from '@/pages/platform/tenants/clinics/branches/memberships/roles';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const url = '/platform/tenants/clinics/50/branches/2/memberships/7/roles';
const props = {
    clinic: { id: 50, name: 'Clinic' },
    branch: { id: 2, name: 'Central', time_zone: 'Asia/Kabul' },
    member: { name: 'Zahra', username: 'zahra', status: 'Active' },
    membershipsUrl: '/platform/tenants/clinics/50/branches/2/memberships',
    rolesUrl: url,
    assignments: {
        data: [
            {
                id: 1,
                name: 'Reception',
                code: 'reception',
                assigned_by_name: 'Owner',
                assigned_at: '2040-01-01 09:00',
            },
        ],
        current_page: 1,
        last_page: 2,
        prev_page_url: null,
        next_page_url: url + '?page=2',
    },
    filters: { q: '', sort: 'name', dir: 'asc', per_page: 20 },
    options: [{ id: 2, name: 'Nurse', code: 'nurse' }],
    canManage: true,
    isOpen: true,
    isRevoked: false,
};

describe('branch roles', () => {
    it('lists assigned roles and lets a manager assign and remove in RTL', () => {
        const html = renderToStaticMarkup(<BranchRoles {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Reception');
        expect(html).toContain('>Assign role<');
        expect(html).toContain('>Remove<');
        expect(html).toContain('href="' + url + '?page=2"');
    });

    it('is read only for a revoked membership', () => {
        const html = renderToStaticMarkup(
            <BranchRoles {...props} canManage={false} isRevoked />,
        );
        expect(html).toContain('This membership is revoked');
        expect(html).not.toContain('>Assign role<');
        expect(html).not.toContain('>Remove<');
    });

    it('keeps removal only on a closed branch', () => {
        const html = renderToStaticMarkup(
            <BranchRoles {...props} isOpen={false} />,
        );
        expect(html).not.toContain('>Assign role<');
        expect(html).toContain('>Remove<');
    });
});
