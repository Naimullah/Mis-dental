// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import SupplierInvoiceItems, { decimalText } from "@/pages/clinic/supplier-invoices/items";

const inertia = vi.hoisted(() => ({ router: { get: vi.fn(), delete: vi.fn() }, errors: {} as Record<string, string>, setData: vi.fn() }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
    router: inertia.router,
    useForm: (data: Record<string, string>) => ({ data, errors: inertia.errors, processing: false, setData: inertia.setData, post: vi.fn(), put: vi.fn() }),
}));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "ltr" }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const line = { id: 4, goods_receipt_item_id: 7, receipt_no: "GR-7", posted: false, sku: "GLV", item: "Gloves", unit: "pcs", quantity: "6.0000", unit_price: "2.5000", line_amount: "15.0000" };
const source = { id: 8, receipt_no: "GR-8", posted: true, branch: "Main", sku: "ANS", item: "Cartridge", unit: "pcs", received: "10.0000", open_quantity: "4.0000", order_price: "7.0000" };
const invoice = { id: 3, supplier_invoice_no: "SB-1", supplier: "Demo Supplier", status: "draft", currency_code: "AFN", total_amount: "40.0000", lines_total: "15.00", minor_units: 2 };
const page = (data: unknown[]) => ({ data, current_page: 1, last_page: 1 });
let container: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

function show(over: Record<string, unknown> = {}) {
    const props = {
        clinic: { id: 1, name: "Clinic" },
        invoice,
        filters: { q: "" },
        items: page([line]),
        receiptLines: [source, { ...source, id: 9, receipt_no: "GR-DONE", open_quantity: "0.0000" }],
        abilities: { create: true, update: true },
        ...over,
    };
    act(() => root.render(<SupplierInvoiceItems {...(props as never as Parameters<typeof SupplierInvoiceItems>[0])} />));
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

describe("supplier invoice lines page", () => {
    it("shows the lines, both sums and unposted receipts", () => {
        show();
        for (const text of ["Gloves", "GR-7", "6 pcs", "40.00 AFN", "15.00 AFN", "Receipt not posted", "only when the lines add up"]) {
            expect(container.textContent).toContain(text);
        }
        expect(decimalText("2.5000", 2)).toBe("2.50");
    });

    it("offers open receipt lines and fills quantity and order price", () => {
        show();
        act(() => button("Add line")?.click());
        const select = document.querySelector("select[name=goods_receipt_item_id]") as HTMLSelectElement;
        expect(select.textContent).toContain("GR-8");
        expect(select.textContent).not.toContain("GR-DONE");
        act(() => {
            Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, "value")?.set?.call(select, "8");
            select.dispatchEvent(new Event("change", { bubbles: true }));
        });
        expect(inertia.setData).toHaveBeenCalledWith({ goods_receipt_item_id: "8", quantity: "4", unit_price: "7.00" });
    });

    it("hides changes without permission, confirms a removal and shows empty states", () => {
        show({ abilities: { create: false, update: false }, invoice: { ...invoice, status: "approved" } });
        for (const label of ["Add line", "Edit", "Remove line"]) expect(button(label)).toBeUndefined();
        window.confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
        show();
        act(() => button("Remove line")?.click());
        expect(inertia.router.delete).not.toHaveBeenCalled();
        act(() => button("Remove line")?.click());
        expect(inertia.router.delete).toHaveBeenCalledWith("/clinic/1/supplier-invoices/3/items/4", expect.anything());
        show({ items: page([]) });
        expect(container.textContent).toContain("No lines yet.");
        show({ items: page([]), filters: { q: "x" } });
        expect(container.textContent).toContain("No matching lines.");
    });

    it.each(["fa-AF", "ps-AF"])("renders right to left with %s labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        show();
        expect(container.querySelector("[dir=rtl]")).not.toBeNull();
        for (const key of ["Invoice lines", "Add line", "Receipt number", "Unit price", "Receipt not posted"]) {
            expect(lang.messages[key]).toBeTruthy();
            expect(container.textContent).toContain(lang.messages[key]);
        }
    });
});
