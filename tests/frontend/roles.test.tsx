import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import RolesIndex from '@/pages/platform/security/roles/index';
import type { RoleFilters, RoleRow } from '@/types/role';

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
        transform: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
    }),
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

const abilities = { create: true, update: true, translate: true };

const filters: RoleFilters = {
    q: '',
    scope: 'all',
    kind: 'all',
    sort: 'name',
    dir: 'asc',
    per_page: 25,
};

function render(rows: RoleRow[]) {
    return renderToStaticMarkup(
        <RolesIndex
            abilities={abilities}
            filters={filters}
            languageOptions={[]}
            translationLocale=""
            roleTranslations={{}}
            roles={{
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
        />,
    );
}

describe('Roles screen', () => {
    it('keeps system roles read-only and lets custom roles be edited', () => {
        const screen = render([
            {
                id: 1,
                code: 'platform_admin',
                name: 'Platform Administrator',
                scope: 'platform',
                is_system: true,
            },
            {
                id: 2,
                code: 'support_desk',
                name: 'Support desk',
                scope: 'platform',
                is_system: false,
            },
        ]);

        expect(screen).toContain('Platform Administrator');
        expect(screen).toContain('System');
        expect(screen).toContain('Custom');
        // Edit only for the custom role (rendered in the table and the mobile card);
        // both roles can have translations.
        expect(screen.match(/Edit<\/button>/g)?.length).toBe(2);
        expect(screen.match(/Translations<\/button>/g)?.length).toBe(4);
        expect(screen).toContain('Add role');
    });

    it('offers sorting, filters and page size, and an empty state', () => {
        const screen = render([]);

        expect(screen).toContain('No roles found.');
        expect(screen).toContain('Search by code or name');
        expect(screen).toContain('aria-label="Scope"');
        expect(screen).toContain('aria-label="Type"');
        expect(screen).toContain('aria-label="Rows per page"');
        expect(screen).not.toContain('Edit</button>');
    });
});

describe('Role abilities', () => {
    it('offers no create, edit or translation action by default', () => {
        const html = renderToStaticMarkup(
            <RolesIndex
                filters={filters}
                languageOptions={[]}
                translationLocale=""
                roleTranslations={{}}
                roles={{
                    data: [
                        {
                            id: 2,
                            code: 'support_desk',
                            name: 'Support desk',
                            scope: 'platform',
                            is_system: false,
                        },
                    ],
                    current_page: 1,
                    last_page: 1,
                    from: 1,
                    to: 1,
                    total: 1,
                    per_page: 25,
                    prev_page_url: null,
                    next_page_url: null,
                }}
            />,
        );

        expect(html).toContain('Support desk');
        expect(html).not.toContain('Add role');
        expect(html).not.toContain('Edit</button>');
        expect(html).not.toContain('>Translations<');
    });
});

describe('Clinic-owned roles', () => {
    const clinicRole: RoleRow = {
        id: 9,
        code: 'front_desk',
        name: 'Front desk',
        scope: 'clinic',
        is_system: false,
    };
    const screen = (closed: number[]) =>
        renderToStaticMarkup(
            <RolesIndex
                abilities={abilities}
                filters={filters}
                languageOptions={[]}
                translationLocale=""
                roleTranslations={{}}
                roleClinics={{ 9: 'Khan hospital' }}
                closedClinicRoles={closed}
                roles={{
                    data: [clinicRole],
                    current_page: 1,
                    last_page: 1,
                    from: 1,
                    to: 1,
                    total: 1,
                    per_page: 25,
                    prev_page_url: null,
                    next_page_url: null,
                }}
            />,
        );

    it('shows the owning clinic, allows editing and offers no translations', () => {
        const html = screen([]);
        expect(html).toContain('Khan hospital');
        expect(html).toContain('Edit');
        expect(html).not.toContain('>Translations<');
    });

    it('offers no editing for a closed clinic', () => {
        expect(screen([9])).not.toContain('lucide-pencil');
        expect(screen([])).toContain('lucide-pencil');
    });
});
