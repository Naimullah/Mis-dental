import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import { AppSidebar } from '@/components/app-sidebar';
import { SidebarProvider } from '@/components/ui/sidebar';
import { TooltipProvider } from '@/components/ui/tooltip';

const page = vi.hoisted(() => ({
    url: '/platform/security/roles',
    props: {
        can: {} as Record<string, boolean>,
        localeManagementUrl: null as string | null,
    },
}));

vi.mock('@inertiajs/react', () => ({
    // A plain link; drops Inertia-only props such as prefetch.
    Link: ({ children, href, 'aria-current': current }: { children?: ReactNode; href?: unknown; 'aria-current'?: 'page' }) => (
        <a href={typeof href === 'string' ? href : '#'} aria-current={current}>{children}</a>
    ),
    usePage: () => page,
}));

vi.mock('@/lib/i18n', () => ({
    useTrans: () => ({ t: (message: string) => message, isRtl: false }),
}));

vi.mock('@/components/nav-user', () => ({ NavUser: () => null }));
vi.mock('@/components/nav-footer', () => ({ NavFooter: () => null }));
vi.mock('@/components/locale-switcher', () => ({ LocaleSwitcher: () => null }));

/** Collapsible group headings: buttons rendered as sidebar group labels. */
function groupToggles(html: string): string[] {
    return (html.match(/<button[^>]*>/g) ?? []).filter((tag) =>
        tag.includes('data-sidebar="group-label"'),
    );
}

function render(can: Record<string, boolean>) {
    page.props.can = can;

    return renderToStaticMarkup(
        // The app provides TooltipProvider at the root (resources/js/app.tsx).
        <TooltipProvider>
            <SidebarProvider>
                <AppSidebar />
            </SidebarProvider>
        </TooltipProvider>,
    );
}

describe('Platform Admin sidebar', () => {
    it('separates staff and clinical links and hides empty sections', () => {
        const html = render({ viewEmployees: true, viewTeeth: true });
        expect(html).toContain('Staff management');
        expect(html).toContain('Clinical catalog');
        expect(html).not.toContain('Subscriptions');
        expect(html).not.toContain('Scheduling');
    });

    it('renders Master Data and User Management as collapsible groups', () => {
        const screen = render({
            manageMasterData: true,
            viewPermissionCatalog: true,
            manageRoles: true,
            managePlatformUsers: true,
            viewClinicUsers: true,
            manageUserRoles: true,
            manageRolePermissions: true,
        });

        expect(screen).toContain('Master Data');
        expect(screen).toContain('User Management');
        expect(screen).toContain('Roles &amp; Permissions');
        const toggles = groupToggles(screen);
        expect(toggles.length).toBeGreaterThanOrEqual(3);
        for (const toggle of toggles) {
            expect(toggle).toContain('aria-expanded="true"');
        }
        expect(screen).toContain('Countries');
        expect(screen).toContain('Roles');
        expect(screen).toContain('Administrator Baseline');
    });

    it('shows only the items the user may open', () => {
        const screen = render({ viewPermissionCatalog: true });

        expect(screen).toContain('Permissions');
        expect(screen).not.toContain('Master Data');
        expect(screen).not.toContain('>Roles<');
        expect(screen).not.toContain('Audit logs');
        expect(groupToggles(screen)).toHaveLength(1);
    });

    it('shows no Platform Admin section without access', () => {
        const screen = render({});

        expect(screen).not.toContain('Platform Admin');
        expect(groupToggles(screen)).toHaveLength(0);
    });

    it('shows the Teeth link only with catalog access', () => {
        expect(render({ viewTeeth: true })).toContain(
            'href="/platform/master-data/teeth"',
        );
        expect(render({ manageMasterData: true })).not.toContain(
            'href="/platform/master-data/teeth"',
        );
    });
    it('links every P01 screen only with master-data access', () => {
        const links = [
            'countries',
            'currencies',
            'administrative-areas',
            'public-holidays',
            'license-types',
            'identity-document-types',
            'tax-codes',
        ].map((name) => `href="/platform/master-data/${name}"`);
        page.props.localeManagementUrl = '/platform/master-data/locales';
        const allowed = render({ manageMasterData: true });
        page.props.localeManagementUrl = null;
        const denied = render({ viewTeeth: true });

        expect(allowed).toContain('href="/platform/master-data/locales"');
        for (const link of links) {
            expect(allowed).toContain(link);
            expect(denied).not.toContain(link);
        }
    });
});

describe('Clinic sidebar', () => {
    const asClinicUser = (can: Record<string, boolean>) => {
        const props = page.props as Record<string, unknown>;
        props.auth = { user: { scope: 'clinic' } };
        props.clinicContext = { clinic_id: 1, branch_id: 2 };
        const screen = render(can);
        delete props.auth;
        delete props.clinicContext;

        return screen;
    };

    it('keeps Rooms active in the translation editor and filters scheduling links', () => {
        const original = page.url;
        try {
            page.url = '/clinics/1/branches/2/rooms/7/edit?tab=names';
            const html = asClinicUser({ clinicRoomsView: true, appointmentsView: true });
            expect(html).toContain('Scheduling');
            expect(html).toContain('href="/clinics/1/branches/2/rooms" aria-current="page"');
            expect(html).toContain('href="/clinics/1/branches/2/appointments"');
            expect(html).not.toContain('Dentist schedules');
            expect(html).not.toContain('Appointment history');
            expect(asClinicUser({})).not.toContain('Scheduling');
        } finally {
            page.url = original;
        }
    });

    it('lists Patients and Genders only for clinic users who may open them', () => {
        const allowed = asClinicUser({
            clinicPatientsView: true,
            clinicGendersView: true,
        });
        const denied = asClinicUser({});

        expect(allowed).toContain('href="/patient-registry"');
        expect(allowed).toContain('href="/clinics/1/branches/2/genders"');
        expect(denied).not.toContain('href="/patient-registry"');
        expect(denied).not.toContain('/genders"');
    });
});
