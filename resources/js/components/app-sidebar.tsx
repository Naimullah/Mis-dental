import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    ArrowRightLeft,
    BadgeCheck,
    BookOpen,
    Building2,
    CalendarDays,
    CalendarX,
    ChevronDown,
    Coins,
    FolderGit2,
    Globe,
    GraduationCap,
    Hash,
    IdCard,
    Languages,
    LayoutGrid,
    Megaphone,
    ListChecks,
    MapPinned,
    Percent,
    ShieldCheck,
    UserCog,
    Users,
    UsersRound,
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
import { index as permissionsIndex } from '@/routes/platform/security/permissions';
import { index as rolePermissionsIndex } from '@/routes/platform/security/role-permissions';
import { index as rolesIndex } from '@/routes/platform/security/roles';
import { index as userRolesIndex } from '@/routes/platform/security/user-roles';
import { index as platformUsersIndex } from '@/routes/platform/security/users';
import { index as clinicUsersIndex } from '@/routes/platform/tenants/clinic-users';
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
        return (
            window.localStorage.getItem(GROUP_STORAGE_PREFIX + id) !== 'closed'
        );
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
    const {
        can,
        localeManagementUrl,
        branchAddressesUrl,
        branchContactsUrl,
        branchLicensesUrl,
        branchWorkingHoursUrl,
        branchClosuresUrl,
        branchMembershipsUrl,
        positionsUrl,
        clinicSubscriptionsUrl,
        clinicUiTranslationsUrl,
        clinicSupportedLocalesUrl,
        branchSupportedLocalesUrl,
        branchSettingsUrl,
        branchTranslationsUrl,
        clinicContext,
        auth,
    } = usePage().props;
    const { t, isRtl } = useTrans();
    const clinicManagementItems: NavItem[] = clinicContext
        ? [
              ...(can?.clinicDashboard
                  ? [
                        {
                            title: t('Clinic dashboard'),
                            href: `/clinic/${clinicContext.clinic_id}/dashboard`,
                            icon: LayoutGrid,
                        },
                    ]
                  : []),
              ...(can?.clinicUsersView
                  ? [
                        {
                            title: t('Clinic users'),
                            href: `/clinic/${clinicContext.clinic_id}/users`,
                            icon: UsersRound,
                        },
                    ]
                  : []),
              ...(can?.clinicBranchDashboard
                  ? [
                        {
                            title: t('Branch dashboard'),
                            href: `/clinic/${clinicContext.clinic_id}/branches/${clinicContext.branch_id}/dashboard`,
                            icon: LayoutGrid,
                        },
                    ]
                  : []),
              ...(can?.clinicUsersView
                  ? [
                        {
                            title: t('Assigned branch users'),
                            href: `/clinic/${clinicContext.clinic_id}/branches/${clinicContext.branch_id}/users`,
                            icon: UsersRound,
                        },
                    ]
                  : []),
          ]
        : [];

    const mainNavItems: NavItem[] = [
        {
            title: t('Dashboard'),
            href: dashboard(),
            icon: LayoutGrid,
        },
        {
            title: t('Getting started'),
            href: '/getting-started',
            icon: GraduationCap,
        },
        // Internal notices are read by clinic users; platform staff manage them per clinic.
        ...(auth?.user?.scope === 'clinic'
            ? [
                  {
                      title: t('Announcements'),
                      href: '/announcements',
                      icon: Megaphone,
                  },
                  {
                      title: t('Patients'),
                      href: '/patient-registry',
                      icon: Users,
                  },
              ]
            : []),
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

    const securityItems: NavItem[] = [];
    const userManagementItems: NavItem[] = [];
    const rolesPermissionsItems: NavItem[] = [];

    if (can?.managePlatformUsers) {
        userManagementItems.push({
            title: t('Platform users'),
            href: platformUsersIndex.url(),
            icon: Users,
        });
    }

    if (can?.viewClinicUsers) {
        userManagementItems.push({
            title: t('Clinic users'),
            href: clinicUsersIndex.url(),
            icon: UsersRound,
        });
    }

    if (branchMembershipsUrl && can?.viewBranchMemberships) {
        userManagementItems.push({
            title: t('Branch memberships'),
            href: branchMembershipsUrl,
            icon: ListChecks,
        });
    }

    if (can?.manageUserRoles) {
        userManagementItems.push({
            title: t('User roles'),
            href: userRolesIndex.url(),
            icon: ShieldCheck,
        });
    }

    if (can?.viewRoles || can?.manageRoles) {
        rolesPermissionsItems.push({
            title: t('Roles'),
            href: rolesIndex.url(),
            icon: UserCog,
        });
    }

    if (can?.viewPermissionCatalog) {
        rolesPermissionsItems.push({
            title: t('Permissions'),
            href: permissionsIndex.url(),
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
        rolesPermissionsItems.push({
            title: t('Role permissions'),
            href: rolePermissionsIndex.url(),
            icon: ShieldCheck,
            prefetch: false,
        });
        rolesPermissionsItems.push({
            title: t('Administrator Baseline'),
            href: '/platform/security/administrator-baseline',
            icon: ShieldCheck,
            prefetch: false,
        });
    }

    const tenantItems: NavItem[] = can?.viewClinics
        ? [
              {
                  title: t('Clinics'),
                  href: '/platform/tenants/clinics',
                  icon: Building2,
              },
          ]
        : [];

    if (can?.viewClinicSubscriptions && clinicSubscriptionsUrl) {
        tenantItems.push({
            title: t('Clinic subscriptions'),
            href: clinicSubscriptionsUrl,
            icon: Coins,
        });
    }

    if (can?.viewPositions && positionsUrl) {
        tenantItems.push({
            title: t('Positions'),
            href: positionsUrl,
            icon: ListChecks,
        });
    }

    if (can?.viewEmployees) {
        tenantItems.push({
            title: t('Employees'),
            href: '/platform/tenants/employees',
            icon: UsersRound,
        });
    }

    if (can?.viewEmployeeAssignments) {
        tenantItems.push({
            title: t('Branch assignments'),
            href: '/platform/tenants/employee-assignments',
            icon: ListChecks,
        });
    }

    if (can?.viewDentists) {
        tenantItems.push({
            title: t('Dentists'),
            href: '/platform/tenants/dentists',
            icon: UsersRound,
        });
    }

    if (can?.viewDentistAssignments) {
        tenantItems.push({
            title: t('Dentist assignments'),
            href: '/platform/tenants/dentist-assignments',
            icon: ListChecks,
        });
    }

    if (can?.viewDepartments) {
        tenantItems.push({
            title: t('Departments'),
            href: '/platform/tenants/departments',
            icon: Building2,
        });
    }

    if (can?.viewClinicServices) {
        tenantItems.push({
            title: t('Clinic services'),
            href: '/platform/tenants/clinic-services',
            icon: ListChecks,
        });
    }

    if (can?.viewSubscriptionPlans) {
        tenantItems.push({
            title: t('Subscription plans'),
            href: '/platform/subscription-plans',
            icon: Coins,
        });
    }

    if (can?.viewClinicSettings) {
        tenantItems.push({
            title: t('Clinic settings'),
            href: '/platform/tenants/clinic-settings',
            icon: ListChecks,
        });
    }

    if (can?.viewClinicAddresses) {
        tenantItems.push({
            title: t('Clinic addresses'),
            href: '/platform/tenants/clinic-addresses',
            icon: MapPinned,
        });
    }
    if (can?.viewBranchAddresses && branchAddressesUrl) {
        tenantItems.push({
            title: t('Branch addresses'),
            href: branchAddressesUrl,
            icon: ListChecks,
        });
    }
    if (can?.viewBranchContacts && branchContactsUrl) {
        tenantItems.push({
            title: t('Branch contacts'),
            href: branchContactsUrl,
            icon: ListChecks,
        });
    }
    if (can?.viewBranchWorkingHours && branchWorkingHoursUrl) {
        tenantItems.push({
            title: t('Branch working hours'),
            href: branchWorkingHoursUrl,
            icon: CalendarDays,
        });
    }
    if (can?.viewBranchSupportedLocales && branchSupportedLocalesUrl) {
        tenantItems.push({
            title: t('Branch languages'),
            href: branchSupportedLocalesUrl,
            icon: Languages,
        });
    }

    if (can?.viewClinicUiTranslations && clinicUiTranslationsUrl) {
        tenantItems.push({
            title: t('Interface translations'),
            href: clinicUiTranslationsUrl,
            icon: Languages,
        });
    }

    if (can?.viewClinicSupportedLocales && clinicSupportedLocalesUrl) {
        tenantItems.push({
            title: t('Supported languages'),
            href: clinicSupportedLocalesUrl,
            icon: Languages,
        });
    }

    if (can?.viewBranchSettings && branchSettingsUrl) {
        tenantItems.push({
            title: t('Branch settings'),
            href: branchSettingsUrl,
            icon: ListChecks,
        });
    }

    if (can?.viewBranchTranslations && branchTranslationsUrl) {
        tenantItems.push({
            title: t('Branch translations'),
            href: branchTranslationsUrl,
            icon: Languages,
        });
    }
    if (can?.viewBranchClosures && branchClosuresUrl) {
        tenantItems.push({
            title: t('Branch closures'),
            href: branchClosuresUrl,
            icon: CalendarX,
        });
    }
    if (can?.viewBranchLicenses && branchLicensesUrl) {
        tenantItems.push({
            title: t('Branch licenses'),
            href: branchLicensesUrl,
            icon: BadgeCheck,
        });
    }

    if (can?.viewClinicContacts) {
        tenantItems.push({
            title: t('Clinic contacts'),
            href: '/platform/tenants/clinic-contacts',
            icon: ListChecks,
        });
    }

    if (can?.viewClinicLicenses) {
        tenantItems.push({
            title: t('Clinic licenses'),
            href: '/platform/tenants/clinic-licenses',
            icon: BadgeCheck,
        });
    }

    if (can?.viewClinicLegalEntities) {
        tenantItems.push({
            title: t('Clinic legal entities'),
            href: '/platform/tenants/clinic-legal-entities',
            icon: Building2,
        });
    }

    if (can?.viewLegalEntityTaxRegistrations) {
        tenantItems.push({
            title: t('Legal entity tax registrations'),
            href: '/platform/tenants/legal-entity-tax-registrations',
            icon: ListChecks,
        });
    }

    if (can?.manageTutorials) {
        tenantItems.push({
            title: t('Tutorial steps'),
            href: '/platform/tenants/tutorial-steps',
            icon: ListChecks,
        });
    }

    if (localeManagementUrl) {
        masterDataItems.push({
            title: t('Locales'),
            href: localeManagementUrl,
            icon: Languages,
        });
    }

    if (can?.viewGenders) {
        masterDataItems.push({
            title: t('Genders'),
            href: '/platform/master-data/genders',
            icon: ListChecks,
        });
    }

    if (can?.viewServiceCategories) {
        masterDataItems.push({
            title: t('Service categories'),
            href: '/platform/master-data/service-categories',
            icon: ListChecks,
        });
    }

    if (can?.viewServices) {
        masterDataItems.push({
            title: t('Services'),
            href: '/platform/master-data/services',
            icon: ListChecks,
        });
    }

    if (can?.viewTeeth) {
        masterDataItems.push({
            title: t('Teeth'),
            href: '/platform/master-data/teeth',
            icon: ListChecks,
        });
    }

    if (can?.viewTeeth) {
        masterDataItems.push({
            title: t('Tooth number mapping'),
            href: '/platform/master-data/tooth-number-mappings',
            icon: ArrowRightLeft,
        });
    }

    if (can?.viewToothNumbering) {
        masterDataItems.push({
            title: t('Tooth numbering systems'),
            href: '/platform/master-data/tooth-numbering-systems',
            icon: Hash,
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
                {clinicManagementItems.length > 0 && (
                    <NavGroup
                        id="clinic-management"
                        label={t('Clinic Management')}
                        items={clinicManagementItems}
                    />
                )}
                {(masterDataItems.length > 0 ||
                    securityItems.length > 0 ||
                    userManagementItems.length > 0 ||
                    rolesPermissionsItems.length > 0 ||
                    tenantItems.length > 0) && (
                    <section aria-label={t('Platform Admin')}>
                        {(localeManagementUrl ||
                            can?.viewTeeth ||
                            can?.viewToothNumbering ||
                            securityItems.length > 0 ||
                            userManagementItems.length > 0 ||
                            rolesPermissionsItems.length > 0 ||
                            tenantItems.length > 0) && (
                            <p className="px-4 pt-2 text-sm font-medium group-data-[collapsible=icon]:hidden">
                                {t('Platform Admin')}
                            </p>
                        )}
                        {tenantItems.length > 0 && (
                            <NavGroup
                                id="tenants"
                                label={t('Tenants')}
                                items={tenantItems}
                            />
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
                        {userManagementItems.length > 0 && (
                            <NavGroup
                                id="user-management"
                                label={t('User Management')}
                                items={userManagementItems}
                            />
                        )}
                        {rolesPermissionsItems.length > 0 && (
                            <NavGroup
                                id="roles-permissions"
                                label={t('Roles & Permissions')}
                                items={rolesPermissionsItems}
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
