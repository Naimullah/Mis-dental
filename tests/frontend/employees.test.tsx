import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";
import Assignments from "@/pages/platform/tenants/clinics/employees/assignments";
import Employees from "@/pages/platform/tenants/clinics/employees/index";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: "a",
    router: { get: vi.fn(), patch: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false }),
    usePage: () => ({ props: { errors: {} } }),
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
const employee = {
    id: 1,
    clinic_id: 50,
    employee_no: "E-1",
    user_id: null,
    department_id: 1,
    position_id: 1,
    first_name: "Zahra",
    last_name: "Ahmadi",
    hire_date: "2030-01-01",
    employment_type: "permanent" as const,
    status: "active" as const,
    clinic_name: "Clinic",
    department_name: "Surgery",
    position_title: "Surgeon",
};

describe("employees", () => {
    const props = {
        clinic: { id: 50, name: "Clinic" },
        employeesUrl: "/platform/tenants/clinics/50/employees",
        filters: {
            q: null,
            status: null,
            type: null,
            department: null,
            sort: "employee_no",
            direction: "asc",
        },
        employees: { ...page, data: [employee] },
        departments: [{ id: 1, name: "Surgery", is_active: true }],
        positions: [
            { id: 1, department_id: 1, title: "Surgeon", is_active: true },
        ],
        users: [],
        canManage: true,
        canViewAssignments: true,
    };

    it("lists, links assignments and offers the form in RTL", () => {
        const html = renderToStaticMarkup(<Employees {...props} />);
        expect(html).toContain('dir="rtl"');
        expect(html).toContain(">Add employee<");
        expect(html).toContain(
            'href="/platform/tenants/clinics/50/employees/1/assignments"',
        );
    });

    it("is read only across all clinics", () => {
        const html = renderToStaticMarkup(
            <Employees {...props} clinic={null} canManage={false} />,
        );
        expect(html).toContain("Open a clinic to add or change employees");
        expect(html).not.toContain(">Add employee<");
    });
});

describe("employee assignments", () => {
    const row = {
        id: 3,
        clinic_id: 50,
        employee_id: 1,
        branch_id: 2,
        position_id: 1,
        starts_on: "2030-01-01",
        ends_on: null,
        is_primary: true,
        status: "active" as const,
        employee_no: "E-1",
        first_name: "Zahra",
        last_name: "Ahmadi",
        clinic_name: "Clinic",
        branch_name: "Central",
        position_title: "Surgeon",
    };
    const props = {
        clinic: { id: 50, name: "Clinic" },
        employee: {
            id: 1,
            employee_no: "E-1",
            first_name: "Zahra",
            last_name: "Ahmadi",
            status: "active",
        },
        assignmentsUrl: "/assignments",
        filters: {
            q: null,
            status: null,
            branch: null,
            sort: "starts_on",
            direction: "desc",
        },
        assignments: { ...page, data: [row] },
        branches: [{ id: 2, name: "Central", closed: false }],
        positions: [{ id: 1, title: "Surgeon", is_active: true }],
        canManage: true,
    };

    it("lets a manager end or cancel an active assignment only", () => {
        const manager = renderToStaticMarkup(<Assignments {...props} />);
        expect(manager).toContain(">End assignment<");
        expect(manager).toContain(">Cancel assignment<");
        const history = renderToStaticMarkup(
            <Assignments
                {...props}
                assignments={{
                    ...page,
                    data: [{ ...row, status: "ended" as const }],
                }}
            />,
        );
        expect(history).not.toContain(">End assignment<");
    });
});

describe("employee assignment states", () => {
    const base = {
        clinic: { id: 50, name: "Clinic" },
        employee: null,
        assignmentsUrl: "/assignments",
        filters: {
            q: null,
            status: null,
            branch: null,
            sort: "starts_on",
            direction: "desc",
        },
        branches: [],
        positions: [],
        today: "2030-01-01",
    };
    const row = (starts_on: string) => ({
        id: 1,
        clinic_id: 50,
        employee_id: 1,
        branch_id: 2,
        position_id: 1,
        starts_on,
        ends_on: null,
        is_primary: false,
        status: "active" as const,
        employee_no: "E-1",
        first_name: "Zahra",
        last_name: "Ahmadi",
        clinic_name: "Clinic",
        branch_name: "Central",
        position_title: "Surgeon",
    });

    it("shows Planned before the start date and a note to view-only users", () => {
        const later = renderToStaticMarkup(
            <Assignments
                {...base}
                canManage={false}
                assignments={{ ...page, data: [row("2030-02-01")] }}
            />,
        );
        expect(later).toContain(">Planned<");
        expect(later).toContain("cannot change them");
        const started = renderToStaticMarkup(
            <Assignments
                {...base}
                canManage={true}
                assignments={{ ...page, data: [row("2030-01-01")] }}
            />,
        );
        expect(started).not.toContain(">Planned<");
        expect(started).not.toContain("cannot change them");
    });
});
