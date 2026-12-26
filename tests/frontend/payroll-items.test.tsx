// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import PayrollItems from "@/pages/clinic/payrolls/items";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), visit: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    errors: {} as Record<string, string>,
}));
vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");
    return {
        Head: () => null,
        Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
        router: inertia.router,
        useForm: (initial: Record<string, unknown>) => {
            const [data, set] = useState(initial);
            return {
                data,
                errors: inertia.errors,
                processing: false,
                setData: (key: string | Record<string, unknown>, value?: unknown) =>
                    set((now) => (typeof key === "string" ? { ...now, [key]: value } : key)),
                clearErrors: vi.fn(),
                reset: vi.fn(),
                transform: vi.fn(),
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
const all = { view: true, create: true, update: true };
const line = (id: number, item_type: string) => ({ id, item_type, description: `Note ${id}`, amount: "100.0000", commission_entry_id: item_type === "commission" ? 4 : null });

function mount(rows: unknown[] = [], abilities = all, editable = true) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = PayrollItems as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                payroll={{ id: 7, status: editable ? "draft" : "approved", employee_no: "E-3", first_name: "Test", last_name: "Person", start_date: "2026-01-01", end_date: "2026-01-31", currency_code: "AFN", gross_snapshot: "1100.0000", deduction_snapshot: "100.0000", net_snapshot: "1000.0000" }}
                filters={{ q: "", type: "all", sort: "id", dir: "asc" }}
                items={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                commissions={[{ id: 4, accrued_on: "2026-01-05", earned_amount: 0.71 }]}
                abilities={abilities}
                editable={editable}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name);
const click = (element: HTMLElement | undefined) => act(() => element!.click());
const submit = (form: Element) => act(() => { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
const choose = (select: HTMLSelectElement, value: string) => act(() => { select.value = value; select.dispatchEvent(new Event("change", { bubbles: true })); });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
});

describe("payroll lines page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["No payroll lines found."]);
        const source = readFileSync("resources/js/pages/clinic/payrolls/items.tsx", "utf8");
        const php = ["PayrollItems", "PayrollAmounts", "DoctorCommissionService", "Payrolls"].map((file) => readFileSync(`app/Services/Finance/${file}.php`, "utf8")).join("\n");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            ...[...php.matchAll(/(?:__\(|return |fail\('[a-z_]+', )'([A-Z][^']+\.)'/g)].map((match) => match[1]),
            "Allowance", "Overtime", "Bonus", "Commission", "Deduction", "Draft", "Gross pay", "Net pay", "Reason", "Description", "Add line", "Edit line",
        ];
        expect(keys.length).toBeGreaterThan(40);
        for (const key of keys) expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
    });

    it("shows the totals and adds an amount or a commission", () => {
        const div = mount();
        expect(div.textContent).toContain("1000.00 AFN");
        const form = () => div.querySelectorAll("form")[1];
        submit(form());
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/payrolls/7/items", expect.anything());
        expect(form().querySelector('input[name="amount"]')).not.toBeNull();

        choose(form().querySelector('select[name="item_type"]')!, "commission");
        expect(form().querySelector('input[name="amount"]')).toBeNull();
        expect(form().querySelector('select[name="commission_entry_id"]')?.textContent).toContain("0.71 AFN");

        choose(form().querySelector('select[name="item_type"]')!, "deduction");
        expect(form().querySelector<HTMLInputElement>('input[name="description"]')?.required).toBe(true);
    });

    it("edits a line and asks before removing it", () => {
        const div = mount([line(1, "bonus"), line(2, "commission")]);
        click(button(div, "Edit"));
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.put).toHaveBeenCalledWith("/clinic/50/payrolls/7/items/1", expect.anything());
        expect([...div.querySelectorAll('select[name="item_type"] option')].map((o) => o.getAttribute("value"))).not.toContain("commission");

        click(button(div, "Remove"));
        expect(inertia.router.visit).not.toHaveBeenCalled();
        click(button(div, "Confirm removal"));
        expect(inertia.router.visit).toHaveBeenCalledWith("/clinic/50/payrolls/7/items/1", expect.objectContaining({ method: "delete" }));
    });

    it("sorts, shows loading and errors", () => {
        inertia.errors = { amount: "Enter an amount greater than zero." };
        const div = mount([line(1, "bonus")]);
        expect(div.textContent).toContain("Enter an amount greater than zero.");
        click(button(div, "Type"));
        const [url, query, options] = inertia.router.get.mock.calls[0];
        expect([url, query.sort, query.dir]).toEqual(["/clinic/50/payrolls/7/items", "item_type", "asc"]);
        act(() => options.onStart());
        expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    });

    it("is read only after the draft and without write permissions", () => {
        for (const div of [mount([line(1, "bonus")], all, false), mount([line(1, "bonus")], { view: true, create: false, update: false })]) {
            expect(button(div, "Edit")).toBeUndefined();
            expect(button(div, "Remove")).toBeUndefined();
            expect(div.querySelectorAll("form")).toHaveLength(1);
        }
    });
});
