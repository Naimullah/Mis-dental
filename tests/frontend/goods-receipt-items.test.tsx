// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import GoodsReceiptItems from "@/pages/clinic/goods-receipt-items/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
const lang = vi.hoisted(() => ({ direction: "ltr", messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));
type Props = ComponentProps<typeof GoodsReceiptItems>;
const base = "/clinics/50/branches/2/goods-receipts/8/items";
const line: Props["lines"]["data"][number] = {
    id: 3, purchase_order_item_id: 11, lot_id: null, stock_location_id: 4, quantity_base: "6.0000",
    unit_cost_snapshot: "2.5000", sku: "GLOVE", name: "Gloves", base_unit_code: "pcs",
    lot_code: null, location_code: "MAIN", location_name: "Main store",
};
const props: Props = {
    clinic: { id: 50, name: "Clinic" }, branch: { id: 2, name: "Main" },
    receipt: { id: 8, receipt_no: "GR-01", draft: true },
    orderLines: [
        { id: 11, item_id: 21, sku: "GLOVE", name: "Gloves", base_unit_code: "pcs", quantity: "10.0000", lot_tracking: false },
        { id: 12, item_id: 22, sku: "ANES", name: "Anaesthetic", base_unit_code: "pcs", quantity: "5.0000", lot_tracking: true },
    ],
    lots: [{ id: 31, item_id: 22, lot_code: "LOT-A", expiry_date: "2028-01-01" }, { id: 32, item_id: 99, lot_code: "OTHER", expiry_date: null }],
    locations: [{ id: 4, code: "MAIN", name: "Main store" }],
    lines: { data: [line], current_page: 1, last_page: 1, next_page_url: null, prev_page_url: null, total: 1, from: 1, to: 1, per_page: 25 },
    filters: { q: "", sort: "id", dir: "asc" },
    abilities: { view: true, create: true, update: true },
};
let root: ReturnType<typeof createRoot>;
function render(over: Partial<Props> = {}) {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() => root.render(<GoodsReceiptItems {...props} {...over} />));
    return host;
}
function click(host: HTMLElement, label: string) {
    act(() => [...host.querySelectorAll("button")].find((item) => item.textContent === label)!.click());
}
function choose(host: HTMLElement, name: string, value: string) {
    const field = host.querySelector<HTMLSelectElement>(`[name="${name}"]`)!;
    act(() => {
        field.value = value;
        field.dispatchEvent(new Event("change", { bubbles: true }));
    });
}
const buttons = (host: HTMLElement) => [...host.querySelectorAll("button")].map((item) => item.textContent);
afterEach(() => {
    act(() => root.unmount());
    document.body.innerHTML = "";
    lang.direction = "ltr";
    lang.messages = {};
    vi.clearAllMocks();
});

it("asks for a lot only for lot-tracked items and sends no item or cost", () => {
    const host = render();
    click(host, "Add receipt item");
    choose(host, "purchase_order_item_id", "11");
    expect(host.querySelector('[name="lot_id"]')).toBeNull();
    choose(host, "purchase_order_item_id", "12");
    const lots = host.querySelector<HTMLSelectElement>('[name="lot_id"]')!;
    expect(lots.textContent).toContain("LOT-A");
    expect(lots.textContent).not.toContain("OTHER");
    lots.value = "31";
    host.querySelector<HTMLSelectElement>('[name="stock_location_id"]')!.value = "4";
    host.querySelector<HTMLInputElement>('[name="quantity_base"]')!.value = "2";
    click(host, "Save");
    const [url, data, options] = router.post.mock.calls[0];
    expect(url).toBe(base);
    expect(data).toEqual({ purchase_order_item_id: 12, lot_id: 31, stock_location_id: 4, quantity_base: "2" });
    act(() => options.onStart());
    expect(host.textContent).toContain("Loading…");
    act(() => options.onError({ quantity_base: "Too many" }));
    expect(host.querySelector('[role="alert"]')!.textContent).toBe("Too many");
});

it("edits and removes a draft line after confirmation", () => {
    const host = render();
    click(host, "Edit");
    host.querySelector<HTMLInputElement>('[name="quantity_base"]')!.value = "7";
    click(host, "Save");
    expect(router.put.mock.calls[0].slice(0, 2)).toEqual([`${base}/3`, { lot_id: null, stock_location_id: 4, quantity_base: "7" }]);
    click(host, "Remove");
    expect(host.textContent).toContain("Remove this line?");
    expect(router.delete).not.toHaveBeenCalled();
    click(host, "Confirm");
    expect(router.delete.mock.calls[0][0]).toBe(`${base}/3`);
});

it("is read-only without permission or after the draft state", () => {
    const host = render({ abilities: { view: true, create: false, update: false } });
    expect(buttons(host)).not.toContain("Add receipt item");
    expect(buttons(host)).not.toContain("Remove");
    act(() => root.unmount());
    const posted = render({ receipt: { ...props.receipt, draft: false }, lines: { ...props.lines, data: [] } });
    expect(posted.textContent).toContain("Only draft goods receipts can be edited.");
    expect(posted.textContent).toContain("No receipt items found.");
});

it.each(["fa-AF", "ps-AF"])("has every label in %s", (language) => {
    const messages = JSON.parse(readFileSync(`lang/${language}.json`, "utf8")) as Record<string, string>;
    const source = readFileSync("resources/js/pages/clinic/goods-receipt-items/index.tsx", "utf8");
    const missing = [...source.matchAll(/\bt\("((?:[^"\\]|\\.)*)"\)/g)].map((match) => match[1]).filter((key) => !(key in messages));
    expect(missing).toEqual([]);
    lang.direction = "rtl";
    lang.messages = messages;
    const host = render();
    expect((host.firstChild as HTMLElement).dir).toBe("rtl");
    expect(host.textContent).toContain(messages["Receipt items"]);
});
