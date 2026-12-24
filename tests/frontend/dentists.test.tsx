import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import { DentistCompetenciesForm } from "@/components/dentists/competencies-form";
import { DentistSpecialtiesForm } from "@/components/dentists/specialties-form";
import Assignments from "@/pages/platform/tenants/clinics/dentists/assignments";
import Dentists from "@/pages/platform/tenants/clinics/dentists/index";

const pageErrors = vi.hoisted(() => ({}) as Record<string, string>);

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: "a",
    router: { get: vi.fn(), patch: vi.fn(), put: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: { errors: pageErrors } }),
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: "rtl", t: (message: string) => message }),
}));

const page = {
    current_page: 1,
    last_page: 1,
    prev_page_url: null,
    next_page_url: null,
};
const dentist = {
    id: 1,
    clinic_id: 50,
    employee_id: 2,
    professional_registration_no: "A-100",
    license_country_code: "AF",
    license_type_id: 3,
    license_valid_until: "2020-01-01",
    professional_status: "active" as const,
    employee_no: "E-1",
    first_name: "Zahra",
    last_name: "Ahmadi",
    clinic_name: "Clinic",
    license_type_name: "Dentist license",
    is_expired: true,
};

describe("dentists", () => {
    const props = {
        clinic: { id: 50, name: "Clinic" },
        dentistsUrl: "/platform/tenants/clinics/50/dentists",
        filters: {
            q: null,
            status: null,
            license: null,
            country: null,
            sort: "name",
            direction: "asc",
        },
        dentists: { ...page, data: [dentist] },
        employees: [],
        countries: [{ iso2: "AF", english_name: "Afghanistan" }],
        licenseTypes: [],
        canManage: true,
        canViewAssignments: true,
    };

    it("shows an expired license and links assignments in RTL", () => {
        const html = renderToStaticMarkup(<Dentists {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain("Expired");
        expect(html).toContain(">Add dentist<");
        expect(html).toContain(
            'href="/platform/tenants/clinics/50/dentists/1/assignments"',
        );
    });

    it("is read only across all clinics", () => {
        const html = renderToStaticMarkup(
            <Dentists {...props} clinic={null} canManage={false} />,
        );
        expect(html).toContain("Open a clinic to add or change dentists");
        expect(html).not.toContain(">Add dentist<");
    });

    it("shows an access-denied state for hidden competencies", () => {
        const html = renderToStaticMarkup(
            <Dentists {...props} canViewCompetencies={false} />,
        );
        expect(html).toContain(
            "You do not have permission to view service competencies.",
        );
    });
});

describe("dentist assignments", () => {
    const row = {
        id: 4,
        clinic_id: 50,
        dentist_id: 1,
        starts_on: "2030-01-01",
        ends_on: null,
        status: "active" as const,
        first_name: "Zahra",
        last_name: "Ahmadi",
        professional_registration_no: "A-100",
        clinic_name: "Clinic",
        branch_name: "Central",
    };
    const render = (status: "active" | "ended") =>
        renderToStaticMarkup(
            <Assignments
                clinic={{ id: 50, name: "Clinic" }}
                dentist={{
                    id: 1,
                    professional_registration_no: "A-100",
                    first_name: "Zahra",
                    last_name: "Ahmadi",
                }}
                assignmentsUrl="/assignments"
                filters={{
                    q: null,
                    status: null,
                    branch: null,
                    sort: "starts_on",
                    direction: "desc",
                }}
                assignments={{ ...page, data: [{ ...row, status }] }}
                branches={[{ id: 2, name: "Central", closed: false }]}
                canManage
            />,
        );

    it("offers actions on active assignments only", () => {
        expect(render("active")).toContain(">End assignment<");
        expect(render("ended")).not.toContain(">End assignment<");
    });

    // Changing an end date is not a form submission, so its refusal is only a page error.
    it("shows an overlap refused while changing an end date", () => {
        pageErrors.starts_on = "Already assigned in that period";
        expect(render("active")).toContain("Already assigned in that period");
        delete pageErrors.starts_on;
    });
});

describe("dentist specialties", () => {
    const options = [
        { id: 1, name: "Orthodontics", is_active: true },
        { id: 2, name: "Endodontics", is_active: true },
        { id: 3, name: "Retired", is_active: false },
    ];
    const render = (selected: number[], canManage: boolean) =>
        renderToStaticMarkup(
            <DentistSpecialtiesForm
                url="/x"
                options={options}
                selected={selected}
                canManage={canManage}
            />,
        );

    it("offers active specialties, keeps a held inactive one and checks the current ones", () => {
        const html = render([1, 3], true);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain("Retired");
        expect(html.match(/type="checkbox"/g)).toHaveLength(3);
        expect(html.match(/checked=""/g)).toHaveLength(2);
        expect(html).toContain("Save specialties");
        expect(render([1], true)).not.toContain("Retired");
    });

    it("is disabled with a note for a viewer and shows an empty state", () => {
        const html = render([], false);
        expect(html).toContain('<fieldset disabled=""');
        expect(html).toContain("cannot change them");
        expect(html).not.toContain("Save specialties");
        expect(
            renderToStaticMarkup(
                <DentistSpecialtiesForm
                    url="/x"
                    options={[]}
                    selected={[]}
                    canManage={true}
                />,
            ),
        ).toContain("No specialties found.");
    });
});

describe("dentist service competencies", () => {
    const options = [
        { id: 1, code: "EXAM", display_name: "Examination", is_active: true },
        { id: 2, code: "FILL", display_name: "Filling", is_active: true },
        { id: 3, code: "OLD", display_name: "Retired", is_active: false },
    ];
    const render = (selected: number[], canManage: boolean) =>
        renderToStaticMarkup(
            <DentistCompetenciesForm
                url="/x"
                options={options}
                selected={selected}
                canManage={canManage}
            />,
        );

    it("offers active services, keeps a held inactive one and has a search box", () => {
        const html = render([1, 3], true);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain('type="search"');
        expect(html.match(/type="checkbox"/g)).toHaveLength(3);
        expect(html.match(/checked=""/g)).toHaveLength(2);
        expect(html).toContain("Save competencies");
        expect(render([1], true)).not.toContain("Retired");
    });

    it("is disabled with a note for a viewer and shows an empty state", () => {
        const html = render([], false);
        expect(html).toContain('<fieldset disabled=""');
        expect(html).toContain("cannot change them");
        expect(html).not.toContain("Save competencies");
        expect(
            renderToStaticMarkup(
                <DentistCompetenciesForm
                    url="/x"
                    options={[]}
                    selected={[]}
                    canManage={true}
                />,
            ),
        ).toContain("No services found.");
    });
});
