import { Link, usePage } from "@inertiajs/react";
import { useState } from "react";
import {
    ArrowRightLeft,
    BookUser,
    HeartPulse,
    Phone,
    FlaskConical,
    Bell,
    Pill,
    UserPlus,
    BadgeCheck,
    BookOpen,
    Building2,
    CalendarDays,
    CalendarX,
    ChevronDown,
    Coins,
    CreditCard,
    Landmark,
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
    ReceiptText,
    Stethoscope,
    ClipboardCheck,
    ClipboardList,
    ShieldCheck,
    Settings,
    UserCog,
    Users,
    UsersRound,
    ArrowLeftRight,
} from "lucide-react";
import AppLogo from "@/components/app-logo";
import { LocaleSwitcher } from "@/components/locale-switcher";
import { NavFooter } from "@/components/nav-footer";
import { NavMain } from "@/components/nav-main";
import { NavUser } from "@/components/nav-user";
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from "@/components/ui/collapsible";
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
} from "@/components/ui/sidebar";
import { useCurrentUrl } from "@/hooks/use-current-url";
import { toUrl } from "@/lib/utils";
import { useTrans } from "@/lib/i18n";
import { dashboard } from "@/routes";
import { index as permissionsIndex } from "@/routes/platform/security/permissions";
import { index as rolePermissionsIndex } from "@/routes/platform/security/role-permissions";
import { index as rolesIndex } from "@/routes/platform/security/roles";
import { index as userRolesIndex } from "@/routes/platform/security/user-roles";
import { index as platformUsersIndex } from "@/routes/platform/security/users";
import { index as clinicUsersIndex } from "@/routes/platform/tenants/clinic-users";
import type { NavItem } from "@/types";

const footerNavItems: NavItem[] = [
    {
        title: "Repository",
        href: "https://github.com/laravel/react-starter-kit",
        icon: FolderGit2,
    },
    {
        title: "Documentation",
        href: "https://laravel.com/docs/starter-kits#react",
        icon: BookOpen,
    },
];

const GROUP_STORAGE_PREFIX = "sidebar-group:";

/** Remembered open/closed state of a sidebar group in this browser; open by default. */
function storedGroupOpen(id: string): boolean {
    try {
        return (
            window.localStorage.getItem(GROUP_STORAGE_PREFIX + id) !== "closed"
        );
    } catch {
        return true;
    }
}

function rememberGroupOpen(id: string, open: boolean): void {
    try {
        window.localStorage.setItem(
            GROUP_STORAGE_PREFIX + id,
            open ? "open" : "closed",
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
    active,
}: {
    id: string;
    label: string;
    items: NavItem[];
    active?: NavItem;
}) {
    const { state, isMobile } = useSidebar();
    const hasActiveItem = Boolean(active);
    const [open, setOpen] = useState(
        () => hasActiveItem || storedGroupOpen(id),
    );
    const iconsOnly = state === "collapsed" && !isMobile;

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
                                    isActive={item === active}
                                    tooltip={{ children: item.title }}
                                >
                                    <Link
                                        aria-current={
                                            item === active ? "page" : undefined
                                        }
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
        clinicSupportedLocalesUrl,
        branchSupportedLocalesUrl,
        branchSettingsUrl,
        branchTranslationsUrl,
        financialAccountsUrl,
        paymentMethodsUrl,
        patientPaymentsUrl,
        patientNavigation,
        doctorCommissionsUrl,
        paymentAllocationsUrl,
        patientCreditNotesUrl,
        patientRefundsUrl,
        appointmentHoldsUrl,
        invoicesUrl,
        examinationsUrl,
        prescriptionsUrl,
        medicinesUrl,
        ingredientsUrl,
        medicineIngredientsUrl,
        notificationDeliveriesUrl,
        dentalFindingsUrl,
        diagnosesUrl,
        treatmentPlansUrl,
        treatmentSessionsUrl,
        laboratoryCasesUrl,
        clinicContext,
        auth,
    } = usePage().props;
    const { t, isRtl } = useTrans();
    const clinicNavigationContext =
        clinicContext &&
        Number.isSafeInteger(clinicContext.clinic_id) &&
        Number.isSafeInteger(clinicContext.branch_id)
            ? clinicContext
            : null;
    const clinicManagementItems: NavItem[] = clinicNavigationContext
        ? [
              ...(can?.clinicDashboard
                  ? [
                        {
                            title: t("Clinic dashboard"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/dashboard`,
                            icon: LayoutGrid,
                        },
                    ]
                  : []),
              ...(can?.clinicBranchDashboard
                  ? [
                        {
                            title: t("Branch dashboard"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/dashboard`,
                            icon: LayoutGrid,
                        },
                    ]
                  : []),
              ...(can?.clinicUsersView
                  ? [
                        {
                            title: t("Clinic users"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/users`,
                            icon: UsersRound,
                        },
                    ]
                  : []),
              ...(can?.clinicUsersView
                  ? [
                        {
                            title: t("Assigned branch users"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/users`,
                            icon: UsersRound,
                        },
                    ]
                  : []),
              ...(can?.clinicMembershipsView
                  ? [
                        {
                            title: t("Memberships and roles"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/memberships`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
              ...(can?.clinicBranchesView
                  ? [
                        {
                            title: t("Clinic branches"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/branches`,
                            icon: Building2,
                        },
                    ]
                  : []),
              ...(branchAddressesUrl && can?.viewBranchAddressesScoped
                  ? [
                        {
                            title: t("Branch addresses"),
                            href: branchAddressesUrl,
                            icon: MapPinned,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(branchContactsUrl && can?.viewBranchContacts
                  ? [
                        {
                            title: t("Branch contacts"),
                            href: branchContactsUrl,
                            icon: Phone,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.auditLogs
                  ? [
                        {
                            title: t("Audit logs"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/audit-logs`,
                            icon: ShieldCheck,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.documentTemplates
                  ? [
                        {
                            title: t("Document templates"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/document-templates`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.notificationTemplates
                  ? [
                        {
                            title: t("Notification templates"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/notification-templates`,
                            icon: Bell,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.expenseCategories
                  ? [
                        {
                            title: t("Expense categories"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/expense-categories`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.inventoryCategories
                  ? [
                        {
                            title: t("Inventory categories"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/inventory-categories`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.inventoryItems
                  ? [
                        {
                            title: t("Inventory items"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/inventory-items`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.inventoryLots
                  ? [
                        {
                            title: t("Inventory lots"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/inventory-lots`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.inventoryItemUnits
                  ? [
                        {
                            title: t("Item units"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/inventory-item-units`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.suppliers
                  ? [
                        {
                            title: t("Suppliers"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/suppliers`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.laboratoryInvoices
                  ? [
                        {
                            title: t("Laboratory invoices"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/laboratory-invoices`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.supplierInvoices
                  ? [
                        {
                            title: t("Supplier invoices"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/supplier-invoices`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.dentalLaboratories
                  ? [
                        {
                            title: t("Dental laboratories"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/dental-laboratories`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.laboratoryServices
                  ? [
                        {
                            title: t("Laboratory services"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/laboratory-services`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.purchaseOrders
                  ? [
                        {
                            title: t("Purchase orders"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/purchase-orders`,
                            icon: ClipboardList,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.goodsReceipts
                  ? [
                        {
                            title: t("Goods receipts"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/goods-receipts`,
                            icon: ClipboardCheck,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.stockTransactions
                  ? [
                        {
                            title: t("Stock transactions"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/stock-transactions`,
                            icon: ClipboardList,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.stockTransfers
                  ? [
                        {
                            title: t("Stock transfers"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/stock-transfers`,
                            icon: ClipboardList,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.stockLocations
                  ? [
                        {
                            title: t("Stock locations"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/stock-locations`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.inventoryReorderPolicies
                  ? [
                        {
                            title: t("Reorder policies"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/inventory-reorder-policies`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.payrollPeriods
                  ? [
                        {
                            title: t("Payroll periods"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/payroll-periods`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.payrolls
                  ? [
                        {
                            title: t("Payrolls"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/payrolls`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.doctorContracts
                  ? [
                        {
                            title: t("Dentist compensation contracts"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/doctor-compensation-contracts`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.payrollPayments
                  ? [
                        {
                            title: t("Salary payments"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/payroll-payments`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.exchangeRates
                  ? [
                        {
                            title: t("Exchange rates"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/exchange-rates`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.financialTransfers
                  ? [
                        {
                            title: t("Financial transfers"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/financial-transfers`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.journalEntries
                  ? [
                        {
                            title: t("Journal entries"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/journal-entries`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.payrollAllocations
                  ? [
                        {
                            title: t("Payroll allocations"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/payroll-allocations`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.expenseAllocations
                  ? [
                        {
                            title: t("Expense allocations"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/expense-allocations`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.expenses
                  ? [
                        {
                            title: t("Expenses"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/expenses`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.recurringExpenses
                  ? [
                        {
                            title: t("Recurring expenses"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/recurring-expenses`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.accountingPeriods
                  ? [
                        {
                            title: t("Accounting periods"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/accounting-periods`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.salaryStructures
                  ? [
                        {
                            title: t("Salary structures"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/employee-salary-structures`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.salaryStructures
                  ? [
                        {
                            title: t("Doctor compensation contracts"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/doctor-compensation-contracts`,
                            icon: Coins,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.uiTranslations
                  ? [
                        {
                            title: t("Interface translations"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/ui-translations`,
                            icon: Languages,
                            prefetch: false,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.taxRegistrations
                  ? [
                        {
                            title: t("Legal entity tax registrations"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/legal-entity-tax-registrations`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
              ...(can?.clinicSettingsView
                  ? [
                        {
                            title: t("Clinic settings"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/settings`,
                            icon: Settings,
                        },
                    ]
                  : []),
              ...(can?.documentNumberingPoliciesView
                  ? [
                        {
                            title: t("Document numbering"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/document-numbering-policies`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
          ]
        : [];
    const clinicFinanceItems: NavItem[] = [];
    if (invoicesUrl) {
        clinicFinanceItems.push({
            title: t("Invoices"),
            href: invoicesUrl,
            icon: ReceiptText,
            prefetch: false,
        });
    }
    if (patientPaymentsUrl) {
        clinicFinanceItems.push({
            title: t("Patient payments"),
            href: patientPaymentsUrl,
            icon: ReceiptText,
            prefetch: false,
        });
    }
    if (doctorCommissionsUrl) {
        clinicFinanceItems.push({
            title: t("Doctor commissions"),
            href: doctorCommissionsUrl,
            icon: ReceiptText,
            prefetch: false,
        });
    }
    if (patientCreditNotesUrl) {
        clinicFinanceItems.push({
            title: t("Credit notes"),
            href: patientCreditNotesUrl,
            icon: ReceiptText,
            prefetch: false,
        });
    }
    if (patientRefundsUrl) {
        clinicFinanceItems.push({
            title: t("Patient refunds"),
            href: patientRefundsUrl,
            icon: ReceiptText,
            prefetch: false,
        });
    }
    if (paymentAllocationsUrl) {
        clinicFinanceItems.push({
            title: t("Payment allocations"),
            href: paymentAllocationsUrl,
            icon: ReceiptText,
            prefetch: false,
        });
    }
    if (financialAccountsUrl) {
        clinicFinanceItems.push({
            title: t("Financial accounts"),
            href: financialAccountsUrl,
            icon: Landmark,
            prefetch: false,
        });
    }
    if (paymentMethodsUrl) {
        clinicFinanceItems.push({
            title: t("Payment methods"),
            href: paymentMethodsUrl,
            icon: CreditCard,
            prefetch: false,
        });
    }
    const schedulingItems: NavItem[] = clinicNavigationContext
        ? [
              ...(can?.clinicRoomsView
                  ? [
                        {
                            title: t("Rooms"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/rooms`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
              ...(can?.dentistSchedulesView
                  ? [
                        {
                            title: t("Dentist schedules"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/dentist-schedules`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
              ...(can?.appointmentsView
                  ? [
                        {
                            title: t("Appointments"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/appointments`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
              ...(can?.appointmentEventsView
                  ? [
                        {
                            title: t("Appointment history"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/appointment-events`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
          ]
        : [];
    if (appointmentHoldsUrl) {
        schedulingItems.push({
            title: t("Appointment holds"),
            href: appointmentHoldsUrl,
            icon: ListChecks,
            prefetch: false,
        });
    }
    const careItems: NavItem[] = clinicNavigationContext
        ? [
              ...(clinicNavigationContext.consentTemplates
                  ? [
                        {
                            title: t("Consent templates"),
                            href: `/clinic/${clinicNavigationContext.clinic_id}/consent-templates`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
              ...(clinicNavigationContext.medicalConditions
                  ? [
                        {
                            title: t("Medical conditions"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/medical-conditions`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
              ...(can?.clinicGendersView
                  ? [
                        {
                            title: t("Genders"),
                            href: `/clinics/${clinicNavigationContext.clinic_id}/branches/${clinicNavigationContext.branch_id}/genders`,
                            icon: ListChecks,
                        },
                    ]
                  : []),
          ]
        : [];
    let activePatientItem: NavItem | undefined;
    if (auth?.user?.scope === "clinic" && can?.clinicPatientsView) {
        const patients: NavItem = {
            title: t("Patients"),
            href: "/patient-registry",
            icon: Users,
            prefetch: false,
        };
        const patientItems = [patients];
        if (patientNavigation?.active === "patients") activePatientItem = patients;
        const icons = {
            register: UserPlus,
            reviews: ClipboardCheck,
            addresses: MapPinned,
            documents: IdCard,
            methods: Phone,
            contacts: BookUser,
            conditions: Stethoscope,
            allergies: HeartPulse,
            medications: Pill,
            requests: ArrowLeftRight,
        };
        for (const [key, icon] of Object.entries(icons)) {
            const link = patientNavigation?.links[key];
            if (!link) continue;
            const item = { title: t(link.title), href: link.url, icon, prefetch: false };
            patientItems.push(item);
            if (patientNavigation?.active === key) activePatientItem = item;
        }
        careItems.unshift(...patientItems);
    }

    const mainNavItems: NavItem[] = [
        {
            title: t("Dashboard"),
            href: dashboard(),
            icon: LayoutGrid,
        },
        {
            title: t("Getting started"),
            href: "/getting-started",
            icon: GraduationCap,
        },
        // Internal notices are read by clinic users; platform staff manage them per clinic.
        ...(auth?.user?.scope === "clinic"
            ? [
                  {
                      title: t("Announcements"),
                      href: "/announcements",
                      icon: Megaphone,
                  },
              ]
            : []),
    ];

    const masterDataItems: NavItem[] = can?.manageMasterData
        ? [
              {
                  title: t("Countries"),
                  href: "/platform/master-data/countries",
                  icon: Globe,
              },
              {
                  title: t("Currencies"),
                  href: "/platform/master-data/currencies",
                  icon: Coins,
              },
              {
                  title: t("License types"),
                  href: "/platform/master-data/license-types",
                  icon: BadgeCheck,
              },
              {
                  title: t("Tax codes"),
                  href: "/platform/master-data/tax-codes",
                  icon: Percent,
              },
          ]
        : [];

    if (can?.viewPublicHolidays) {
        masterDataItems.push({
            title: t("Public holidays"),
            href: "/platform/master-data/public-holidays",
            icon: CalendarDays,
        });
    }

    if (can?.viewExchangeRates) {
        masterDataItems.push({
            title: t("Exchange rates"),
            href: "/platform/master-data/exchange-rates",
            icon: Coins,
        });
    }

    if (can?.viewMeasurementUnits) {
        masterDataItems.push({
            title: t("Measurement units"),
            href: "/platform/master-data/measurement-units",
            icon: BadgeCheck,
        });
    }

    if (can?.viewMedicines) {
        masterDataItems.push({ title: t("Medicines"), href: "/platform/master-data/medicines", icon: Pill });
    }
    if (can?.viewIngredients) {
        masterDataItems.push({ title: t("Ingredients"), href: "/platform/master-data/ingredients", icon: FlaskConical });
    }
    if (can?.viewMedicineIngredients) {
        masterDataItems.push({ title: t("Medicine ingredients"), href: "/platform/master-data/medicine-ingredients", icon: FlaskConical });
    }

    if (can?.viewSpecialties) {
        masterDataItems.push({
            title: t("Specialties"),
            href: "/platform/master-data/specialties",
            icon: BadgeCheck,
        });
    }

    if (can?.viewIdentityDocumentTypes) {
        masterDataItems.push({
            title: t("Identity document types"),
            href: "/platform/master-data/identity-document-types",
            icon: IdCard,
        });
    }

    if (can?.viewAdministrativeAreas) {
        masterDataItems.push({
            title: t("Administrative areas"),
            href: "/platform/master-data/administrative-areas",
            icon: MapPinned,
        });
    }

    const staffItems: NavItem[] = [];
    const branchItems: NavItem[] = [];
    const languageItems: NavItem[] = [];
    const subscriptionItems: NavItem[] = [];
    const clinicalItems: NavItem[] = [];
    const securityItems: NavItem[] = [];
    const userManagementItems: NavItem[] = [];
    const rolesPermissionsItems: NavItem[] = [];

    if (can?.managePlatformUsers) {
        userManagementItems.push({
            title: t("Platform users"),
            href: platformUsersIndex.url(),
            icon: Users,
        });
    }

    if (can?.viewClinicUsers) {
        userManagementItems.push({
            title: t("Clinic users"),
            href: clinicUsersIndex.url(),
            icon: UsersRound,
        });
    }

    if (branchMembershipsUrl && can?.viewBranchMemberships) {
        userManagementItems.push({
            title: t("Branch memberships"),
            href: branchMembershipsUrl,
            icon: ListChecks,
        });
    }

    if (can?.manageUserRoles) {
        userManagementItems.push({
            title: t("User roles"),
            href: userRolesIndex.url(),
            icon: ShieldCheck,
        });
    }

    if (can?.viewRoles || can?.manageRoles) {
        rolesPermissionsItems.push({
            title: t("Roles"),
            href: rolesIndex.url(),
            icon: UserCog,
        });
    }

    if (can?.viewPermissionCatalog) {
        rolesPermissionsItems.push({
            title: t("Permissions"),
            href: permissionsIndex.url(),
            icon: ShieldCheck,
        });
    }

    if (can?.viewAuditLogs) {
        securityItems.push({
            title: t("Audit logs"),
            href: "/platform/security/audit-logs",
            icon: ShieldCheck,
            prefetch: false,
        });
    }

    if (can?.manageRolePermissions) {
        rolesPermissionsItems.push({
            title: t("Role permissions"),
            href: rolePermissionsIndex.url(),
            icon: ShieldCheck,
            prefetch: false,
        });
        rolesPermissionsItems.push({
            title: t("Administrator Baseline"),
            href: "/platform/security/administrator-baseline",
            icon: ShieldCheck,
            prefetch: false,
        });
    }

    const tenantItems: NavItem[] = can?.viewClinics
        ? [
              {
                  title: t("Clinics"),
                  href: "/platform/tenants/clinics",
                  icon: Building2,
              },
          ]
        : [];

    if (can?.viewClinicSubscriptions && clinicSubscriptionsUrl) {
        subscriptionItems.push({
            title: t("Clinic subscriptions"),
            href: clinicSubscriptionsUrl,
            icon: Coins,
        });
    }

    if (can?.viewPositions && positionsUrl) {
        staffItems.push({
            title: t("Positions"),
            href: positionsUrl,
            icon: ListChecks,
        });
    }

    if (can?.viewEmployees) {
        staffItems.push({
            title: t("Employees"),
            href: "/platform/tenants/employees",
            icon: UsersRound,
        });
    }

    if (can?.viewEmployeeAssignments) {
        staffItems.push({
            title: t("Branch assignments"),
            href: "/platform/tenants/employee-assignments",
            icon: ListChecks,
        });
    }

    if (can?.viewDentists) {
        staffItems.push({
            title: t("Dentists"),
            href: "/platform/tenants/dentists",
            icon: UsersRound,
        });
    }

    if (can?.viewDentistAssignments) {
        staffItems.push({
            title: t("Dentist assignments"),
            href: "/platform/tenants/dentist-assignments",
            icon: ListChecks,
        });
    }

    if (can?.viewDepartments) {
        staffItems.push({
            title: t("Departments"),
            href: "/platform/tenants/departments",
            icon: Building2,
        });
    }

    if (can?.viewClinicServices) {
        clinicalItems.push({
            title: t("Clinic services"),
            href: "/platform/tenants/clinic-services",
            icon: ListChecks,
        });
    }

    const platformFinanceItems: NavItem[] = [];
    if (can?.viewPaymentMethods) {
        platformFinanceItems.push({
            title: t("Payment methods"),
            href: "/platform/payment-methods",
            icon: CreditCard,
            prefetch: false,
        });
    }

    if (can?.viewSubscriptionPlans) {
        subscriptionItems.push({
            title: t("Subscription plans"),
            href: "/platform/subscription-plans",
            icon: Coins,
        });
    }

    if (can?.viewClinicSettings) {
        tenantItems.push({
            title: t("Clinic settings"),
            href: "/platform/tenants/clinic-settings",
            icon: ListChecks,
        });
    }

    if (can?.viewClinicAddresses) {
        tenantItems.push({
            title: t("Clinic addresses"),
            href: "/platform/tenants/clinic-addresses",
            icon: MapPinned,
        });
    }
    if (can?.viewBranchAddresses && branchAddressesUrl) {
        branchItems.push({
            title: t("Branch addresses"),
            href: branchAddressesUrl,
            icon: ListChecks,
        });
    }
    if (can?.viewBranchContacts && branchContactsUrl) {
        branchItems.push({
            title: t("Branch contacts"),
            href: branchContactsUrl,
            icon: ListChecks,
        });
    }
    if (can?.viewBranchWorkingHours && branchWorkingHoursUrl) {
        branchItems.push({
            title: t("Branch working hours"),
            href: branchWorkingHoursUrl,
            icon: CalendarDays,
        });
    }
    if (can?.viewBranchSupportedLocales && branchSupportedLocalesUrl) {
        languageItems.push({
            title: t("Branch languages"),
            href: branchSupportedLocalesUrl,
            icon: Languages,
        });
    }

    if (can?.viewClinicSupportedLocales && clinicSupportedLocalesUrl) {
        languageItems.push({
            title: t("Supported languages"),
            href: clinicSupportedLocalesUrl,
            icon: Languages,
        });
    }

    if (can?.viewBranchSettings && branchSettingsUrl) {
        branchItems.push({
            title: t("Branch settings"),
            href: branchSettingsUrl,
            icon: ListChecks,
        });
    }

    if (can?.viewBranchTranslations && branchTranslationsUrl) {
        languageItems.push({
            title: t("Branch translations"),
            href: branchTranslationsUrl,
            icon: Languages,
        });
    }
    if (can?.viewBranchClosures && branchClosuresUrl) {
        branchItems.push({
            title: t("Branch closures"),
            href: branchClosuresUrl,
            icon: CalendarX,
        });
    }
    if (can?.viewBranchLicenses && branchLicensesUrl) {
        branchItems.push({
            title: t("Branch licenses"),
            href: branchLicensesUrl,
            icon: BadgeCheck,
        });
    }

    if (can?.viewClinicContacts) {
        tenantItems.push({
            title: t("Clinic contacts"),
            href: "/platform/tenants/clinic-contacts",
            icon: ListChecks,
        });
    }

    if (can?.viewClinicLicenses) {
        tenantItems.push({
            title: t("Clinic licenses"),
            href: "/platform/tenants/clinic-licenses",
            icon: BadgeCheck,
        });
    }

    if (can?.viewClinicLegalEntities) {
        tenantItems.push({
            title: t("Clinic legal entities"),
            href: "/platform/tenants/clinic-legal-entities",
            icon: Building2,
        });
    }

    if (can?.manageTutorials) {
        tenantItems.push({
            title: t("Tutorial steps"),
            href: "/platform/tenants/tutorial-steps",
            icon: ListChecks,
        });
    }

    if (can?.viewTutorialProgress) {
        tenantItems.push({
            title: t("Tutorial progress"),
            href: "/platform/tenants/tutorial-progress",
            icon: ListChecks,
        });
    }

    if (can?.viewCountryLocales) {
        masterDataItems.push({
            title: t("Country languages"),
            href: "/platform/master-data/country-languages",
            icon: Languages,
        });
    }

    if (localeManagementUrl) {
        masterDataItems.push({
            title: t("Locales"),
            href: localeManagementUrl,
            icon: Languages,
        });
    }

    if (can?.viewMedicalConditions) {
        clinicalItems.push({
            title: t("Medical conditions"),
            href: "/platform/master-data/medical-conditions",
            icon: ListChecks,
        });
    }

    if (can?.viewToothStatusCodes) {
        clinicalItems.push({
            title: t("Tooth status codes"),
            href: "/platform/master-data/tooth-status-codes",
            icon: ListChecks,
        });
    }

    if (can?.viewDiagnosisCodes) {
        clinicalItems.push({
            title: t("Diagnosis codes"),
            href: "/platform/master-data/diagnosis-codes",
            icon: ListChecks,
        });
    }

    if (can?.viewFindingCodes) {
        clinicalItems.push({
            title: t("Finding codes"),
            href: "/platform/master-data/finding-codes",
            icon: ListChecks,
        });
    }

    if (can?.viewGenders) {
        clinicalItems.push({
            title: t("Genders"),
            href: "/platform/master-data/genders",
            icon: ListChecks,
        });
    }

    if (can?.viewServiceCategories) {
        clinicalItems.push({
            title: t("Service categories"),
            href: "/platform/master-data/service-categories",
            icon: ListChecks,
        });
    }

    if (can?.viewServices) {
        clinicalItems.push({
            title: t("Services"),
            href: "/platform/master-data/services",
            icon: ListChecks,
        });
    }

    if (can?.viewTeeth) {
        clinicalItems.push({
            title: t("Teeth"),
            href: "/platform/master-data/teeth",
            icon: ListChecks,
        });
    }

    if (can?.viewTeeth) {
        clinicalItems.push({
            title: t("Tooth number mapping"),
            href: "/platform/master-data/tooth-number-mappings",
            icon: ArrowRightLeft,
        });
    }

    if (can?.viewToothSurfaces) {
        clinicalItems.push({
            title: t("Tooth surfaces"),
            href: "/platform/master-data/tooth-surfaces",
            icon: ListChecks,
        });
    }

    if (can?.viewToothNumbering) {
        clinicalItems.push({
            title: t("Tooth numbering systems"),
            href: "/platform/master-data/tooth-numbering-systems",
            icon: Hash,
        });
    }

    const clinicGroups = [
        {
            id: "clinic-management",
            label: t("Clinic Management"),
            items: clinicManagementItems,
        },
        { id: "patient-care", label: t("Patient care"), items: careItems },
        {
            id: "clinic-clinical",
            label: t("Clinical"),
            items: [
                ...(examinationsUrl
                    ? [
                          {
                              title: t("Examinations"),
                              href: examinationsUrl,
                              icon: Stethoscope,
                              prefetch: false,
                          },
                      ]
                    : []),
                ...(medicinesUrl ? [{ title: t("Medicines"), href: medicinesUrl, icon: Pill, prefetch: false }] : []),
                ...(ingredientsUrl ? [{ title: t("Ingredients"), href: ingredientsUrl, icon: FlaskConical, prefetch: false }] : []),
                ...(medicineIngredientsUrl ? [{ title: t("Medicine ingredients"), href: medicineIngredientsUrl, icon: FlaskConical, prefetch: false }] : []),
                ...(notificationDeliveriesUrl ? [{ title: t("Notification deliveries"), href: notificationDeliveriesUrl, icon: Bell, prefetch: false }] : []),
                ...(prescriptionsUrl
                    ? [
                          {
                              title: t("Prescriptions"),
                              href: prescriptionsUrl,
                              icon: Pill,
                              prefetch: false,
                          },
                      ]
                    : []),
                ...(dentalFindingsUrl
                    ? [
                          {
                              title: t("Dental findings"),
                              href: dentalFindingsUrl,
                              icon: ClipboardList,
                              prefetch: false,
                          },
                      ]
                    : []),
                ...(diagnosesUrl
                    ? [
                          {
                              title: t("Diagnoses"),
                              href: diagnosesUrl,
                              icon: ClipboardCheck,
                              prefetch: false,
                          },
                      ]
                    : []),
                ...(treatmentPlansUrl
                    ? [
                          {
                              title: t("Treatment plans"),
                              href: treatmentPlansUrl,
                              icon: ListChecks,
                              prefetch: false,
                          },
                      ]
                    : []),
                ...(laboratoryCasesUrl
                    ? [
                          {
                              title: t("Laboratory cases"),
                              href: laboratoryCasesUrl,
                              icon: ClipboardCheck,
                              prefetch: false,
                          },
                      ]
                    : []),
                ...(treatmentSessionsUrl
                    ? [
                          {
                              title: t("Treatment sessions"),
                              href: treatmentSessionsUrl,
                              icon: ListChecks,
                              prefetch: false,
                          },
                      ]
                    : []),
            ],
        },
        { id: "scheduling", label: t("Scheduling"), items: schedulingItems },
        { id: "clinic-finance", label: t("Finance"), items: clinicFinanceItems },
    ];
    const platformGroups = [
        { id: "tenants", label: t("Tenants"), items: tenantItems },
        { id: "branches", label: t("Branches"), items: branchItems },
        { id: "staff", label: t("Staff management"), items: staffItems },
        {
            id: "subscriptions",
            label: t("Subscriptions"),
            items: subscriptionItems,
        },
        { id: "platform-finance", label: t("Finance"), items: platformFinanceItems },
        { id: "languages", label: t("Languages"), items: languageItems },
        { id: "clinical", label: t("Clinical catalog"), items: clinicalItems },
        { id: "master-data", label: t("Master Data"), items: masterDataItems },
        { id: "security", label: t("Security"), items: securityItems },
        {
            id: "user-management",
            label: t("User Management"),
            items: userManagementItems,
        },
        {
            id: "roles-permissions",
            label: t("Roles & Permissions"),
            items: rolesPermissionsItems,
        },
    ].filter((group) => group.items.length);
    const { currentUrl } = useCurrentUrl();
    const activeItem = activePatientItem ?? [...clinicGroups, ...platformGroups]
        .flatMap((group) => group.items)
        .map((item) => ({
            item,
            path: new URL(
                toUrl(item.href),
                "http://localhost",
            ).pathname.replace(/\/$/, ""),
        }))
        .filter(
            ({ path }) =>
                currentUrl === path || currentUrl.startsWith(path + "/"),
        )
        .sort((a, b) => b.path.length - a.path.length)[0]?.item;
    function renderGroup(group: (typeof clinicGroups)[number]) {
        if (!group.items.length) return null;
        const active = group.items.find((item) => item === activeItem);
        return (
            <NavGroup
                key={group.id + ":" + (active ? toUrl(active.href) : "")}
                {...group}
                active={active}
            />
        );
    }
    return (
        <Sidebar
            collapsible="icon"
            variant="inset"
            side={isRtl ? "right" : "left"}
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
                {clinicGroups.map(renderGroup)}
                {platformGroups.length > 0 && (
                    <section aria-label={t("Platform Admin")}>
                        <p className="px-4 pt-2 text-sm font-medium group-data-[collapsible=icon]:hidden">
                            {t("Platform Admin")}
                        </p>
                        {platformGroups.map(renderGroup)}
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
