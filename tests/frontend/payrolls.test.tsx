// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import Payrolls from "@/pages/clinic/payrolls/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), visit: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    errors: {} as Record<string, string>,
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children, ...props }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...props}>{children}</a>
    ),
    router: inertia.router,
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: inertia.errors,
        processing: false,
        setData: vi.fn(),
        clearErrors: vi.fn(),
        reset: vi.fn(),
        transform: vi.fn(),
        post: inertia.post,
        put: inertia.put,
    }),
}));

const lang = vi.hoisted(() => ({
    messages: {} as Record<string, string>,
    direction: "ltr",
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        direction: lang.direction,
        t: (key: string) => lang.messages[key] ?? key,
    }),
}));

const roots: (() => void)[] = [];
const all = { view: true, view_sensitive: true, create: true, update: true, approve: true, pay: true, reverse: true, lines: true };

const payroll = (id: number, status: string) => ({
    id,
    status,
    currency_code: "AFN",
    employee_no: `E-${id}`,
    first_name: "Test",
    last_name: "Person",
    start_date: "2026-01-01",
    end_date: "2026-01-31",
    gross_snapshot: "1000.0000",
    deduction_snapshot: "10.0000",
    net_snapshot: "990.0000",
});

function mount(rows: unknown[] = [], abilities = all, periodStatus = "processing") {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = Payrolls as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", status: "all", period: 0, sort: "start_date", dir: "desc" }}
                payrolls={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                periods={[{ id: 7, start_date: "2026-01-01", end_date: "2026-01-31", status: periodStatus, legal_name: "Clinic Ltd" }]}
                employees={[{ id: 3, employee_no: "E-3", first_name: "Test", last_name: "Person" }]}
                abilities={abilities}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name);
const click = (element: HTMLElement | undefined) => act(() => element!.click());
const submit = (form: Element) => act(() => { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
});

describe("payrolls page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["Payrolls"]);
        expect(div.textContent).toContain(lang.messages["No payrolls found."]);
        const source = readFileSync("resources/js/pages/clinic/payrolls/index.tsx", "utf8");
        const php = ["Payrolls", "PayrollAmounts", "PayrollPeriods", "PayrollItems"].map((file) => readFileSync(`app/Services/Finance/${file}.php`, "utf8")).join("\n");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            ...[...php.matchAll(/(?:__\(|return |fail\('[a-z_]+', )'([A-Z][^']+\.)'/g)].map((match) => match[1]),
            "All", "Draft", "Approved", "Paid", "Reversed", "Gross pay", "Deduction", "Net pay", "Mark paid", "Void", "Reverse", "Employee", "Period", "Add payroll", "Lines", "Recalculate",
        ];
        expect(keys.length).toBeGreaterThan(50);
        for (const key of keys) expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
    });

    it("offers only the moves allowed in each state", () => {
        const div = mount([payroll(1, "draft"), payroll(2, "approved"), payroll(3, "paid"), payroll(4, "reversed")]);
        const rows = [...div.querySelectorAll("tbody tr")].map((row) => [...row.querySelectorAll("button")].map((b) => b.textContent));
        expect(rows).toEqual([["Recalculate", "Approve", "Void"], ["Mark paid", "Reverse"], ["Reverse"], []]);

        expect(div.textContent).toContain("990.00 AFN");

        click(button(div, "Approve"));
        expect(inertia.router.visit).toHaveBeenLastCalledWith("/clinic/50/payrolls/1/approve", expect.objectContaining({ method: "post" }));
    });

    it("asks for a reason or reference before voiding, paying and reversing", () => {
        const div = mount([payroll(1, "draft"), payroll(2, "approved"), payroll(3, "paid")]);
        const inputs = () => [...div.querySelectorAll("form[aria-label] input")].map((input) => input.getAttribute("name"));

        click(button(div, "Void"));
        expect(inputs()).toEqual(["reason"]);
        submit(div.querySelector("form[aria-label]")!);
        expect(inertia.post).toHaveBeenLastCalledWith("/clinic/50/payrolls/1/void", expect.anything());

        click(button(div, "Mark paid"));
        expect(inputs()).toEqual(["reference"]);
        expect(div.textContent).toContain("No money is moved.");
        submit(div.querySelector("form[aria-label]")!);
        expect(inertia.post).toHaveBeenLastCalledWith("/clinic/50/payrolls/2/pay", expect.anything());

        click([...div.querySelectorAll("tbody tr")][2].querySelector("button")!);
        expect(inputs()).toEqual(["reason", "reference"]);
    });

    it("creates, sorts, shows loading and errors", () => {
        inertia.errors = { employee_id: "This employee already has a payroll for this period." };
        const div = mount([payroll(1, "draft")]);
        expect(div.textContent).toContain("This employee already has a payroll for this period.");
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/payrolls", expect.anything());
        click(button(div, "Recalculate"));
        expect(inertia.router.visit).toHaveBeenLastCalledWith("/clinic/50/payrolls/1", expect.objectContaining({ method: "put" }));
        expect(div.querySelector('a[href="/clinic/50/payrolls/1/items"]')?.textContent).toBe("Lines");

        click(button(div, "Employee"));
        const [url, query, options] = inertia.router.get.mock.calls[0];
        expect([url, query.sort, query.dir]).toEqual(["/clinic/50/payrolls", "employee_no", "asc"]);
        act(() => options.onStart());
        expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    });

    it("hides amounts and writes without the sensitive permission", () => {
        const none = { view: true, view_sensitive: false, create: false, update: false, approve: false, pay: false, reverse: false, lines: false };
        const div = mount([payroll(1, "draft")], none);
        expect(div.textContent).not.toContain("990.00");
        expect(div.textContent).not.toContain("Net pay");
        expect(button(div, "Add payroll")).toBeUndefined();
        expect(div.querySelectorAll("form")).toHaveLength(1);
    });

    it("cannot save when no period is being processed", () => {
        const div = mount([], all, "open");
        expect(div.textContent).toContain("No payroll period is being processed.");
        expect(button(div, "Save")?.disabled).toBe(true);
    });
});
