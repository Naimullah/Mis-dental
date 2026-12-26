// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import PayrollAllocations from "@/pages/clinic/payroll-allocations/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn() },
    put: vi.fn(),
    delete: vi.fn(),
    sent: undefined as unknown,
    errors: {} as Record<string, string>,
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: inertia.router,
    useForm: () => ({
        errors: inertia.errors,
        processing: false,
        clearErrors: vi.fn(),
        transform: (shape: () => unknown) => { inertia.sent = shape(); },
        put: inertia.put,
        delete: inertia.delete,
    }),
}));

const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "ltr" }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const roots: (() => void)[] = [];
const payroll = (extra: Record<string, unknown> = {}) => ({
    id: 7, status: "draft", currency_code: "AFN", employee_no: "E-1", name: "Test Person", start_date: "2026-01-01", end_date: "2026-01-31",
    gross: "1000.00", net: "900.00", allocated: false, hidden: 0, shares: [], eligible: [1, 2], can_edit: true, ...extra,
});

function mount(rows: unknown[] = []) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = PayrollAllocations as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", period: 0, branch: 0, state: "all", sort: "start_date", dir: "desc" }}
                payrolls={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                branches={[{ id: 1, name: "Main" }, { id: 2, name: "Two" }]}
                periods={[]}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name);
const click = (element: HTMLElement | undefined) => act(() => element!.click());
const type = (input: HTMLInputElement, value: string) =>
    act(() => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(input, value);
        input.dispatchEvent(new Event("input", { bubbles: true }));
    });
const share = (div: HTMLElement, id: number) => div.querySelector<HTMLInputElement>(`input[name="share-${id}"]`)!;

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
});

describe("payroll allocations page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["No payrolls found."]);
        const source = readFileSync("resources/js/pages/clinic/payroll-allocations/index.tsx", "utf8");
        const php = readFileSync("app/Services/Finance/PayrollBranchAllocations.php", "utf8");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            ...[...php.matchAll(/fail\('[a-z_]+', '([^']+)'/g)].map((match) => match[1]),
            "Draft", "Approved", "Paid", "Reversed", "All", "Allocated", "Unallocated", "Employee", "Period", "Edit",
        ];
        expect(keys.length).toBeGreaterThan(30);
        for (const key of keys) {
            expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
            expect(lang.messages[key], `${locale}: ${key}`).not.toContain("???");
        }
    });

    it("saves only a split that totals exactly 100", () => {
        const div = mount([payroll()]);
        click(button(div, "Allocate"));
        type(share(div, 1), "33.33333");
        type(share(div, 2), "66.66666");
        expect((button(div, "Save") as HTMLButtonElement).disabled).toBe(true);
        type(share(div, 2), "66.66667");
        expect(div.textContent).toContain("100%");
        act(() => { div.querySelectorAll("form")[1].dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
        expect(inertia.sent).toEqual({ shares: [{ branch_id: 1, share_percent: "33.33333" }, { branch_id: 2, share_percent: "66.66667" }] });
        expect(inertia.put).toHaveBeenCalledWith("/clinic/50/payroll-allocations/7", expect.anything());
    });

    it("shows shares, clears a draft split and locks the others", () => {
        const shares = [{ branch_id: 1, share_percent: "100", gross: "1000.00", net: "900.00" }];
        const div = mount([payroll({ allocated: true, shares })]);
        expect(div.textContent).toContain("Main: 100%");
        click(button(div, "Clear"));
        expect(inertia.delete).toHaveBeenCalledWith("/clinic/50/payroll-allocations/7", expect.anything());
        const locked = mount([payroll({ status: "approved", allocated: true, shares, hidden: 1, can_edit: false, eligible: [] })]);
        expect(button(locked, "Edit")).toBeUndefined();
        expect(locked.textContent).toContain("Other branches are hidden.");
    });

    it("sorts and shows loading", () => {
        const div = mount([payroll()]);
        click(button(div, "Employee"));
        const [url, query, visit] = inertia.router.get.mock.calls[0];
        expect([url, query.sort, query.dir]).toEqual(["/clinic/50/payroll-allocations", "employee_no", "asc"]);
        act(() => visit.onStart());
        expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    });
});
