// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import GoodsReceipts from "@/pages/clinic/goods-receipts/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));
const lang = vi.hoisted(() => ({ direction: "ltr", messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));
type Props = ComponentProps<typeof GoodsReceipts>;
const base = "/clinics/50/branches/2/goods-receipts";
const draft: Props["receipts"]["data"][number] = {
    id: 8, receipt_no: "GR-01", po_no: "PO-01", supplier: "Sterile Supplies",
    status: "draft", received_at: null, received_by: null,
};
const props: Props = {
    clinic: { id: 50, name: "Clinic" }, branch: { id: 2, name: "Main" },
    orders: [{ id: 7, po_no: "PO-01" }],
    receipts: { data: [draft], current_page: 1, last_page: 2, next_page_url: base + "?page=2",
        prev_page_url: null, total: 26, from: 1, to: 25, per_page: 25 },
    filters: { q: "", status: "all", sort: "id", dir: "desc" },
    abilities: { view: true, create: true, update: true, post: true, reverse: true },
};
let root: ReturnType<typeof createRoot>;
function render(over: Partial<Props> = {}) {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() => root.render(<GoodsReceipts {...props} {...over} />));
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

it("creates a draft, warns about cancellation and keeps the entered number after validation", () => {
    const host = render({ receipts: { ...props.receipts, data: [], total: 0, last_page: 1 } });
    expect(host.textContent).toContain("No goods receipts found.");
    click(host, "New goods receipt");
    expect(host.textContent).toContain("prevents order cancellation");
    host.querySelector<HTMLSelectElement>('[name="purchase_order_id"]')!.value = "7";
    const number = host.querySelector<HTMLInputElement>('[name="receipt_no"]')!;
    expect(number.maxLength).toBe(40);
    number.value = "GR-02";
    click(host, "Save draft");
    const [url, data, options] = router.post.mock.calls[0];
    expect(url).toBe(base);
    expect(data).toEqual({ receipt_no: "GR-02", purchase_order_id: "7" });
    act(() => options.onStart());
    expect(host.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    act(() => { options.onError({ receipt_no: "Duplicate" }); options.onFinish(); });
    expect(host.querySelector('[role="alert"]')?.textContent).toBe("Duplicate");
    expect(number.value).toBe("GR-02");
});

it("only corrects the number and cannot post a draft", () => {
    const host = render();
    expect(host.querySelector<HTMLButtonElement>('[aria-describedby="stock-help"]')?.disabled).toBe(true);
    click(host, "Edit");
    expect(host.querySelector('[name="purchase_order_id"]')).toBeNull();
    host.querySelector<HTMLInputElement>('[name="receipt_no"]')!.value = "GR-03";
    click(host, "Save draft");
    expect(router.put.mock.calls[0].slice(0, 2)).toEqual([base + "/8", { receipt_no: "GR-03" }]);
});

it.each(["posted", "reversed"] as const)("preserves %s history without writes", (status) => {
    const row = { ...draft, status, received_at: "2026-12-29T04:30:00Z", received_by: 3 };
    const host = render({ receipts: { ...props.receipts, data: [row] } });
    expect(host.querySelector("li")?.textContent).toContain(row.received_at);
    expect(host.querySelector("li button:not(:disabled)")).toBeNull();
    expect(host.querySelectorAll("li button")).toHaveLength(status === "posted" ? 1 : 0);
});

it("shows no create form when there are no eligible orders", () => {
    const host = render({ orders: [] });
    expect(host.textContent).toContain("No eligible purchase orders in this branch.");
    expect(host.textContent).not.toContain("New goods receipt");
});

it("supports read-only search, status filtering and pagination", () => {
    const host = render({ abilities: { view: true, create: false, update: false, post: false, reverse: false } });
    expect(host.querySelector("li button")).toBeNull();
    expect(host.textContent).not.toContain("New goods receipt");
    host.querySelector<HTMLInputElement>('[name="q"]')!.value = "sterile";
    click(host, "Search");
    expect(router.get.mock.calls[0][1].q).toBe("sterile");
    const filter = host.querySelector("select")!;
    act(() => { filter.value = "posted"; filter.dispatchEvent(new Event("change", { bubbles: true })); });
    expect(router.get.mock.calls[1][1].status).toBe("posted");
    click(host, "Next");
    expect(router.get.mock.calls[2][0]).toBe(props.receipts.next_page_url);
});

it.each(["fa-AF", "ps-AF"])("renders translated controls and LTR receipt numbers in %s", (locale) => {
    lang.direction = "rtl";
    lang.messages = JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
    const host = render();
    click(host, lang.messages["New goods receipt"]);
    expect(host.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
    expect(host.textContent).toContain(lang.messages["Goods receipts"]);
    expect(host.textContent).not.toContain("Receipt number");
    expect(host.querySelector('[name="receipt_no"]')?.getAttribute("dir")).toBe("ltr");
});
