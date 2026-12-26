// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import RecurringExpenses from "@/pages/clinic/recurring-expenses/index";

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
const admin = { view: [1], create: [1], update: [1], viewClinic: true, createClinic: true, updateClinic: true };
const viewer = { view: [1], create: [], update: [], viewClinic: false, createClinic: false, updateClinic: false };
const expense = (id: number, extra: Record<string, unknown> = {}) => ({
    id, branch_id: 1, category_id: 5, title: `Rent ${id}`, expected_amount: "60000.0000", currency_code: "AFN", frequency: "monthly",
    starts_on: "2026-01-01", next_due_on: "2026-02-01", is_active: true, archived: false, can_update: true, ...extra,
});

function mount(rows: unknown[] = [], access = admin) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = RecurringExpenses as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", branch: "all", category: 0, frequency: "all", state: "all", sort: "next_due_on", dir: "asc" }}
                expenses={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                branches={[{ id: 1, name: "Main", currency_code: "AFN" }]}
                categories={[{ id: 5, name: "Rent", is_active: true }, { id: 6, name: "Old", is_active: false }]}
                currencies={["AFN", "USD"]}
                defaultCurrency="AFN"
                access={access}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name);
const click = (element: HTMLElement | undefined) => act(() => element!.click());
const submit = (form: Element) => act(() => { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
const options = (div: HTMLElement, name: string) => [...div.querySelectorAll(`select[name="${name}"] option`)].map((o) => o.textContent);

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
});

describe("recurring expenses page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["No recurring expenses found."]);
        const source = readFileSync("resources/js/pages/clinic/recurring-expenses/index.tsx", "utf8");
        const php = readFileSync("app/Services/Finance/RecurringExpenses.php", "utf8");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            ...[...php.matchAll(/fail\('[a-z_]+', '([^']+)'/g)].map((match) => match[1]),
            "Weekly", "Monthly", "Quarterly", "Yearly", "All", "Active", "Paused", "Archived", "Title", "Next due date", "Edit recurring expense", "Add recurring expense",
        ];
        expect(keys.length).toBeGreaterThan(30);
        for (const key of keys) expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
    });

    it("creates, edits, archives and restores", () => {
        const div = mount([expense(1), expense(2, { archived: true })]);
        expect(div.textContent).toContain("60000.00 AFN");
        expect(options(div, "category_id")).not.toContain("Old");
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/recurring-expenses", expect.anything());

        click(button(div, "Edit"));
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.put).toHaveBeenCalledWith("/clinic/50/recurring-expenses/1", expect.anything());

        click(button(div, "Archive"));
        expect(inertia.router.visit).toHaveBeenLastCalledWith("/clinic/50/recurring-expenses/1", expect.objectContaining({ method: "delete" }));
        click(button(div, "Restore"));
        expect(inertia.router.visit).toHaveBeenLastCalledWith("/clinic/50/recurring-expenses/2/restore", expect.objectContaining({ method: "post" }));
    });

    it("sorts, shows loading and errors", () => {
        inertia.errors = { title: "This branch already has a recurring expense with that title." };
        const div = mount([expense(1)]);
        expect(div.textContent).toContain("This branch already has a recurring expense with that title.");
        click(button(div, "Next due date"));
        const [url, query, visit] = inertia.router.get.mock.calls[0];
        expect([url, query.sort, query.dir]).toEqual(["/clinic/50/recurring-expenses", "next_due_on", "desc"]);
        act(() => visit.onStart());
        expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    });

    it("offers the whole clinic only to those allowed and is read only for viewers", () => {
        expect(options(mount(), "branch_id")).toEqual(["Whole clinic", "Main"]);
        expect(options(mount([], { ...admin, createClinic: false }), "branch_id")).toEqual(["Main"]);
        const div = mount([expense(1, { can_update: false })], viewer);
        expect(button(div, "Edit")).toBeUndefined();
        expect(button(div, "Add recurring expense")).toBeUndefined();
        expect(div.querySelectorAll("form")).toHaveLength(1);
    });
});
