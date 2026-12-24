import { renderToStaticMarkup as render } from "react-dom/server";
import { expect, it, vi } from "vitest";
import History from "@/components/patients/medical-history";
import Templates from "@/pages/clinic/consent-templates/index";
import Consents from "@/pages/portal/patient-consents/index";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: () => null,
    router: {},
    useForm: (data: unknown) => ({ data, errors: {} }),
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ t: (key: string) => key, locale: "fa-AF", direction: "rtl" }),
}));
const empty = {
    data: [],
    current_page: 1,
    last_page: 1,
    from: null,
    to: null,
    total: 0,
    per_page: 10,
    prev_page_url: null,
    next_page_url: null,
};

it("shows only eligible conditions and respects read-only clinical records", () => {
    const history = {
        rows: [],
        options: [
            { id: 1, name: "Available", active: true },
            { id: 2, name: "Disabled", active: false },
        ],
        canCreate: true,
        canUpdate: true,
    };
    const html = render(<History history={history} path="/patients/1" mutable />);
    expect(html).toContain("Available");
    expect(html).not.toContain("Disabled");
    expect(render(<History history={history} path="/patients/1" mutable={false} />)).not.toContain(
        "<form",
    );
});

it("shows the RTL consent template catalog with role-specific controls", () => {
    const props = { templates: empty, filters: {}, base: "/templates", protectedCodes: [] };
    const abilities = { create: false, update: false, delete: false, restore: false };
    const html = render(<Templates {...props} abilities={abilities} />);
    expect(html).toContain('dir="rtl"');
    expect(html).not.toContain("Add consent template");
    expect(render(<Templates {...props} abilities={{ ...abilities, create: true }} />)).toContain(
        "Add consent template",
    );
});

it("does not offer a consent draft without an active version", () => {
    const html = render(
        <Consents
            consents={empty}
            filters={{}}
            versions={[]}
            base="/consents"
            abilities={{ create: true, update: false, void: false }}
        />,
    );
    expect(html).toContain("No active consent versions are available.");
    expect(html).not.toContain("New consent draft");
    expect(html).toContain('dir="rtl"');
});
