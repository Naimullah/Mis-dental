// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import DentalLaboratories from "@/pages/clinic/dental-laboratories/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), patch: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: inertia.router,
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        transform: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
    }),
}));
const lang = vi.hoisted(() => ({
    messages: {} as Record<string, string>,
    direction: "ltr",
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        direction: lang.direction,
        t: (key: string) => lang.messages[key] ?? key,
    }),
}));

const row = (over = {}) => ({
    id: 1,
    code: "DEMO",
    name: "Smile Lab",
    supplier_id: 7,
    country_code: "AF",
    contact_name: "Contact",
    address_text: "Street 1",
    notes: null,
    phone_e164: "+93700000000",
    email: "lab@example.test",
    status: "active" as const,
    archived: false,
    ...over,
});

let root: ReturnType<typeof createRoot> | undefined;
const render = (rows = [row()], abilities = { create: true, update: true }) => {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() =>
        root!.render(
            <DentalLaboratories
                clinic={{ id: 5, name: "Clinic" }}
                filters={{ q: "", status: "all", country: "", supplier: "", sort: "name", dir: "asc" }}
                countries={[{ iso2: "AF", english_name: "Afghanistan" }]}
                suppliers={[{ id: 7, name: "Supplies Co", selectable: true }]}
                laboratories={{ data: rows, current_page: 1, last_page: 1 } as never}
                abilities={abilities}
            />,
        ),
    );
    return host;
};
const buttons = (host: HTMLElement) => [...host.querySelectorAll("button")];
const click = (host: HTMLElement, label: string) =>
    act(() => buttons(host).find((b) => b.textContent === label)!.click());

afterEach(() => {
    act(() => root?.unmount());
    document.body.innerHTML = "";
    lang.messages = {};
    lang.direction = "ltr";
    vi.clearAllMocks();
});

describe("dental laboratories page", () => {
    it("names the supplier and shows the empty state", () => {
        expect(render().textContent).toContain("Supplies Co");
        act(() => root?.unmount());
        expect(render([]).textContent).toContain("No laboratories yet.");
    });

    it("hides contact details and actions from a viewer", () => {
        const host = render([row({ phone_e164: undefined, email: undefined })], { create: false, update: false });
        expect(host.textContent).not.toContain("Email");
        expect(buttons(host).map((b) => b.textContent)).not.toContain("Deactivate");
        expect(buttons(host).map((b) => b.textContent)).not.toContain("Add laboratory");
    });

    it("offers one named button per allowed action", () => {
        window.confirm = vi.fn(() => true);
        const host = render([row(), row({ id: 2, status: "inactive" }), row({ id: 3, status: "inactive", archived: true })]);
        for (const label of ["Deactivate", "Activate", "Archive", "Restore"]) click(host, label);
        const url = "/clinic/5/dental-laboratories";
        expect(inertia.router.patch.mock.calls.map((call) => call[0])).toEqual([`${url}/1/deactivate`, `${url}/2/activate`]);
        expect(inertia.router.delete.mock.calls[0][0]).toBe(`${url}/2`);
        expect(inertia.router.post.mock.calls[0][0]).toBe(`${url}/3/restore`);
    });

    it.each(["fa-AF", "ps-AF"])("is labelled and right to left in %s", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const host = render();
        expect(host.querySelector("[dir=rtl]")).not.toBeNull();
        expect(host.textContent).toContain(lang.messages["Dental laboratories"]);
        expect(host.textContent).toContain(lang.messages["Add laboratory"]);
        expect(host.textContent).not.toContain("Deactivate");
    });
});
