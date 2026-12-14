import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import BranchClosuresIndex from '@/pages/platform/tenants/clinics/branches/closures/index';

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

const phases = [
    { value: 'upcoming', label: 'Upcoming' },
    { value: 'active', label: 'Active' },
    { value: 'completed', label: 'Completed' },
];
const row = (id: number, phase: 'upcoming' | 'active' | 'completed') => ({
    id,
    starts_at: '2027-03-01T09:00',
    ends_at: '2027-03-01T13:00',
    reason: `Reason ${id}`,
    phase,
    created_at: '2027-01-10 12:30',
    creator_name: 'Owner',
});
const base = {
    clinic: { id: 1, name: 'Smile Dental' },
    branch: { id: 2, name: 'Main', time_zone: 'Asia/Kabul' },
    branchClosuresUrl: '/platform/tenants/clinics/1/branches/2/closures',
    closures: {
        data: [row(1, 'upcoming'), row(2, 'active'), row(3, 'completed')],
        current_page: 1,
        last_page: 2,
        from: 1,
        to: 3,
        total: 4,
        per_page: 20,
        prev_page_url: null,
        next_page_url: '/next',
    },
    filters: {
        q: '',
        phase: '',
        sort: 'starts_at',
        dir: 'desc',
        per_page: 20,
        starts_from: '',
        starts_to: '',
        ends_from: '',
        ends_to: '',
    },
    phases,
    canManage: true,
};

describe('branch closures page', () => {
    it('lists closures with status, time zone, sortable headers and pagination', () => {
        const html = renderToStaticMarkup(<BranchClosuresIndex {...base} />);
        expect(html).toContain('Branch closures');
        expect(html).toContain('Asia/Kabul');
        expect(html).toContain('Reason 1');
        expect(html).toContain('2027-03-01 09:00');
        expect(html).toContain('aria-sort="descending"');
        expect(html).toContain('Page 1 of 2');
        expect(html).toContain('href="/next"');
        expect(html).toContain('Add closure');
        expect(html).not.toContain('Delete');
    });

    it('offers edit only for upcoming closures', () => {
        const html = renderToStaticMarkup(<BranchClosuresIndex {...base} />);
        expect(html.match(/>Edit</g)).toHaveLength(1);
        expect(html.match(/>Details</g)).toHaveLength(3);
    });

    it('is read only without manage access', () => {
        const html = renderToStaticMarkup(
            <BranchClosuresIndex {...base} canManage={false} />,
        );
        expect(html).not.toContain('Add closure');
        expect(html).not.toContain('>Edit<');
        expect(html).toContain('>Details<');
    });

    it('blocks scheduling and warns when the branch has no time zone', () => {
        const html = renderToStaticMarkup(
            <BranchClosuresIndex
                {...base}
                branch={{ ...base.branch, time_zone: null }}
            />,
        );
        expect(html).toContain(
            'Set the branch time zone before scheduling a closure.',
        );
        expect(html).not.toContain('Add closure');
        expect(html).not.toContain('>Edit<');
    });

    it('shows an empty state', () => {
        const html = renderToStaticMarkup(
            <BranchClosuresIndex
                {...base}
                closures={{
                    ...base.closures,
                    data: [],
                    total: 0,
                    last_page: 1,
                    next_page_url: null,
                }}
            />,
        );
        expect(html).toContain('No branch closures found.');
    });
});
