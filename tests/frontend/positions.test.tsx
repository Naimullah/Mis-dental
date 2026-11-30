import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import Positions from '@/pages/platform/tenants/clinics/departments/positions/index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
}));
vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ direction: 'rtl', t: (message: string) => message }),
}));

const props = {
    clinic: { id: 50, name: 'Clinic' },
    department: { id: 2, name: 'Operations', is_active: true },
    positionsUrl: '/platform/tenants/clinics/50/departments/2/positions',
    positions: {
        data: [{ id: 1, title: 'Coordinator', is_active: false }],
        prev_page_url: null,
        next_page_url: null,
    },
    filters: { q: null, state: null, sort: 'title', direction: 'asc' },
    canManage: false,
};

describe('positions under a department', () => {
    it('shows the scoped list in RTL for viewers', () => {
        const html = renderToStaticMarkup(<Positions {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('Clinic / Operations');
        expect(html).toContain('Coordinator');
        expect(html).not.toContain('Add position');
    });

    it('hides creation and reactivation for inactive parents', () => {
        const active = renderToStaticMarkup(<Positions {...props} canManage />);
        expect(active).toContain('Add position');
        expect(active).toContain('>Reactivate</button>');
        const inactive = renderToStaticMarkup(
            <Positions
                {...props}
                canManage
                department={{ ...props.department, is_active: false }}
            />,
        );
        expect(inactive).toContain('This department is inactive.');
        expect(inactive).not.toContain('Add position');
        expect(inactive).not.toContain('>Reactivate</button>');
    });
});
