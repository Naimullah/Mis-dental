// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import PurchaseOrderItems from "@/pages/clinic/purchase-order-items/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
const lang = vi.hoisted(() => ({ direction: "ltr", messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));
type Props = ComponentProps<typeof PurchaseOrderItems>;
const base = "/clinics/50/branches/2/purchase-orders/7/items";
const item = { id: 5, sku: "GL-01", name: "Gloves", base_unit_code: "pcs" };
const fields = { quantity: "3.0000", unit_cost_snapshot: "1.2350", expected_on: "2026-12-30" };
const props: Props = {
    clinic: { id: 50, name: "Clinic" }, branch: { id: 2, name: "Main" },
    order: { id: 7, po_no: "PO-01", currency_code: "AFN", total: "7.42", draft: true, date: "2026-12-29" },
    items: [item],
    lines: { data: [{ ...item, ...fields, id: 8, item_id: 5, total: "3.71" }], current_page: 1, last_page: 2,
        next_page_url: base + "?page=2", prev_page_url: null, total: 26, from: 1, to: 25, per_page: 25 },
    filters: { q: "", status: "active", sort: "expected_on", dir: "asc" },
    abilities: { view: true, create: true, update: true, archive: true, restore: true },
};
let root: ReturnType<typeof createRoot>;
function render(over: Partial<Props> = {}) {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() => root.render(<PurchaseOrderItems {...props} {...over} />));
    return host;
}
function click(host: HTMLElement, label: string) {
    act(() => [...host.querySelectorAll("button")].find((item) => item.textContent === label)!.click());
}
afterEach(() => {
    act(() => root.unmount());
    document.body.innerHTML = "";
    lang.direction = "ltr";
    lang.messages = {};
    vi.clearAllMocks();
});

it("creates with decimal strings and shows server validation and loading", () => {
    const host = render({ lines: { ...props.lines, data: [], total: 0, last_page: 1 } });
    expect(host.textContent).toContain("No order items found.");
    click(host, "Add order item");
    const select = host.querySelector<HTMLSelectElement>('[name="item_id"]')!;
    select.value = "5";
    act(() => { select.dispatchEvent(new Event("change", { bubbles: true })); });
    expect(host.textContent).toContain("(pcs)");
    for (const [name, value] of Object.entries(fields)) {
        host.querySelector<HTMLInputElement>('[name="' + name + '"]')!.value = value;
    }
    click(host, "Save");
    const [url, data, options] = router.post.mock.calls[0];
    expect(url).toBe(base);
    expect(data).toEqual({ item_id: "5", ...fields });
    act(() => options.onStart());
    expect(host.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    act(() => { options.onError({ quantity: "Invalid quantity" }); options.onFinish(); });
    expect(host.querySelector('[role="alert"]')?.textContent).toBe("Invalid quantity");
});

it("renders server-rounded amounts and limits edit fields", () => {
    const host = render();
    expect(host.textContent).toContain("7.42 AFN");
    expect(host.textContent).toContain("3.71 AFN");
    click(host, "Edit");
    expect(host.querySelector('[name="item_id"]')).toBeNull();
    expect(host.querySelector('[name="expected_on"]')?.getAttribute("min")).toBe(props.order.date);
    click(host, "Save");
    expect(router.put.mock.calls[0].slice(0, 2)).toEqual([base + "/8", fields]);
});

it.each(["Archive", "Restore"])("confirms %s before changing the line", (action) => {
    const host = render(action === "Restore" ? { filters: { ...props.filters, status: "archived" } } : {});
    click(host, action);
    const fn = action === "Restore" ? router.post : router.delete;
    expect(fn).not.toHaveBeenCalled();
    click(host, "Confirm");
    expect(fn.mock.calls[0][0]).toBe(base + "/8" + (action === "Restore" ? "/restore" : ""));
});

it("keeps history read-only after approval", () => {
    const host = render({ order: { ...props.order, draft: false } });
    expect(host.querySelector("li button")).toBeNull();
    expect(host.textContent).not.toContain("Add order item");
    expect(host.textContent).toContain("Gloves");
});

it("allows search and pagination without write grants", () => {
    const host = render({ abilities: { view: true, create: false, update: false, archive: false, restore: false } });
    expect(host.querySelector("li button")).toBeNull();
    expect(host.textContent).not.toContain("Add order item");
    host.querySelector<HTMLInputElement>('[name="q"]')!.value = "gloves";
    click(host, "Search");
    expect(router.get.mock.calls[0][1].q).toBe("gloves");
    click(host, "Next");
    expect(router.get.mock.calls[1][0]).toBe(props.lines.next_page_url);
});

it.each(["fa-AF", "ps-AF"])("renders translated RTL controls with LTR amounts and dates in %s", (locale) => {
    lang.direction = "rtl";
    lang.messages = JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
    const host = render();
    click(host, lang.messages["Add order item"]);
    expect(host.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
    expect(host.textContent).toContain(lang.messages["Order items"]);
    expect(host.textContent).not.toContain("Expected delivery");
    for (const field of Object.keys(fields)) {
        expect(host.querySelector('[name="' + field + '"]')?.getAttribute("dir")).toBe("ltr");
    }
});
