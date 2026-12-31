import type { ReactNode } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import { AppSidebar } from "@/components/app-sidebar";
import { SidebarProvider } from "@/components/ui/sidebar";
import { TooltipProvider } from "@/components/ui/tooltip";

const page = vi.hoisted(() => ({
    url: "/platform/security/roles",
    props: {
        can: {} as Record<string, boolean>,
        localeManagementUrl: null as string | null,
    },
}));

vi.mock("@inertiajs/react", () => ({
    // A plain link; drops Inertia-only props such as prefetch.
    Link: ({
        children,
        href,
        "aria-current": current,
    }: {
        children?: ReactNode;
        href?: unknown;
        "aria-current"?: "page";
    }) => (
        <a href={typeof href === "string" ? href : "#"} aria-current={current}>
            {children}
        </a>
    ),
    usePage: () => page,
}));

vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ t: (message: string) => message, isRtl: false }),
}));

vi.mock("@/components/nav-user", () => ({ NavUser: () => null }));
vi.mock("@/components/nav-footer", () => ({ NavFooter: () => null }));
vi.mock("@/components/locale-switcher", () => ({ LocaleSwitcher: () => null }));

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

describe("Platform Admin sidebar", () => {
    it("shows platform payment methods in Finance only with view access", () => {
        const html = render({ viewPaymentMethods: true });
        expect(html).toContain("Finance");
        expect(html).toContain('href="/platform/payment-methods"');
        expect(html).not.toContain("Master Data");
        expect(render({})).not.toContain("Finance");
        expect(render({ manageMasterData: true })).not.toContain("/platform/payment-methods");
    });

    it("separates staff and clinical links and hides empty sections", () => {
        const html = render({ viewEmployees: true, viewTeeth: true });
        expect(html).toContain("Staff management");
        expect(html).toContain("Clinical catalog");
        expect(html).not.toContain("Subscriptions");
        expect(html).not.toContain("Scheduling");
    });

    it("shows the Dentist screen only when dentist viewing is allowed", () => {
        expect(render({ viewDentists: true })).toContain(
            'href="/platform/tenants/dentists"',
        );
        expect(render({ manageDentistServiceCompetencies: true })).not.toContain(
            'href="/platform/tenants/dentists"',
        );
    });

    it("renders Master Data and User Management as collapsible groups", () => {
        const screen = render({
            manageMasterData: true,
            viewPermissionCatalog: true,
            manageRoles: true,
            managePlatformUsers: true,
            viewClinicUsers: true,
            manageUserRoles: true,
            manageRolePermissions: true,
        });

        expect(screen).toContain("Master Data");
        expect(screen).toContain("User Management");
        expect(screen).toContain("Roles &amp; Permissions");
        const toggles = groupToggles(screen);
        expect(toggles.length).toBeGreaterThanOrEqual(3);
        for (const toggle of toggles) {
            expect(toggle).toContain('aria-expanded="true"');
        }
        expect(screen).toContain("Countries");
        expect(screen).toContain("Roles");
        expect(screen).toContain("Administrator Baseline");
    });

    it("shows only the items the user may open", () => {
        const screen = render({ viewPermissionCatalog: true });

        expect(screen).toContain("Permissions");
        expect(screen).not.toContain("Master Data");
        expect(screen).not.toContain(">Roles<");
        expect(screen).not.toContain("Audit logs");
        expect(groupToggles(screen)).toHaveLength(1);
    });

    it("shows no Platform Admin section without access", () => {
        const screen = render({});

        expect(screen).not.toContain("Platform Admin");
        expect(groupToggles(screen)).toHaveLength(0);
    });

    it("shows the Teeth link only with catalog access", () => {
        expect(render({ viewTeeth: true })).toContain(
            'href="/platform/master-data/teeth"',
        );
        expect(render({ manageMasterData: true })).not.toContain(
            'href="/platform/master-data/teeth"',
        );
    });
    it("requires the area view grant independently of master-data access", () => {
        const href = 'href="/platform/master-data/administrative-areas"';
        expect(render({ manageMasterData: true })).not.toContain(href);
        expect(render({ viewAdministrativeAreas: true })).toContain(href);
    });
    it("requires the identity document type view grant independently of master-data access", () => {
        const href = 'href="/platform/master-data/identity-document-types"';
        expect(render({ manageMasterData: true })).not.toContain(href);
        expect(render({ viewIdentityDocumentTypes: true })).toContain(href);
    });
    it("requires the public holiday view grant independently of master-data access", () => {
        const href = 'href="/platform/master-data/public-holidays"';
        expect(render({ manageMasterData: true })).not.toContain(href);
        expect(render({ viewPublicHolidays: true })).toContain(href);
    });
    it("requires the specialty view grant", () => {
        const href = 'href="/platform/master-data/specialties"';
        expect(render({ manageMasterData: true })).not.toContain(href);
        expect(render({ viewSpecialties: true })).toContain(href);
    });
    it("links shared P01 screens only with master-data access", () => {
        const links = [
            "countries",
            "currencies",
            "license-types",
            "tax-codes",
        ].map((name) => `href="/platform/master-data/${name}"`);
        page.props.localeManagementUrl = "/platform/master-data/locales";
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

describe("Clinic sidebar", () => {
    const asClinicUser = (
        can: Record<string, boolean>,
        clinicContext: unknown = { clinic_id: 1, branch_id: 2 },
    ) => {
        const props = page.props as Record<string, unknown>;
        props.auth = { user: { scope: "clinic" } };
        props.clinicContext = clinicContext;
        const screen = render(can);
        delete props.auth;
        delete props.clinicContext;

        return screen;
    };

    it("links goods receipts only for the authorized navigation branch", () => {
        expect(asClinicUser({})).not.toContain("/goods-receipts");
        const html = asClinicUser({}, { clinic_id: 50, branch_id: 2, goodsReceipts: true });
        expect(html).toContain('href="/clinics/50/branches/2/goods-receipts"');
    });

    it("links clinic viewers to live exchange rates using the current clinic", () => {
        expect(asClinicUser({})).not.toContain("/exchange-rates");
        const html = asClinicUser({}, { clinic_id: 50, branch_id: 2, exchangeRates: true });
        expect(html).toContain('href="/clinic/50/exchange-rates"');
        expect(html).not.toContain("/platform/master-data/exchange-rates");
    });

    it("uses each authorized finance URL and highlights the current catalog", () => {
        const props = page.props as Record<string, unknown>;
        const original = page.url;
        const accounts = "/clinics/1/branches/3/financial-accounts";
        const methods = "/clinics/1/branches/4/payment-methods";
        try {
            expect(asClinicUser({})).not.toContain("Finance");
            props.paymentMethodsUrl = methods;
            page.url = methods + "?page=2";
            const catalog = asClinicUser({});
            expect(catalog).toContain("Finance");
            expect(catalog).toContain(`href="${methods}" aria-current="page"`);
            expect(catalog).not.toContain("Financial accounts");
            expect(catalog).not.toContain("/platform/payment-methods");
            props.financialAccountsUrl = accounts;
            const both = asClinicUser({ financialAccountsView: true });
            expect(both).toContain(`href="${accounts}"`);
            expect(both).toContain(`href="${methods}"`);
            expect(both).not.toContain("/branches/2/financial-accounts");
        } finally {
            delete props.paymentMethodsUrl;
            delete props.financialAccountsUrl;
            page.url = original;
        }
    });

    it("does not render clinic links when the shared context has no valid IDs", () => {
        const html = asClinicUser(
            {
                clinicUsersView: true,
                documentNumberingPoliciesView: true,
            },
            { id: 1 },
        );

        expect(html).not.toContain("/undefined/");
        expect(html).not.toContain("Clinic users");
        expect(html).not.toContain("Document numbering");
    });

    it("shows branch address and contact links only when their scoped access is available", () => {
        const props = page.props as Record<string, unknown>;
        const addresses = "/clinic/1/branches/2/addresses";
        const contacts = "/platform/tenants/clinics/1/branches/2/contacts";
        props.branchAddressesUrl = addresses;
        props.branchContactsUrl = contacts;

        try {
            const allowed = asClinicUser({
                viewBranchAddressesScoped: true,
                viewBranchContacts: true,
            });
            expect(allowed).toContain(`href="${addresses}"`);
            expect(allowed).toContain(`href="${contacts}"`);

            const denied = asClinicUser({});
            expect(denied).not.toContain(`href="${addresses}"`);
            expect(denied).not.toContain(`href="${contacts}"`);
        } finally {
            delete props.branchAddressesUrl;
            delete props.branchContactsUrl;
        }
    });

    it("uses only the branch URL authorized for appointment holds", () => {
        const props = page.props as Record<string, unknown>;
        const href = "/clinics/1/branches/7/appointment-holds";
        expect(asClinicUser({ appointmentsView: true })).not.toContain("Appointment holds");
        try {
            props.appointmentHoldsUrl = href;
            const html = asClinicUser({});
            expect(html).toContain("Appointment holds");
            expect(html).toContain(`href="${href}"`);
            expect(html).not.toContain("/branches/2/appointment-holds");
        } finally {
            delete props.appointmentHoldsUrl;
        }
    });

    it("keeps Rooms active in the translation editor and filters scheduling links", () => {
        const original = page.url;
        try {
            page.url = "/clinics/1/branches/2/rooms/7/edit?tab=names";
            const html = asClinicUser({
                clinicRoomsView: true,
                appointmentsView: true,
            });
            expect(html).toContain("Scheduling");
            expect(html).toContain(
                'href="/clinics/1/branches/2/rooms" aria-current="page"',
            );
            expect(html).toContain('href="/clinics/1/branches/2/appointments"');
            expect(html).not.toContain("Dentist schedules");
            expect(html).not.toContain("Appointment history");
            expect(asClinicUser({})).not.toContain("Scheduling");
        } finally {
            page.url = original;
        }
    });

    it("shows authorized patient shortcuts and highlights only the selected section", () => {
        const props = page.props as Record<string, unknown>;
        const base = "/clinics/1/branches/2/patients/5";
        const previous = page.url;
        try {
            page.url = base + "?section=documents";
            props.patientNavigation = {
                active: "documents",
                links: {
                    documents: { title: "Identity documents", url: page.url },
                    addresses: { title: "Address history", url: base + "?section=addresses" },
                    reviews: { title: "Duplicate reviews", url: "/patient-registry?section=reviews" },
                },
            };
            const html = asClinicUser({ clinicPatientsView: true });
            expect(html).toContain("Address history");
            expect(html).toContain("Duplicate reviews");
            expect(html).toContain('href="' + page.url + '" aria-current="page"');
            expect(html).not.toContain('section=addresses" aria-current="page"');
            expect(html).not.toContain("Medications");
            expect(asClinicUser({})).not.toContain("Identity documents");
            expect(render({ clinicPatientsView: true })).not.toContain("Identity documents");
        } finally {
            page.url = previous;
            delete props.patientNavigation;
        }
    });

    it("lists Patients and Genders only for clinic users who may open them", () => {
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

    it("links to branch memberships only when membership viewing is allowed", () => {
        const allowed = asClinicUser({ clinicMembershipsView: true });
        const denied = asClinicUser({});

        expect(allowed).toContain(
            'href="/clinic/1/branches/2/memberships"',
        );
        expect(allowed).toContain("Memberships and roles");
        expect(denied).not.toContain(
            'href="/clinic/1/branches/2/memberships"',
        );
    });

    it("lists Dental findings under Clinical only when the server offers the link", () => {
        const props = page.props as Record<string, unknown>;
        props.dentalFindingsUrl = "/clinics/1/branches/2/dental-findings";
        const offered = asClinicUser({});
        delete props.dentalFindingsUrl;
        const withheld = asClinicUser({});

        expect(offered).toContain(
            'href="/clinics/1/branches/2/dental-findings"',
        );
        expect(offered).toContain("Dental findings");
        expect(withheld).not.toContain("dental-findings");
    });

    it("lists Diagnoses under Clinical only when the server offers the link", () => {
        const props = page.props as Record<string, unknown>;
        props.diagnosesUrl = "/clinics/1/branches/2/diagnoses";
        const offered = asClinicUser({});
        delete props.diagnosesUrl;
        const withheld = asClinicUser({});

        expect(offered).toContain('href="/clinics/1/branches/2/diagnoses"');
        expect(offered).toContain("Diagnoses");
        expect(withheld).not.toContain('/diagnoses"');
    });

    it("lists Treatment plans under Clinical only when the server offers the link", () => {
        const props = page.props as Record<string, unknown>;
        props.treatmentPlansUrl = "/clinics/1/branches/2/treatment-plans";
        const offered = asClinicUser({});
        delete props.treatmentPlansUrl;
        const withheld = asClinicUser({});

        expect(offered).toContain(
            'href="/clinics/1/branches/2/treatment-plans"',
        );
        expect(offered).toContain("Treatment plans");
        expect(withheld).not.toContain('/treatment-plans"');
    });

    it("lists Treatment sessions under Clinical only when the server offers the link", () => {
        const props = page.props as Record<string, unknown>;
        props.treatmentSessionsUrl = "/clinics/1/branches/2/treatment-sessions";
        const offered = asClinicUser({});
        delete props.treatmentSessionsUrl;
        const withheld = asClinicUser({});

        expect(offered).toContain(
            'href="/clinics/1/branches/2/treatment-sessions"',
        );
        expect(offered).toContain("Treatment sessions");
        expect(withheld).not.toContain('/treatment-sessions"');
    });
});
