// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import FinancialTransfers from "@/pages/clinic/financial-transfers/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), post: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    sent: [] as unknown[],
    errors: {} as Record<string, string>,
}));
vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");
    return {
        Head: () => null,
        router: inertia.router,
        useForm: (initial: () => Record<string, unknown>) => {
            const [data, set] = useState(initial);
            return {
                data,
                errors: inertia.errors,
                processing: false,
                setData: (key: string | Record<string, unknown>, value?: unknown) =>
                    set((now) => (typeof key === "string" ? { ...now, [key]: value } : key)),
                clearErrors: vi.fn(),
                transform: (change: (values: Record<string, unknown>) => unknown) => inertia.sent.push(change(data)),
                post: inertia.post,
                put: inertia.put,
            };
        },
    };
});

const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "ltr" }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const roots: (() => void)[] = [];
const accounts = [
    { id: 1, account_name: "Cash", legal_entity_id: 3, currency_code: "AFN", minor_units: 2 },
    { id: 2, account_name: "Bank", legal_entity_id: 3, currency_code: "AFN", minor_units: 2 },
    { id: 3, account_name: "Dollars", legal_entity_id: 3, currency_code: "USD", minor_units: 2 },
    { id: 4, account_name: "Elsewhere", legal_entity_id: 9, currency_code: "AFN", minor_units: 2 },
];
const transfer = (id: number, status: string) => ({
    id, transfer_no: `TR-00000${id}`, from_account_id: 1, to_account_id: 3, from_name: "Cash", to_name: "Dollars", from_amount: "700.0000", from_currency_code: "AFN",
    to_amount: "10.0000", to_currency_code: "USD", exchange_rate_snapshot: "0.0142857143", status, transferred_on: "2026-01-15", can_update: true, can_post: true, can_reverse: true,
});

function mount(rows: unknown[] = [], create: unknown[] = accounts) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = FinancialTransfers as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", status: "all", account: 0, from: "", to: "", sort: "transferred_at", dir: "desc" }}
                transfers={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                accounts={accounts}
                createAccounts={create}
                updateAccounts={create}
            />,
        ),
    );
    return div;
}

const buttons = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].filter((b) => b.textContent === name) as HTMLButtonElement[];
const options = (div: HTMLElement, name: string) => [...div.querySelectorAll(`select[name="${name}"] option`)].map((o) => o.textContent);
const choose = (div: HTMLElement, name: string, value: string) =>
    act(() => {
        const select = div.querySelector(`select[name="${name}"]`) as HTMLSelectElement;
        select.value = value;
        select.dispatchEvent(new Event("change", { bubbles: true }));
    });
const submit = (form: Element) => act(() => { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
const typeAmount = (div: HTMLElement, name: string, value: string) =>
    act(() => {
        const input = div.querySelector<HTMLInputElement>(`input[name="${name}"]`)!;
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(input, value);
        input.dispatchEvent(new Event("input", { bubbles: true }));
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    lang.messages = {};
    lang.direction = "ltr";
    inertia.sent.length = 0;
    inertia.errors = {};
    vi.clearAllMocks();
});

describe("financial transfers", () => {
    it("previews the rate using both rounded amounts on create and edit", () => {
        const div = mount([transfer(1, "pending")]);
        choose(div, "from_account_id", "1");
        choose(div, "to_account_id", "3");
        const preview = () => div.querySelector("form label span bdi")?.textContent;
        typeAmount(div, "from_amount", "700.004");
        typeAmount(div, "to_amount", "10.004");
        expect(preview()).toBe("0.0142857143");
        typeAmount(div, "from_amount", "2048");
        typeAmount(div, "to_amount", "1");
        expect(preview()).toBe("0.0004882813");
        typeAmount(div, "to_amount", "0.004");
        expect(preview()).toBeUndefined();
        act(() => buttons(div, "Edit")[0].click());
        typeAmount(div, "to_amount", "10.004");
        expect(preview()).toBe("0.0142857143");
    });

    it("handles zero and three decimal currencies and avoids scientific notation", () => {
        const div = mount([], [
            { ...accounts[0], currency_code: "JPY", minor_units: 0 },
            { ...accounts[2], currency_code: "KWD", minor_units: 3 },
        ]);
        choose(div, "from_account_id", "1");
        choose(div, "to_account_id", "3");
        typeAmount(div, "from_amount", "2.5");
        typeAmount(div, "to_amount", "1.2345");
        expect(div.textContent).toContain("Rate: 0.4116666667");
        typeAmount(div, "from_amount", "10000000");
        typeAmount(div, "to_amount", "0.001");
        expect(div.textContent).toContain("Rate: 0.0000000001");
        typeAmount(div, "from_amount", "100000000");
        expect(div.textContent).not.toContain("Rate:");
    });

    it("shows loading while sorting and displays server precision errors", () => {
        inertia.errors = { to_amount: "The two amounts give an exchange rate that cannot be stored." };
        const div = mount([transfer(1, "pending")]);
        act(() => buttons(div, "Edit")[0].click());
        expect(div.textContent).toContain(inertia.errors.to_amount);
        act(() => buttons(div, "Number")[0].click());
        const [, filters, visit] = inertia.router.get.mock.calls[0];
        expect(filters).toMatchObject({ sort: "transfer_no", dir: "asc" });
        act(() => visit.onStart());
        expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");
        act(() => visit.onFinish());
        expect(div.querySelector('[role="status"]')).toBeNull();
    });

    it("asks for the amount received only between two currencies, within one legal entity", () => {
        const div = mount();
        choose(div, "from_account_id", "1");
        expect(options(div, "to_account_id")).toEqual(["Select an account", "Bank (AFN)", "Dollars (USD)"]);
        choose(div, "to_account_id", "2");
        expect(div.querySelector('input[name="to_amount"]')).toBeNull();
        submit(div.querySelector('select[name="from_account_id"]')!.closest("form")!);
        expect(inertia.sent[0]).not.toHaveProperty("to_amount");
        expect(inertia.sent[0]).toHaveProperty("idempotency_key");
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/financial-transfers", expect.anything());

        choose(div, "to_account_id", "3");
        expect(div.querySelector('input[name="to_amount"]')).not.toBeNull();
    });

    it("offers one named button per action for the state of each row", () => {
        const div = mount([transfer(1, "pending"), transfer(2, "posted"), transfer(3, "reversed")]);
        expect(buttons(div, "Post")).toHaveLength(1);
        expect(buttons(div, "Cancel transfer")).toHaveLength(1);
        expect(buttons(div, "Reverse")).toHaveLength(1);
        expect(div.textContent).toContain("700.00 AFN");
        act(() => buttons(div, "Post")[0].click());
        expect(inertia.router.post).toHaveBeenCalledWith("/clinic/50/financial-transfers/1/post", {}, expect.anything());
    });

    it("shows the empty state and hides adding without two accounts", () => {
        const div = mount([], [accounts[0]]);
        expect(div.textContent).toContain("No transfers found.");
        expect(buttons(div, "Add transfer")).toHaveLength(0);
    });

    it.each(["fa-AF", "ps-AF"])("is translated and right to left in %s", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount([transfer(1, "pending")]);
        expect(div.querySelector("div")!.getAttribute("dir")).toBe("rtl");
        for (const key of ["Financial transfers", "Add transfer", "From account", "To account", "Amount sent", "Amount received", "Cancel transfer", "Search by number"]) {
            expect(lang.messages[key]).toBeTruthy();
            expect(div.innerHTML).toContain(lang.messages[key]);
        }
    });
});
