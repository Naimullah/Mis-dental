import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import UserRoles from '@/pages/platform/security/user-roles/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), delete: vi.fn() },
    useForm: (data: object) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        post: vi.fn(),
        reset: vi.fn(),
    }),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message, locale: 'en' }),
}));

const assignment = {
    user_id: 7,
    role_id: 3,
    user_name: 'Zahra Ahmadi',
    username: 'zahra',
    role_name: 'Support desk',
    scope: 'platform' as const,
    assigned_by_name: null,
    assigned_at: '2026-11-01T08:00:00+00:00',
    effective_permissions: ['platform.users.manage'],
};

function render(sort: 'assigned_at' | 'user' | 'role', dir: 'asc' | 'desc', canViewBranchRoles = false) {
    return renderToStaticMarkup(
        <UserRoles
            canViewBranchRoles={canViewBranchRoles}
            assignments={{
                data: [assignment],
                current_page: 1,
                last_page: 1,
                from: 1,
                to: 1,
                total: 1,
                per_page: 25,
                prev_page_url: null,
                next_page_url: null,
            }}
            roleOptions={[
                { id: 3, name: 'Support desk', code: 'support_desk' },
            ]}
            userOptions={[{ id: 7, name: 'Zahra Ahmadi', username: 'zahra' }]}
            filters={{
                role_id: '',
                q: '',
                sort,
                dir,
                per_page: 25,
            }}
        />,
    );
}

describe('User roles screen', () => {
    it('lists assignments with search, page size and sortable columns', () => {
        const screen = render('assigned_at', 'desc', true);

        expect(screen).toContain('Zahra Ahmadi');
        expect(screen).toContain('Support desk');
        expect(screen).not.toContain('All scopes');
        expect(screen).toContain('/platform/tenants/clinics');
        expect(screen).toContain('Deleted user');
        expect(screen).toContain('Search by user or role');
        expect(screen).toContain('aria-label="Rows per page"');
        expect(screen).toContain('Showing :from–:to of :total');
        expect(screen.match(/title="Sort by :column"/g)?.length).toBe(3);
        expect(screen).toContain('aria-sort="descending"');
        expect(screen).toContain('Effective permissions');
        expect(screen).toContain('platform.users.manage');
    });

    it('marks the sorted column and direction', () => {
        const screen = render('user', 'asc');

        expect(screen).not.toContain('/platform/tenants/clinics');
        expect(screen.match(/aria-sort="ascending"/g)?.length).toBe(1);
        expect(screen).not.toContain('aria-sort="descending"');
    });
});
