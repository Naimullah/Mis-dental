// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import ExpensePayments from "@/pages/clinic/expenses/payments";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    errors: {} as Record<string, string>,
}));
vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");
    return {
        Head: () => null,
        Link: ({ children }: { children: React.ReactNode }) => <a>{children}</a>,
        router: inertia.router,
        useForm: (initial: unknown) => {
            const [data, set] = useState<Record<string, unknown>>(initial as Record<string, unknown>);
            return {
                data,
                errors: inertia.errors,
                processing: false,
                setData: (key: string | Record<string, unknown>, value?: unknown) =>
                    set((now) => (typeof key === "string" ? { ...now, [key]: value } : key)),
                transform: vi.fn(),
                clearErrors: vi.fn(),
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
const all = { create: true, update: true, post: true, reverse: true };
const none = { create: false, update: false, post: false, reverse: false };
const payment = (id: number, status: string) => ({ id, financial_account_id: 7, account_name: "Cash", amount: "40.0000", status, paid_on: "2026-01-10" });

function mount(rows: unknown[] = [], abilities: unknown = all) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = ExpensePayments as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                expense={{ id: 4, expense_no: "EX-1", title: "Rent", currency_code: "AFN", status: "partly_paid", amount: "100.0000", paid: "40.0000", unpaid: "60.0000" }}
                filters={{ q: "", status: "all", sort: "paid_at", dir: "desc" }}
                payments={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                accounts={[{ id: 7, account_name: "Cash" }]}
                abilities={abilities}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name) as HTMLButtonElement | undefined;
const click = (element: HTMLElement | undefined) => act(() => element!.click());

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    inertia.errors = {};
    lang.messages = {};
    lang.direction = "ltr";
    vi.clearAllMocks();
});

describe("expense payments page", () => {
    it("shows the totals and offers only the moves a row's status allows", () => {
        const div = mount([payment(1, "pending"), payment(2, "posted"), payment(3, "reversed")]);
        expect(div.querySelector("dl")!.textContent).toContain("60.00 AFN");
        const rows = [...div.querySelectorAll("tbody tr")].map((row) => [...row.querySelectorAll("button")].map((b) => b.textContent));
        expect(rows).toEqual([["Edit", "Post", "Cancel payment"], ["Reverse"], []]);
    });

    it("shows the empty state and no actions or form without permission", () => {
        const div = mount([], none);
        expect(div.textContent).toContain("No payments found.");
        expect(button(div, "Add payment")).toBeUndefined();
        expect(div.querySelector('input[name="amount"]')).toBeNull();
    });

    it("sends a new payment to the expense and an edit to its row", () => {
        const div = mount([payment(1, "pending")]);
        act(() => div.querySelector("form:last-of-type")!.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/expenses/4/payments", expect.anything());
        click(button(div, "Edit"));
        expect(div.querySelector<HTMLInputElement>('input[name="amount"]')!.value).toBe("40.00");
        act(() => div.querySelector("form:last-of-type")!.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        expect(inertia.put).toHaveBeenCalledWith("/clinic/50/expenses/4/payments/1", expect.anything());
    });

    it("confirms posting with a note and asks a reason to reverse", () => {
        const div = mount([payment(1, "pending"), payment(2, "posted")]);
        click(button(div, "Post"));
        expect(div.querySelector('input[name="reason"]')).toBeNull();
        click(button(div, "Confirm"));
        expect(inertia.post).toHaveBeenLastCalledWith("/clinic/50/expenses/4/payments/1/post", expect.anything());
        click(button(div, "Reverse"));
        expect(div.querySelector('input[name="reason"]')).not.toBeNull();
    });

    it("reads right to left with every label translated", () => {
        for (const locale of ["fa-AF", "ps-AF"]) {
            const messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8")) as Record<string, string>;
            const source = readFileSync("resources/js/pages/clinic/expenses/payments.tsx", "utf8");
            const keys = [...source.matchAll(/\bt\("([^"]+)"\)/g)].map((match) => match[1]).concat(["Partly paid", "Cancel payment", "Expense amount", "Paid amount", "Unpaid amount"]);
            expect(keys.filter((key) => !messages[key])).toEqual([]);
            lang.messages = messages;
            lang.direction = "rtl";
            const div = mount([payment(1, "pending")]);
            expect(div.querySelector('[dir="rtl"]')).not.toBeNull();
            expect(div.textContent).toContain(messages["Unpaid amount"]);
        }
    });
});
