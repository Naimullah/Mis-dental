// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import LaboratoryInvoiceItems, { decimalText } from "@/pages/clinic/laboratory-invoices/items";

const inertia = vi.hoisted(() => ({ router: { get: vi.fn(), delete: vi.fn() }, errors: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
    router: inertia.router,
    useForm: (data: Record<string, string>) => ({ data, errors: inertia.errors, processing: false, setData: vi.fn(), post: vi.fn(), put: vi.fn() }),
}));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "ltr" }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const line = { id: 4, case_id: 7, case_no: "LC-7", work_type: "Crown", branch: "Main", billed_elsewhere: true, description: "Zirconia", quantity: "2.0000", unit_cost: "150.0000", line_total: "300.0000" };
const invoice = { id: 3, invoice_no: "INV-1", laboratory: "Demo Lab", status: "draft", currency_code: "AFN", total_amount: "400.0000", lines_total: "300.00", minor_units: 2 };
const page = (data: unknown[]) => ({ data, current_page: 1, last_page: 1 });
let container: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

function show(over: Record<string, unknown> = {}) {
    const props = {
        clinic: { id: 1, name: "Clinic" },
        invoice,
        filters: { q: "" },
        items: page([line]),
        cases: [{ id: 7, case_no: "LC-7", work_type: "Crown", branch: "Main", billed_elsewhere: false }],
        abilities: { create: true, update: true },
        ...over,
    };
    act(() => root.render(<LaboratoryInvoiceItems {...(props as never as Parameters<typeof LaboratoryInvoiceItems>[0])} />));
}
const button = (label: string) => [...document.querySelectorAll("button")].find((entry) => entry.textContent === label);

beforeEach(() => {
    container = document.createElement("div");
    document.body.append(container);
    root = createRoot(container);
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
    vi.clearAllMocks();
});
afterEach(() => {
    act(() => root.unmount());
    container.remove();
    document.body.innerHTML = "";
});

describe("laboratory invoice lines page", () => {
    it("shows the lines, both sums and why the bill cannot be approved", () => {
        expect(decimalText("1.0000")).toBe("1");
        expect(decimalText("5.0000", 2)).toBe("5.00");
        show();
        for (const text of ["LC-7", "400.00 AFN", "300.00 AFN", "150.00 AFN", "Also on another invoice", "only when the lines add up"]) {
            expect(container.textContent).toContain(text);
        }
        show({ invoice: { ...invoice, lines_total: "400.00" } });
        expect(container.textContent).not.toContain("only when the lines add up");
    });

    it("hides changes without permission and confirms a removal", () => {
        show({ abilities: { create: false, update: false }, invoice: { ...invoice, status: "approved" } });
        for (const label of ["Add line", "Edit", "Remove line"]) expect(button(label)).toBeUndefined();
        expect(container.textContent).toContain("Lines can change only while the invoice is a draft.");
        window.confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
        show();
        act(() => button("Remove line")?.click());
        expect(inertia.router.delete).not.toHaveBeenCalled();
        act(() => button("Remove line")?.click());
        expect(inertia.router.delete).toHaveBeenCalledWith("/clinic/1/laboratory-invoices/3/items/4", expect.anything());
    });

    it("shows empty and refused states in the form", () => {
        show({ items: page([]) });
        expect(container.textContent).toContain("No lines yet.");
        show({ items: page([]), filters: { q: "x" } });
        expect(container.textContent).toContain("No matching lines.");
        inertia.errors = { case_id: "Choose a case that was sent to this invoice's laboratory." };
        show({ cases: [] });
        act(() => button("Add line")?.click());
        expect(document.body.textContent).toContain("No case has been sent to this laboratory.");
        expect(document.body.textContent).toContain("Choose a case that was sent");
    });

    it.each(["fa-AF", "ps-AF"])("renders right to left with %s labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        show();
        expect(container.querySelector("[dir=rtl]")).not.toBeNull();
        for (const key of ["Invoice lines", "Add line", "Case number", "Sum of lines", "Unit cost", "Also on another invoice"]) {
            expect(lang.messages[key], key).toBeTruthy();
            expect(container.textContent).toContain(lang.messages[key]);
        }
    });
});
