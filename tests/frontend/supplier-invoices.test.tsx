// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import SupplierInvoices, { amountText } from "@/pages/clinic/supplier-invoices/index";

const inertia = vi.hoisted(() => ({ router: { get: vi.fn(), patch: vi.fn() }, errors: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
    router: inertia.router,
    useForm: (data: Record<string, string>) => ({ data, errors: inertia.errors, processing: false, setData: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn() }),
}));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "ltr" }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const currencies = [{ code: "AFN", minor_units: 2, selectable: true }, { code: "JPY", minor_units: 0, selectable: true }];
const invoice = { id: 1, supplier_id: 2, supplier: "Demo Supplier", supplier_invoice_no: "INV-1", invoice_date: "2026-01-15", currency_code: "AFN", total_amount: "1500.0000", status: "draft" };
const page = (data: unknown[]) => ({ data, current_page: 1, last_page: 1 });
let container: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

function show(over: Record<string, unknown> = {}) {
    const props = {
        clinic: { id: 1, name: "Clinic" },
        filters: { q: "", supplier: "", status: "all", currency: "", from: "", to: "", sort: "invoice_date", dir: "desc" },
        today: "2026-01-20",
        suppliers: [{ id: 2, name: "Demo Supplier", selectable: true }],
        currencies,
        invoices: page([invoice]),
        abilities: { create: true, update: true, approve: true, void: true },
        ...over,
    };
    act(() => root.render(<SupplierInvoices {...(props as never as Parameters<typeof SupplierInvoices>[0])} />));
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

describe("supplier invoices page", () => {
    it("shows amounts with the currency's decimals", () => {
        expect(amountText("1500.0000", "AFN", currencies)).toBe("1500.00");
        expect(amountText("1500.0000", "JPY", currencies)).toBe("1500");
        expect(amountText("10.1250", "AFN", currencies)).toBe("10.125");
        show();
        expect(container.textContent).toContain("1500.00 AFN");
    });

    it("offers only the buttons the state and permissions allow", () => {
        show({ invoices: page([{ ...invoice, status: "approved" }]) });
        expect(button("Edit")).toBeUndefined();
        expect(button("Approve")).toBeUndefined();
        expect(button("Void invoice")).toBeDefined();
        show({ invoices: page([{ ...invoice, status: "void" }]) });
        expect(button("Void invoice")).toBeUndefined();
        show({ abilities: { create: false, update: false, approve: false, void: false } });
        expect(button("Add invoice")).toBeUndefined();
        expect(container.textContent).not.toContain("Actions");
    });

    it("approves only after confirmation and asks a reason to void", () => {
        window.confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
        show();
        act(() => button("Approve")?.click());
        expect(inertia.router.patch).not.toHaveBeenCalled();
        act(() => button("Approve")?.click());
        expect(inertia.router.patch).toHaveBeenCalledWith("/clinic/1/supplier-invoices/1/approve", {}, expect.anything());
        act(() => button("Void invoice")?.click());
        expect(document.querySelector("textarea[name=reason]")).not.toBeNull();
    });

    it("shows empty, filtered and refused states", () => {
        show({ invoices: page([]) });
        expect(container.textContent).toContain("No invoices yet.");
        show({ invoices: page([]), filters: { q: "x", supplier: "", status: "all", currency: "", from: "", to: "", sort: "invoice_date", dir: "desc" } });
        expect(container.textContent).toContain("No matching invoices.");
        inertia.errors = { total_amount: "Enter an amount greater than zero." };
        show();
        act(() => button("Add invoice")?.click());
        expect(document.body.textContent).toContain("Enter an amount greater than zero.");
    });

    it.each(["fa-AF", "ps-AF"])("renders right to left with %s labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        show();
        expect(container.querySelector("[dir=rtl]")).not.toBeNull();
        for (const key of ["Supplier invoices", "Add invoice", "Invoice number", "Total amount", "Draft"]) {
            expect(lang.messages[key]).toBeTruthy();
            expect(container.textContent).toContain(lang.messages[key]);
        }
    });
});
