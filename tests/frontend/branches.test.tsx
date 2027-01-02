import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import BranchesIndex from '@/pages/platform/tenants/clinics/branches/index';
import type { BranchRow } from '@/types/branch';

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
        t: (message: string, params: Record<string, string | number> = {}) =>
            Object.entries(params).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
    }),
}));

const main: BranchRow = {
    id: 1,
    code: 'MAIN',
    name: 'Main branch',
    legal_entity_id: 8,
    legal_entity_name: 'Registered operator',
    country_iso2: 'AF',
    time_zone: 'Asia/Kabul',
    currency_code: 'AFN',
    default_locale_code: 'fa-AF',
    status: 'active',
    allowed_statuses: ['suspended', 'closed'],
    is_main_branch: true,
    opened_on: '2026-01-15',
    created_at: '2026-11-28T08:00:00+00:00',
};
const north: BranchRow = {
    ...main,
    id: 2,
    code: 'NORTH',
    name: 'North wing',
    is_main_branch: false,
};
const draft: BranchRow = {
    ...main,
    id: 3,
    code: 'DRAFTY',
    name: 'Old town',
    country_iso2: null,
    time_zone: null,
    status: 'draft',
    allowed_statuses: ['active', 'closed'],
    is_main_branch: false,
};
const closed: BranchRow = {
    ...main,
    id: 4,
    code: 'OLD',
    name: 'Closed branch',
    status: 'closed',
    allowed_statuses: [],
    is_main_branch: false,
};

function render(
    options: {
        canManage?: boolean;
        clinicStatus?: 'active' | 'closed';
        rows?: BranchRow[];
    } = {},
) {
    const {
        canManage = true,
        clinicStatus = 'active',
        rows = [main, north, draft, closed],
    } = options;

    return renderToStaticMarkup(
        <BranchesIndex
            clinic={{
                id: 7,
                code: 'KBL-SMILE',
                name: 'Smile Dental',
                status: clinicStatus,
            }}
            branches={{
                data: rows,
                current_page: 1,
                last_page: 1,
                from: rows.length ? 1 : null,
                to: rows.length || null,
                total: rows.length,
                per_page: 25,
                prev_page_url: null,
                next_page_url: null,
            }}
            filters={{
                q: '',
                status: 'all',
                sort: 'name',
                dir: 'asc',
                per_page: 25,
            }}
            statusOptions={[
                { value: 'draft', label: 'Planned' },
                { value: 'active', label: 'Active' },
                { value: 'suspended', label: 'Suspended' },
                { value: 'closed', label: 'Closed' },
            ]}
            languageOptions={[{ code: 'fa-AF', name: 'دری' }]}
            countryOptions={[{ code: 'AF', name: 'Afghanistan' }]}
            currencyOptions={[{ code: 'AFN', name: 'Afghani' }]}
            timeZoneOptions={['Asia/Kabul']}
            legalEntityOptions={[{ id: 8, legal_name: 'Registered operator' }]}
            canManage={canManage}
        />,
    );
}

describe('Branches screen', () => {
    it('shows branch details, the main badge and the allowed actions', () => {
        const screen = render();

        expect(screen).toContain('Smile Dental');
        expect(screen).toContain('Afghanistan');
        expect(screen).toContain('Asia/Kabul');
        expect(screen).toContain('Registered operator');
        expect(screen).toContain('دری');
        expect(screen).toContain('Add branch');
        // Make main: only the active branch that is not already main.
        expect(screen.match(/Make main branch<\/button>/g)?.length).toBe(1);
        // Edit for every branch except the closed one.
        expect(screen.match(/Edit<\/button>/g)?.length).toBe(3);
        expect(screen.match(/Close branch<\/button>/g)?.length).toBe(3);
        expect(screen.match(/Activate<\/button>/g)?.length).toBe(1);
        expect(screen).toContain('—');
    });

    it('is read-only without the manage permission', () => {
        const screen = render({ canManage: false });

        expect(screen).toContain('MAIN');
        expect(screen).not.toContain('Add branch');
        expect(screen).not.toContain('Edit</button>');
        expect(screen).not.toContain('Make main branch');
    });

    it('is frozen when the clinic is closed', () => {
        const screen = render({ clinicStatus: 'closed' });

        expect(screen).toContain(
            'This clinic is closed, so its branches can no longer be changed.',
        );
        expect(screen).not.toContain('Add branch');
        expect(screen).not.toContain('Edit</button>');
    });

    it('shows an empty state', () => {
        expect(render({ rows: [] })).toContain('No branches found.');
    });

    it('renders the resolved branch name and description as text', () => {
        const html = render({
            rows: [
                {
                    ...main,
                    localized_name: 'شعبه مرکزی',
                    public_description: '<b>توضیحات</b>',
                },
            ],
        });

        expect(html).toContain('<bdi>شعبه مرکزی</bdi>');
        expect(html).toContain('&lt;b&gt;توضیحات&lt;/b&gt;');
    });

    it('marks an active branch awaiting a legal entity and hides promotion', () => {
        const screen = render({
            rows: [
                { ...north, legal_entity_id: null, legal_entity_name: null },
            ],
        });

        expect(screen).toContain('Legal entity assignment required');
        expect(screen).not.toContain('Make main branch');
    });
    it('shows a draft branch as Planned in the list and the status filter', () => {
        const screen = render({ rows: [draft] });

        expect(screen).toContain('>Planned<');
        expect(screen).not.toContain('>Draft<');
        expect(screen).toContain('>Activate</button>');
    });
});
