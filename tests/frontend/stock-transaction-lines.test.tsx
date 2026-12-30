// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import StockTransactionLines from "@/pages/clinic/stock-transaction-lines/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));
const lang = vi.hoisted(() => ({ direction: "ltr", messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));
type Props = ComponentProps<typeof StockTransactionLines>;
const base = "/clinics/50/branches/2/stock-transactions/4/lines";
const draft: Props["lines"]["data"][number] = {
    id: 8, item_id: 7, name: "Gloves", sku: "GL-01", balance: "7", editable: true, base_unit_code: "box",
    stock_location_id: 2, location: "Store", lot_id: 5, lot_code: "LOT-1",
    quantity_delta_base: "3.0000", unit_cost_snapshot: "1.2350", currency: "AFN", total: "3.71", posted_at: null,
};
const props: Props = {
    clinic: 50, branch: { id: 2, name: "Main", currency_code: "AFN" }, header: { id: 4, transaction_no: "ADJ-01", posted_at: null, reversal_of_id: null },
    items: [{ id: 7, sku: "GL-01", name: "Gloves", base_unit_code: "box", lot_tracking: true },
        { id: 9, sku: "MIRROR", name: "Mirror", base_unit_code: "pcs", lot_tracking: false }],
    lots: [{ id: 5, item_id: 7, stock_location_id: 2, lot_code: "LOT-1" }],
    locations: [{ id: 2, name: "Store" }, { id: 3, name: "Room" }],
    lines: { data: [draft], current_page: 1, last_page: 2, next_page_url: base + "?page=2",
        prev_page_url: null, total: 26, from: 1, to: 25, per_page: 25 },
    filters: { q: "", filter: "all", sort: "id", dir: "desc" },
    abilities: { view: true, create: true, update: true, post: true, reverse: true, editable: true, lots: true },
};
let root: ReturnType<typeof createRoot>;
function render(over: Partial<Props> = {}) {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() => root.render(<StockTransactionLines {...props} {...over} />));
    return host;
}
function button(label: string) {
    return [...document.querySelectorAll("button")].find((item) => item.textContent === label)!;
}
function click(label: string) {
    act(() => button(label).click());
}
function input(name: string) {
    return document.querySelector<HTMLInputElement | HTMLSelectElement>('[name="' + name + '"]')!;
}
function select(name: string, value: string) {
    act(() => {
        input(name).value = value;
        input(name).dispatchEvent(new Event("change", { bubbles: true }));
    });
}
afterEach(() => {
    act(() => root.unmount());
    document.body.innerHTML = "";
    lang.direction = "ltr";
    lang.messages = {};
    vi.clearAllMocks();
});

it("filters by assignment and submits an exact signed delta with the displayed currency", () => {
    const host = render({ lines: { ...props.lines, data: [], total: 0, last_page: 1 } });
    expect(host.textContent).toContain("No stock lines found.");
    click("Add line");
    select("item_id", "7");
    select("stock_location_id", "3");
    expect(button("Save draft").disabled).toBe(true);
    select("stock_location_id", "2");
    select("lot_id", "5");
    input("quantity_delta_base").value = "-3";
    input("unit_cost_snapshot").value = "1.2350";
    click("Save draft");
    const [url, data, options] = router.post.mock.calls[0];
    expect(url).toBe(base);
    expect(data).toEqual({ expected_currency: "AFN", item_id: "7", stock_location_id: "2", lot_id: "5", quantity_delta_base: "-3", unit_cost_snapshot: "1.2350" });
    act(() => options.onStart());
    expect(host.querySelector('[role="status"]')).toBeTruthy();
    act(() => { options.onError({ quantity_delta_base: "Invalid" }); options.onFinish(); });
    expect(host.querySelector('[role="alert"]')?.textContent).toBe("Invalid");
    expect(input("quantity_delta_base").value).toBe("-3");
});

it("updates a draft and clears an obsolete lot", () => {
    render();
    click("Edit");
    select("item_id", "9");
    click("Save draft");
    expect(router.put.mock.calls[0][0]).toBe(base + "/8");
    expect(router.put.mock.calls[0][1].lot_id).toBeNull();
});

it("preserves posted history and allows search and pagination", () => {
    const host = render({ abilities: { ...props.abilities, editable: false } });
    expect(host.textContent).toContain("Posted lines are read-only.");
    expect(button("Edit")).toBeUndefined();
    expect(button("Add line")).toBeUndefined();
    input("q").value = "glove";
    click("Search");
    expect(router.get.mock.calls[0][1].q).toBe("glove");
    click("Next");
    expect(router.get.mock.calls[1][0]).toBe(props.lines.next_page_url);
});

it.each(["fa-AF", "ps-AF"])("renders RTL labels with LTR quantities in %s", (locale) => {
    lang.direction = "rtl";
    lang.messages = JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
    const host = render();
    click(lang.messages["Add line"]);
    expect(host.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
    expect(host.textContent).toContain(lang.messages["Signed quantity"]);
    expect(input("quantity_delta_base").dir).toBe("ltr");
});
