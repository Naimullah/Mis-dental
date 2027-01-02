// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import PayrollPayments from "@/pages/clinic/payroll-payments/index";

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
const admin = { view: true, view_sensitive: true, create: true, update: true, post: true, reverse: true };
const viewer = { view: true, view_sensitive: false, create: false, update: false, post: false, reverse: false };
const payment = (id: number, status: string, extra: Record<string, unknown> = {}) => ({
    id, payment_no: `PP-00000${id}`, financial_account_id: 7, currency_code: "AFN", status, paid_on: "2026-01-28", employee_no: "E-1",
    first_name: "Test", last_name: "Person", start_date: "2026-01-01", end_date: "2026-01-28", legal_entity_id: 3, amount: "990.0000", ...extra,
});

function mount(rows: unknown[] = [], abilities: unknown = admin) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = PayrollPayments as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", status: "all", period: 0, account: 0, sort: "paid_at", dir: "desc" }}
                payments={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                payable={[{ id: 9, currency_code: "AFN", net: "500.0000", employee_no: "E-2", first_name: "New", last_name: "Hire", start_date: "2026-01-01", end_date: "2026-01-28", legal_entity_id: 3 }]}
                accounts={[
                    { id: 7, account_name: "Cash", currency_code: "AFN", legal_entity_id: 3, is_active: 1 },
                    { id: 8, account_name: "Dollars", currency_code: "USD", legal_entity_id: 3, is_active: 1 },
                    { id: 10, account_name: "Old", currency_code: "AFN", legal_entity_id: 3, is_active: 0 },
                ]}
                periods={[]}
                abilities={abilities}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name) as HTMLButtonElement | undefined;
const click = (element: HTMLElement | undefined) => act(() => element!.click());
const submit = (form: Element) => act(() => { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
const select = (div: HTMLElement, name: string, value: string) =>
    act(() => {
        const element = div.querySelector<HTMLSelectElement>(`select[name="${name}"]`)!;
        element.value = value;
        element.dispatchEvent(new Event("change", { bubbles: true }));
    });
const options = (div: HTMLElement, name: string) => [...div.querySelectorAll(`select[name="${name}"] option`)].map((o) => o.textContent);

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
});

describe("salary payments page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["No salary payments found."]);
        const source = readFileSync("resources/js/pages/clinic/payroll-payments/index.tsx", "utf8");
        const php = readFileSync("app/Services/Finance/PayrollPayments.php", "utf8");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            ...[...php.matchAll(/(?:__\(|fail\('[a-z_]+', |PayrollPaymentStatus::[A-Za-z]+, )'([A-Z][^']+\.)'/g)].map((match) => match[1]),
            "Pending", "Posted", "Reversed", "Cancel payment", "Post", "Reverse", "Number", "Payment date",
        ];
        expect(keys.length).toBeGreaterThan(45);
        for (const key of keys) {
            expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
            expect(lang.messages[key], `${locale}: ${key}`).not.toContain("???");
        }
    });

    it("offers one button per allowed move and asks before each", () => {
        const div = mount([payment(1, "pending"), payment(2, "posted"), payment(3, "reversed")]);
        const rows = [...div.querySelectorAll("tbody tr")].map((row) => [...row.querySelectorAll("button")].map((b) => b.textContent));
        expect(rows).toEqual([["Edit", "Post", "Cancel payment"], ["Reverse"], []]);
        expect(div.textContent).toContain("990.00 AFN");
        const inputs = () => [...div.querySelectorAll("form[aria-label] input")].map((input) => input.getAttribute("name"));

        for (const [label, path, fields] of [["Post", "1/post", []], ["Cancel payment", "1/cancel", ["reason"]], ["Reverse", "2/reverse", ["reason", "reference"]]] as const) {
            click(button(div, label));
            expect(inputs()).toEqual(fields);
            submit(div.querySelector("form[aria-label]")!);
            expect(inertia.post).toHaveBeenLastCalledWith(`/clinic/50/payroll-payments/${path}`, expect.anything());
        }
    });

    it("offers only matching accounts and creates and edits", () => {
        const div = mount([payment(1, "pending")]);
        select(div, "payroll_id", "9");
        expect(div.querySelector('input[name="installment_amount"]')).not.toBeNull();
        expect(options(div, "financial_account_id")).toEqual(["Select an account", "Cash"]);
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/payroll-payments", expect.anything());
        click(button(div, "Edit"));
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.put).toHaveBeenCalledWith("/clinic/50/payroll-payments/1", expect.anything());
    });

    it("hides amounts and actions from a viewer, and sorts", () => {
        const div = mount([payment(1, "pending", { amount: undefined })], viewer);
        expect(div.textContent).not.toContain("990");
        for (const name of ["Edit", "Post", "Cancel payment", "Add salary payment"]) expect(button(div, name)).toBeUndefined();
        expect(div.querySelectorAll("form")).toHaveLength(1);
        click(button(div, "Number"));
        const [url, query, visit] = inertia.router.get.mock.calls[0];
        expect([url, query.sort, query.dir]).toEqual(["/clinic/50/payroll-payments", "payment_no", "asc"]);
        act(() => visit.onStart());
        expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    });
});
