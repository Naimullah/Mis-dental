// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import PurchaseOrders from "@/pages/clinic/purchase-orders/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
const lang = vi.hoisted(() => ({ direction: "ltr", messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));
type Props = ComponentProps<typeof PurchaseOrders>;
const base = "/clinics/50/branches/2/purchase-orders";
const draft: Props["orders"]["data"][number] = {
    id: 7, po_no: "PO-01", ordered_at: "2026-12-29T04:30:01", currency_code: "AFN",
    supplier_id: 3, supplier: "Supplies", status: "draft", has_lines: false,
};
const props: Props = {
    clinic: { id: 50, name: "Clinic" }, branch: { id: 2, name: "Main", currency_code: "AFN" },
    suppliers: [{ id: 3, legal_name: "Supplies" }], currencies: ["AFN"],
    orders: { data: [draft], current_page: 1, last_page: 2, next_page_url: base + "?page=2",
        prev_page_url: null, total: 26, from: 1, to: 25, per_page: 25 },
    filters: { q: "", status: "all", sort: "ordered_at", dir: "desc" },
    abilities: { view: true, create: true, update: true, cancel: true, approve: true, archive: true, restore: true, lines: true },
};
let root: ReturnType<typeof createRoot>;
function render(over: Partial<Props> = {}) {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() => root.render(<PurchaseOrders {...props} {...over} />));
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

it("creates a draft scoped to the branch and displays loading and validation", () => {
    const host = render({ orders: { ...props.orders, data: [], total: 0, last_page: 1 } });
    expect(host.textContent).toContain("No purchase orders found.");
    click(host, "New purchase order");
    const number = host.querySelector<HTMLInputElement>('[name="po_no"]')!;
    expect(number.maxLength).toBe(40);
    number.value = "ABC";
    click(host, "Save draft");
    const [url, data, options] = router.post.mock.calls[0];
    expect(url).toBe(base);
    expect(data).toMatchObject({ po_no: "ABC", supplier_id: null, currency_code: "AFN" });
    expect(data.status).toBeUndefined();
    act(() => options.onStart());
    expect(host.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    act(() => { options.onError({ po_no: "Duplicate" }); options.onFinish(); });
    expect(host.querySelector('[role="alert"]')?.textContent).toBe("Duplicate");
    expect(number.value).toBe("ABC");
});

it("keeps the order number fixed and explains disabled approval", () => {
    const host = render();
    expect(host.querySelector('[aria-describedby="approval-help"]')?.hasAttribute("disabled")).toBe(true);
    expect(host.textContent).toContain("Approval requires order lines");
    click(host, "Edit");
    expect(host.querySelector('[name="po_no"]')).toBeNull();
    click(host, "Save draft");
    expect(router.put.mock.calls[0].slice(0, 2)).toEqual([base + "/7", {
        ordered_at: draft.ordered_at, currency_code: "AFN", supplier_id: "3",
    }]);
});

it.each(["Cancel order", "Archive", "Restore"])("confirms %s before sending a named action", (action) => {
    const host = render(action === "Restore" ? { filters: { ...props.filters, status: "archived" } } : {});
    click(host, action);
    const fn = action === "Restore" ? router.post : action === "Archive" ? router.delete : router.patch;
    expect(fn).not.toHaveBeenCalled();
    click(host, "Confirm");
    expect(fn.mock.calls[0][0]).toBe(base + "/7" + (action === "Restore" ? "/restore" : action === "Archive" ? "" : "/cancel"));
});

it("hides writes without grants and submits search and pagination", () => {
    const host = render({ abilities: { view: true, create: false, update: false, approve: false, cancel: false, archive: false, restore: false, lines: false } });
    expect(host.querySelector("li button")).toBeNull();
    expect(host.textContent).not.toContain("New purchase order");
    host.querySelector<HTMLInputElement>('[name="q"]')!.value = "supplies";
    click(host, "Search");
    expect(router.get.mock.calls[0][1].q).toBe("supplies");
    click(host, "Next");
    expect(router.get.mock.calls[1][0]).toBe(props.orders.next_page_url);
});

it("offers no manual receipt actions or writes on a cancelled order", () => {
    const host = render({ orders: { ...props.orders, data: [{ ...draft, status: "cancelled" }] } });
    expect(host.querySelectorAll("li button")).toHaveLength(1);
    click(host, "Order items");
    expect(router.get).toHaveBeenCalledWith(base + "/7/items");
});

it("keeps draft editing available without order items or approval", () => {
    const host = render({ abilities: { ...props.abilities, lines: false, approve: false } });
    const buttons = [...host.querySelectorAll("li button")].map((button) => button.textContent);
    expect(buttons).toContain("Edit");
    expect(buttons).not.toContain("Order items");
    expect(buttons).not.toContain("Approve");
    expect(host.querySelector("#approval-help")).toBeNull();
    click(host, "Edit");
    expect(host.querySelector('[name="currency_code"]')).not.toBeNull();
    expect(host.querySelector('[name="ordered_at"]')).not.toBeNull();
});

it("confirms approval when there is an active line", () => {
    const host = render({ orders: { ...props.orders, data: [{ ...draft, has_lines: true }] } });
    click(host, "Approve");
    expect(router.patch).not.toHaveBeenCalled();
    click(host, "Confirm");
    expect(router.patch.mock.calls[0][0]).toBe(base + "/7/approve");
});

it.each(["fa-AF", "ps-AF"])("renders translated controls and LTR identifiers in %s", (locale) => {
    lang.direction = "rtl";
    lang.messages = JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
    const host = render();
    click(host, lang.messages["New purchase order"]);
    expect(host.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
    expect(host.textContent).toContain(lang.messages["Purchase orders"]);
    expect(host.textContent).not.toContain("Order number");
    expect(host.querySelector('[name="ordered_at"]')?.getAttribute("dir")).toBe("ltr");
    expect(host.querySelector('[name="po_no"]')?.getAttribute("dir")).toBe("ltr");
});
