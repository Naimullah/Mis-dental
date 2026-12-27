// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import LaboratoryCaseItems, { trimDecimal } from "@/pages/clinic/laboratory-cases/items";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children, href }: { children: unknown; href: string }) => <a href={href}>{children as never}</a>,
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

const line = {
    id: 4,
    lab_service_id: 9,
    service_code: "CROWN",
    service_name: "Zirconia crown",
    restorable: true,
    description: "Upper left",
    quantity: "2.0000",
    quoted_unit_cost: "1500.5000",
    currency_code: "AFN",
    total: "3001.00",
};
const page = (data: unknown[], over = {}) => ({ data, current_page: 1, last_page: 1, total: data.length, ...over });
let container: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

function show(over: Record<string, unknown> = {}) {
    const props = {
        branch: { id: 1, name: "Main" },
        case: { id: 3, case_no: "LC-1", status: "ordered", laboratory: "Demo Lab" },
        casesUrl: "/cases",
        base: "/cases/3/items",
        filters: { q: "", show: "current" },
        items: page([line]),
        totals: [{ currency_code: "AFN", total: "3001.00" }],
        services: [{ id: 9, code: "CROWN", name: "Zirconia crown", default_price: "1500.50", currency_code: "AFN" }],
        currencies: [{ code: "AFN", selectable: true }],
        editable: "lines",
        abilities: { create: true, update: true },
        ...over,
    };
    act(() => root.render(<LaboratoryCaseItems {...(props as never as Parameters<typeof LaboratoryCaseItems>[0])} />));
}
const button = (label: string) => [...document.querySelectorAll("button")].find((entry) => entry.textContent === label);

beforeEach(() => {
    container = document.createElement("div");
    document.body.append(container);
    root = createRoot(container);
});
afterEach(() => {
    act(() => root.unmount());
    container.remove();
    lang.messages = {};
    lang.direction = "ltr";
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

describe("laboratory case lines", () => {
    it("trims stored decimals without touching whole numbers", () => {
        expect(["1.0000", "100.5000", "100", 1500.5].map(trimDecimal)).toEqual(["1", "100.5", "100", "1500.5"]);
    });

    it("shows lines, totals and confirms a removal", () => {
        show();
        expect(container.textContent).toContain("1500.5 AFN");
        expect(container.textContent).toContain("Case total: 3001.00 AFN");
        vi.stubGlobal("confirm", () => false);
        act(() => button("Remove line")!.click());
        expect(inertia.router.delete).not.toHaveBeenCalled();
        vi.stubGlobal("confirm", () => true);
        act(() => button("Remove line")!.click());
        expect(inertia.router.delete).toHaveBeenCalledWith("/cases/3/items/4", expect.anything());
    });

    it("offers only the quote after sending, and nothing when closed or not permitted", () => {
        show({ editable: "cost" });
        expect([button("Add line"), button("Remove line")]).toEqual([undefined, undefined]);
        act(() => button("Edit")!.click());
        expect(document.querySelector("[name=quoted_unit_cost]")).not.toBeNull();
        expect(document.querySelector("[name=quantity]")).toBeNull();
        show({ editable: null });
        expect(container.textContent).toContain("The lines of this case can no longer be changed.");
        show({ abilities: { create: false, update: false } });
        expect([button("Add line"), button("Remove line")]).toEqual([undefined, undefined]);
    });

    it("restores only a removed line that still fits the laboratory", () => {
        show({ filters: { q: "", show: "removed" } });
        act(() => button("Restore")!.click());
        expect(inertia.router.post).toHaveBeenCalledWith("/cases/3/items/4/restore", {}, expect.anything());
        show({ filters: { q: "", show: "removed" }, items: page([{ ...line, restorable: false }]) });
        expect(button("Restore")).toBeUndefined();
    });

    it("shows empty states and pages", () => {
        show({ items: page([]), totals: [] });
        expect(container.textContent).toContain("No lines yet.");
        show({ items: page([], {}), totals: [], filters: { q: "x", show: "current" } });
        expect(container.textContent).toContain("No matching lines.");
        show({ items: page([line], { last_page: 2 }) });
        act(() => button("Next")!.click());
        expect(inertia.router.get).toHaveBeenCalledWith("/cases/3/items", { q: "", show: "current", page: 2 }, expect.anything());
    });

    it.each(["fa-AF", "ps-AF"])("renders %s right to left with every label translated", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        show();
        expect(container.querySelector("[dir=rtl]")).not.toBeNull();
        for (const label of ["Add line", "Remove line", "Service", "Quantity", "Unit cost", "Line total", "Current lines"]) {
            expect(lang.messages[label]).toBeTruthy();
            expect(container.textContent).toContain(lang.messages[label]);
        }
    });
});
