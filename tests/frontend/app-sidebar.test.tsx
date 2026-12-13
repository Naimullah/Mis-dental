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
    Link: ({ children, href }: { children?: ReactNode; href?: unknown }) => (
        <a href={typeof href === 'string' ? href : '#'}>{children}</a>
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
