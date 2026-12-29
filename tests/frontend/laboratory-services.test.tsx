// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import LaboratoryServices, { formatPrice } from "@/pages/clinic/laboratory-services/index";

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
    laboratory_id: 7,
    code: "CROWN",
    name: "Zirconia crown",
    default_price: "1500.5000",
    currency_code: "AFN",
    is_active: true,
    archived: false,
    ...over,
});

let root: ReturnType<typeof createRoot> | undefined;
const render = (rows = [row()], abilities = { create: true, update: true }, extra: Record<string, unknown> = {}) => {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() =>
        root!.render(
            <LaboratoryServices
                clinic={{ id: 5, name: "Clinic" }}
                filters={{ q: "", status: "all", laboratory: "", currency: "", sort: "name", dir: "asc" }}
                laboratories={[{ id: 7, name: "Smile Lab", selectable: true }]}
                currencies={[{ code: "AFN", minor_units: 2, selectable: true }]}
                services={{ data: rows, current_page: 1, last_page: 1 } as never}
                abilities={abilities}
                {...(extra as object)}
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

describe("laboratory services page", () => {
    it("shows a price with the currency's decimals and never cuts a digit", () => {
        expect(formatPrice("1500.5000", 2)).toBe("1500.50");
        expect(formatPrice("10.0000", 0)).toBe("10");
        expect(formatPrice("10.1250", 2)).toBe("10.125");
        expect(render().textContent).toContain("1500.50 AFN");
        expect(document.body.textContent).toContain("Smile Lab");
    });

    it("shows the empty state", () => {
        expect(render([]).textContent).toContain("No laboratory services yet.");
    });

    it("offers no action to a viewer", () => {
        const labels = buttons(render([row()], { create: false, update: false })).map((b) => b.textContent);
        expect(labels).not.toContain("Deactivate");
        expect(labels).not.toContain("Add service");
    });

    it("offers one named button per allowed action", () => {
        window.confirm = vi.fn(() => true);
        const host = render([row(), row({ id: 2, is_active: false }), row({ id: 3, is_active: false, archived: true })]);
        for (const label of ["Deactivate", "Activate", "Archive", "Restore"]) click(host, label);
        const url = "/clinic/5/laboratory-services";
        expect(inertia.router.patch.mock.calls.map((call) => call[0])).toEqual([`${url}/1/deactivate`, `${url}/2/activate`]);
        expect(inertia.router.delete.mock.calls[0][0]).toBe(`${url}/2`);
        expect(inertia.router.post.mock.calls[0][0]).toBe(`${url}/3/restore`);
    });

    const languages = [{ code: "fa-AF", native_name: "دری", text_direction: "RTL" }];

    it("shows the translated name and offers a field per language", () => {
        const host = render([row({ display_name: "تاج", description: "شرح" })], { create: true, update: true }, { languages, translationAbilities: { view: true, create: true, update: true } });
        expect(host.querySelector("tbody th")!.textContent).toBe("تاجشرح");
        click(host, "Add service");
        const input = document.querySelector<HTMLInputElement>('input[name="display_name_fa-AF"]')!;
        expect(input.dir).toBe("rtl");
        expect(input.closest("fieldset")!.disabled).toBe(false);
    });

    it("says when translations are not allowed", () => {
        click(render(), "Add service");
        expect(document.body.textContent).toContain("You do not have access to service translations.");
    });

    it.each(["fa-AF", "ps-AF"])("is labelled and right to left in %s", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const host = render();
        expect(host.querySelector("[dir=rtl]")).not.toBeNull();
        expect(host.textContent).toContain(lang.messages["Laboratory services"]);
        expect(host.textContent).toContain(lang.messages["Add service"]);
        expect(host.textContent).not.toContain("Deactivate");
    });
});
