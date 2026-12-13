import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import RolePermissions from '@/pages/platform/security/role-permissions/index';

const formErrors = vi.hoisted(() => ({ password: '' }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: {},
    useForm: (data: object) => ({
        data,
        errors: 'password' in data && formErrors.password ? formErrors : {},
        processing: false,
    }),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

const role = { id: 1, name: 'Support', code: 'support', is_system: false };
const permission = {
    id: 2,
    code: 'platform.example.read',
    sensitivity: 'critical',
    assignment_role: null,
};
const review = {
    id: 3,
    role_id: role.id,
    role_name: role.name,
    role_code: role.code,
    permission_id: permission.id,
    permission_code: permission.code,
    sensitivity: permission.sensitivity,
    operation: 'assign' as const,
    current: false,
    expected: true,
    before: false,
    after: true,
    additions: [permission.code],
    removals: [],
    status: 'pending',
    reason: 'Support needs this permission.',
    requested_by: 1,
    approved_by: null,
    expires_at: '2026-11-28 12:10:00',
    consumed_at: null,
    expired: false,
};

function render(
    overrides: Partial<Parameters<typeof RolePermissions>[0]> = {},
) {
    return renderToStaticMarkup(
        <RolePermissions
            roles={[role]}
            role={role}
            filters={{}}
            requests={[]}
            audit={[]}
            history={{
                data: [],
                current_page: 1,
                last_page: 1,
                from: null,
                to: null,
                total: 0,
                per_page: 25,
                prev_page_url: null,
                next_page_url: null,
            }}
            review={review}
            permissions={{
                data: [permission],
                current_page: 1,
                last_page: 1,
                from: 1,
                to: 1,
                total: 1,
                per_page: 25,
                prev_page_url: null,
                next_page_url: null,
            }}
            {...overrides}
        />,
    );
}

describe('Role permissions screen', () => {
    it('renders expired history separately with its own pagination', () => {
        const screen = render({
            history: {
                data: [
                    {
                        id: 8,
                        code: permission.code,
                        operation: 'assign',
                        status: 'pending',
                        expires_at: review.expires_at,
                        expired: true,
                    },
                ],
                current_page: 1,
                last_page: 2,
                from: 1,
                to: 25,
                total: 26,
                per_page: 25,
                prev_page_url: null,
                next_page_url: '?history_page=2',
            },
        });
        expect(screen).toContain('No pending or approved requests.');
        expect(screen).toContain('Change history');
        expect(screen).toContain('Expired');
        expect(screen).toContain('history_page=2');
        expect(screen).toContain('change=8');
    });

    it('shows before and after with password approval for a pending request', () => {
        const screen = render();
        expect(screen).toContain('Before');
        expect(screen).toContain('After');
        expect(screen).toContain('Additions');
        expect(screen).toContain('type="password"');
        expect(screen).toContain('Approve change');
        expect(screen).not.toContain('Execute approved change');
    });

    it('requires a password and displays approval validation errors', () => {
        formErrors.password = 'Owner password verification failed.';
        try {
            const screen = render();
            expect(screen).toContain('required');
            expect(screen).toContain('Owner password verification failed.');
        } finally {
            formErrors.password = '';
        }
    });

    it('renders execution only after approval and omits it for expired reviews', () => {
        const approved = { ...review, status: 'approved', approved_by: 1 };
        expect(render({ review: approved })).toContain(
            'Execute approved change',
        );
        expect(render({ review: approved })).not.toContain('type="password"');
        expect(
            render({ review: { ...approved, expired: true } }),
        ).not.toContain('Execute approved change');
    });

    it('keeps system templates read-only even when review data is present', () => {
        const protectedRole = { ...role, is_system: true };
        const screen = render({ role: protectedRole, roles: [protectedRole] });
        expect(screen).toContain('Protected system role');
        expect(screen).not.toContain('>Assign</button>');
        expect(screen).not.toContain('Approve change');
        expect(screen).not.toContain('Execute approved change');
    });
});
