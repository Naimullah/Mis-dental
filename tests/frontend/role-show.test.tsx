import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import RoleShow from '@/pages/platform/security/roles/show';

vi.mock('@inertiajs/react', () => ({ Head: () => null, router: { put: vi.fn() } }));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

describe('role details', () => {
    it('renders role permissions assignments translations and audit history', () => {
        const html = renderToStaticMarkup(
            <RoleShow
                role={{
                    id: 1,
                    code: 'platform_admin',
                    name: 'Platform Administrator',
                    scope: 'platform',
                    is_system: true,
                    clinic_id: null,
                }}
                permissionEditor={{ can_edit: false, blocked_reason: null, catalog: [] }}
                permissions={[
                    {
                        id: 1,
                        code: 'platform.users.manage',
                        description: 'Manage users',
                        sensitivity: 'high',
                    },
                ]}
                platformUsers={[
                    {
                        id: 4,
                        username: 'platform_admin',
                        name: 'Platform Administrator',
                        is_active: true,
                    },
                ]}
                branchAssignments={[]}
                translations={[]}
                auditHistory={[]}
            />,
        );
        expect(html).toContain('Platform Administrator');
        expect(html).toContain('platform.users.manage');
        expect(html).toContain('Assigned users');
        expect(html).toContain('No audit history.');
    });
});

describe('role permission checklist', () => {
    it('offers every permission as a checkbox for an editable custom role', () => {
        const html = renderToStaticMarkup(
            <RoleShow
                role={{
                    id: 9,
                    code: 'front_desk',
                    name: 'Front desk',
                    scope: 'clinic',
                    is_system: false,
                    clinic_id: 1,
                }}
                permissionEditor={{
                    can_edit: true,
                    blocked_reason: null,
                    catalog: [
                        { id: 1, code: 'clinic.patients.view', description: 'View patients', sensitivity: 'high' },
                        { id: 2, code: 'clinic.patients.create', description: 'Register patients', sensitivity: 'high' },
                    ],
                }}
                permissions={[{ id: 1, code: 'clinic.patients.view', description: 'View patients', sensitivity: 'high' }]}
                platformUsers={[]}
                branchAssignments={[]}
                translations={[]}
                auditHistory={[]}
            />,
        );

        expect(html).toContain('Edit permissions');
        expect(html).toContain('Save permissions');
        expect(html).toContain('Register patients');
        expect(html).toContain('(1/2)');
    });
});
