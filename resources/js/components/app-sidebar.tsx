import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    BadgeCheck,
    BookOpen,
    CalendarDays,
    ChevronDown,
    Coins,
    FolderGit2,
    Globe,
    IdCard,
    Languages,
    LayoutGrid,
    MapPinned,
    Percent,
    ShieldCheck,
    UserCog,
    Users,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { LocaleSwitcher } from '@/components/locale-switcher';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTrans } from '@/lib/i18n';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';

const footerNavItems: NavItem[] = [
    {
        title: 'Repository',
        href: 'https://github.com/laravel/react-starter-kit',
        icon: FolderGit2,
    },
    {
        title: 'Documentation',
        href: 'https://laravel.com/docs/starter-kits#react',
        icon: BookOpen,
    },
];

const GROUP_STORAGE_PREFIX = 'sidebar-group:';

/** Remembered open/closed state of a sidebar group in this browser; open by default. */
function storedGroupOpen(id: string): boolean {
    try {
        return window.localStorage.getItem(GROUP_STORAGE_PREFIX + id) !== 'closed';
    } catch {
        return true;
    }
}

function rememberGroupOpen(id: string, open: boolean): void {
    try {
        window.localStorage.setItem(
            GROUP_STORAGE_PREFIX + id,
            open ? 'open' : 'closed',
        );
    } catch {
        // Storage can be unavailable (private mode); the group still works for this visit.
    }
}

/**
 * A collapsible sidebar section (Master Data, Security). The group starts open if it holds
 * the current page, and otherwise as the user last left it. When the sidebar is collapsed to
 * icons, the items always stay visible because the section heading is hidden there.
 */
function NavGroup({
    id,
    label,
    items,
}: {
    id: string;
    label: string;
    items: NavItem[];
}) {
    const { isCurrentUrl } = useCurrentUrl();
    const { state, isMobile } = useSidebar();
    const hasActiveItem = items.some((item) =>
        isCurrentUrl(item.href, undefined, true),
    );
    const [open, setOpen] = useState(
        () => hasActiveItem || storedGroupOpen(id),
    );
    const iconsOnly = state === 'collapsed' && !isMobile;

    const toggle = (next: boolean) => {
        setOpen(next);
        rememberGroupOpen(id, next);
    };

    return (
        <Collapsible
            open={open || iconsOnly}
            onOpenChange={toggle}
            className="group/collapsible"
        >
            <SidebarGroup className="px-2 py-0">
                <SidebarGroupLabel asChild>
                    <CollapsibleTrigger className="w-full text-start hover:bg-sidebar-accent hover:text-sidebar-accent-foreground">
                        <span className="flex-1">{label}</span>
                        <ChevronDown
                            aria-hidden
                            className="transition-transform duration-200 group-data-[state=closed]/collapsible:-rotate-90 rtl:group-data-[state=closed]/collapsible:rotate-90"
                        />
                    </CollapsibleTrigger>
                </SidebarGroupLabel>
                <CollapsibleContent>
                    <SidebarMenu>
                        {items.map((item) => (
                            <SidebarMenuItem key={item.title}>
                                <SidebarMenuButton
                                    asChild
                                    isActive={isCurrentUrl(
                                        item.href,
                                        undefined,
                                        true,
                                    )}
                                    tooltip={{ children: item.title }}
                                >
                                    <Link
                                        href={item.href}
                                        prefetch={item.prefetch ?? true}
                                    >
                                        {item.icon && <item.icon />}
                                        <span>{item.title}</span>
                                    </Link>
                                </SidebarMenuButton>
                            </SidebarMenuItem>
                        ))}
                    </SidebarMenu>
                </CollapsibleContent>
            </SidebarGroup>
        </Collapsible>
    );
}

export function AppSidebar() {
    const { can, localeManagementUrl } = usePage().props;
    const { t, isRtl } = useTrans();

    const mainNavItems: NavItem[] = [
        {
            title: t('Dashboard'),
            href: dashboard(),
            icon: LayoutGrid,
        },
    ];

    const masterDataItems: NavItem[] = can?.manageMasterData
        ? [
              {
                  title: t('Countries'),
                  href: '/platform/master-data/countries',
                  icon: Globe,
              },
              {
                  title: t('Currencies'),
                  href: '/platform/master-data/currencies',
                  icon: Coins,
              },
              {
                  title: t('Administrative areas'),
                  href: '/platform/master-data/administrative-areas',
                  icon: MapPinned,
              },
              {
                  title: t('Public holidays'),
                  href: '/platform/master-data/public-holidays',
                  icon: CalendarDays,
              },
              {
                  title: t('License types'),
                  href: '/platform/master-data/license-types',
                  icon: BadgeCheck,
              },
              {
                  title: t('Identity document types'),
                  href: '/platform/master-data/identity-document-types',
                  icon: IdCard,
              },
              {
                  title: t('Tax codes'),
                  href: '/platform/master-data/tax-codes',
                  icon: Percent,
              },
          ]
        : [];

    const securityItems: NavItem[] = can?.viewPermissionCatalog
        ? [
              {
                  title: t('Permissions'),
                  href: '/platform/security/permissions',
                  icon: ShieldCheck,
              },
          ]
        : [];

    if (can?.managePlatformUsers) {
        securityItems.push({
            title: t('Users'),
            href: '/platform/security/users',
            icon: Users,
        });
    }

    if (can?.manageRoles) {
        securityItems.push({
            title: t('Roles'),
            href: '/platform/security/roles',
            icon: UserCog,
        });
    }

    if (can?.manageUserRoles) {
        securityItems.push({
            title: t('User roles'),
            href: '/platform/security/user-roles',
            icon: ShieldCheck,
        });
    }

    if (can?.viewAuditLogs) {
        securityItems.push({
            title: t('Audit logs'),
            href: '/platform/security/audit-logs',
            icon: ShieldCheck,
            prefetch: false,
        });
    }

    if (can?.manageRolePermissions) {
        securityItems.push({
            title: t('Role permissions'),
            href: '/platform/security/role-permissions',
            icon: ShieldCheck,
            prefetch: false,
        });
    }

    if (localeManagementUrl) {
        masterDataItems.push({
            title: t('Locales'),
            href: localeManagementUrl,
            icon: Languages,
        });
    }

    return (
        <Sidebar
            collapsible="icon"
            variant="inset"
            side={isRtl ? 'right' : 'left'}
        >
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
                {(masterDataItems.length > 0 || securityItems.length > 0) && (
                    <section aria-label={t('Platform Admin')}>
                        {(localeManagementUrl || securityItems.length > 0) && (
                            <p className="px-4 pt-2 text-sm font-medium group-data-[collapsible=icon]:hidden">
                                {t('Platform Admin')}
                            </p>
                        )}
                        {masterDataItems.length > 0 && (
                            <NavGroup
                                id="master-data"
                                label={t('Master Data')}
                                items={masterDataItems}
                            />
                        )}
                        {securityItems.length > 0 && (
                            <NavGroup
                                id="security"
                                label={t('Security')}
                                items={securityItems}
                            />
                        )}
                    </section>
                )}
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <LocaleSwitcher />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
