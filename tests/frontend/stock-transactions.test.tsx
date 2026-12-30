// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import StockTransactions from "@/pages/clinic/stock-transactions/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({ patch: vi.fn(), get: vi.fn(), post: vi.fn(), put: vi.fn() }));
const lang = vi.hoisted(() => ({ direction: "ltr", messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));
type Props = ComponentProps<typeof StockTransactions>;
const base = "/clinics/50/branches/2/stock-transactions";
const draft: Props["transactions"]["data"][number] = {
    id: 8, transaction_no: "ADJ-01", transaction_type: "adjustment", posted_at: null, posted_by: null,
};
const props: Props = {
    clinic: { id: 50, name: "Clinic" }, branch: { id: 2, name: "Main" },
    transactions: { data: [draft], current_page: 1, last_page: 2, next_page_url: base + "?page=2",
        prev_page_url: null, total: 26, from: 1, to: 25, per_page: 25 },
    filters: { q: "", status: "all", sort: "id", dir: "desc" },
    abilities: { view: true, create: true, update: true, post: true, reverse: true },
};
let root: ReturnType<typeof createRoot>;
function render(over: Partial<Props> = {}) {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() => root.render(<StockTransactions {...props} {...over} />));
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

it("creates a draft, explains draft protection and keeps the entered number after validation", () => {
    const host = render({ transactions: { ...props.transactions, data: [], total: 0, last_page: 1 } });
    expect(host.textContent).toContain("No stock transactions found.");
    click(host, "New adjustment");
    expect(host.textContent).toContain("Drafts cannot be deleted");
    const number = host.querySelector<HTMLInputElement>('[name="transaction_no"]')!;
    expect(number.maxLength).toBe(40);
    number.value = "ADJ-02";
    click(host, "Save draft");
    const [url, data, options] = router.post.mock.calls[0];
    expect(url).toBe(base);
    expect(data).toEqual({ transaction_no: "ADJ-02" });
    act(() => options.onStart());
    expect(host.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    act(() => { options.onError({ transaction_no: "Duplicate" }); options.onFinish(); });
    expect(host.querySelector('[role="alert"]')?.textContent).toBe("Duplicate");
    expect(number.value).toBe("ADJ-02");
});

it("only corrects the number and cannot post a draft", () => {
    const host = render();
    expect(host.querySelector<HTMLButtonElement>('[aria-describedby="stock-help"]')?.disabled).toBe(true);
    click(host, "Edit");
    expect(host.querySelector('[name="transaction_type"]')).toBeNull();
    host.querySelector<HTMLInputElement>('[name="transaction_no"]')!.value = "ADJ-03";
    click(host, "Save draft");
    expect(router.put.mock.calls[0].slice(0, 2)).toEqual([base + "/8", { transaction_no: "ADJ-03" }]);
});

it("preserves posted history and blocks reversal", () => {
    const row = { ...draft, posted_at: "2026-12-29T04:30:00Z", posted_by: 3 };
    const host = render({ transactions: { ...props.transactions, data: [row] } });
    expect(host.querySelector("li")?.textContent).toContain(row.posted_at);
    expect(host.querySelector("li button:not(:disabled)")).toBeNull();
    expect(host.querySelector("li button")?.textContent).toBe("Reverse");
});

it("sorts by number and toggles the direction", () => {
    const host = render();
    const sort = host.querySelectorAll("select")[1];
    act(() => { sort.value = "transaction_no"; sort.dispatchEvent(new Event("change", { bubbles: true })); });
    expect(router.get.mock.calls[0][1].sort).toBe("transaction_no");
    act(() => host.querySelector<HTMLButtonElement>('[aria-label="Ascending"]')!.click());
    expect(router.get.mock.calls[1][1].dir).toBe("asc");
});

it("supports read-only search, status filtering and pagination", () => {
    const host = render({ abilities: { view: true, create: false, update: false, post: false, reverse: false } });
    expect(host.querySelector("li button")).toBeNull();
    expect(host.textContent).not.toContain("New adjustment");
    host.querySelector<HTMLInputElement>('[name="q"]')!.value = "adj-";
    click(host, "Search");
    expect(router.get.mock.calls[0][1].q).toBe("adj-");
    const filter = host.querySelector("select")!;
    act(() => { filter.value = "posted"; filter.dispatchEvent(new Event("change", { bubbles: true })); });
    expect(router.get.mock.calls[1][1].status).toBe("posted");
    click(host, "Next");
    expect(router.get.mock.calls[2][0]).toBe(props.transactions.next_page_url);
});

it.each(["fa-AF", "ps-AF"])("renders translated controls and LTR transaction numbers in %s", (locale) => {
    lang.direction = "rtl";
    lang.messages = JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
    const host = render();
    click(host, lang.messages["New adjustment"]);
    expect(host.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
    expect(host.textContent).toContain(lang.messages["Stock transactions"]);
    expect(host.textContent).not.toContain("Transaction number");
    expect(host.querySelector('[name="transaction_no"]')?.getAttribute("dir")).toBe("ltr");
});

it("confirms an authorized post without submitting editable stock data", () => {
    const host = render({ movement: { view: true, post: true, reverse: true } });
    click(host, "Lines");
    expect(router.get.mock.calls[0][0]).toBe(base + "/8/lines");
    click(host, "Post");
    expect(router.patch).not.toHaveBeenCalled();
    click(host, "Confirm posting");
    expect(router.patch.mock.calls[0].slice(0, 2)).toEqual([base + "/8/post", {}]);
});

it("asks for an audited reason when reversing posted stock", () => {
    const host = render({ movement: { view: true, post: true, reverse: true },
        transactions: { ...props.transactions, data: [{ ...draft, posted_at: "2026-12-30T00:00:00Z", posted_by: 3 }] } });
    click(host, "Reverse");
    host.querySelector<HTMLInputElement>('[name="reason"]')!.value = "Correction";
    click(host, "Confirm reversal");
    expect(router.patch.mock.calls[0].slice(0, 2)).toEqual([base + "/8/reverse", { reason: "Correction" }]);
});
