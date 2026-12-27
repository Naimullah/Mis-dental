// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import JournalEntryLines from "@/pages/clinic/journal-entries/lines";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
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
const line = { id: 7, account_id: 1, financial_account_id: null, branch_id: 1, debit: "100.0000", credit: "0.0000", description: "Cash", account: "1000 Cash box", financial_account: null, branch: "Main" };
const all = { create: true, update: true, post: true };

function mount(rows: unknown[] = [], props: Record<string, unknown> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = JournalEntryLines as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                entry={{ id: 9, journal_no: "JE-000009", accounting_date: "2026-01-15", currency_code: "AFN", branch_id: null, description: null, status: "draft", legal_entity: "Clinic Ltd" }}
                lines={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                totals={{ debit: "100.0000", credit: "100.0000", difference: "0.0000", count: 2 }}
                filters={{ q: "" }}
                accounts={[{ id: 1, label: "1000 Cash box" }]}
                financialAccounts={[{ id: 4, label: "Entity wide", branch_id: null }, { id: 5, label: "Branch safe", branch_id: 1 }]}
                branches={[{ id: 1, name: "Main" }]}
                can={all}
                {...props}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name) as HTMLButtonElement | undefined;
const click = (element: HTMLElement | undefined) => act(() => element!.click());
const submit = (form: Element) => act(() => { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
const options = (div: HTMLElement, name: string) => [...div.querySelectorAll(`select[name="${name}"] option`)].map((o) => o.textContent);
const choose = (div: HTMLElement, name: string, value: string) =>
    act(() => {
        const select = div.querySelector<HTMLSelectElement>(`select[name="${name}"]`)!;
        select.value = value;
        select.dispatchEvent(new Event("change", { bubbles: true }));
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
});

describe("journal lines page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["No journal lines found."]);
        const source = readFileSync("resources/js/pages/clinic/journal-entries/lines.tsx", "utf8");
        const php = ["JournalEntryLines", "JournalLineRules", "JournalEntries"].map((name) => readFileSync(`app/Services/Finance/${name}.php`, "utf8")).join("\n");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            ...[...php.matchAll(/(?:fail\('[a-z_]+', |return \['[a-z_]+', )'([^']+)'/g)].map((match) => match[1]),
            "Account", "Branch", "Debit", "Credit", "Description", "Actions", "Edit line", "Add line",
        ];
        expect(keys.length).toBeGreaterThan(40);
        for (const key of keys) {
            expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
            expect(lang.messages[key], `${locale}: ${key}`).not.toContain("???");
        }
    });

    it("adds, edits and removes lines and posts a balanced draft", () => {
        const div = mount([line]);
        expect(options(div, "financial_account_id")).toEqual(["None", "Entity wide"]);
        choose(div, "branch_id", "1");
        expect(options(div, "financial_account_id")).toEqual(["None", "Entity wide", "Branch safe"]);
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/journal-entries/9/lines", expect.anything());

        click(button(div, "Edit"));
        expect(div.querySelector<HTMLInputElement>('input[name="debit"]')!.value).toBe("100");
        expect(div.querySelector<HTMLInputElement>('input[name="credit"]')!.value).toBe("");
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.put).toHaveBeenCalledWith("/clinic/50/journal-entries/9/lines/7", expect.anything());

        click(button(div, "Remove"));
        click(button(div, "Remove line"));
        expect(inertia.router.delete).toHaveBeenCalledWith("/clinic/50/journal-entries/9/lines/7", expect.anything());

        click(button(div, "Post"));
        expect(inertia.router.post).toHaveBeenCalledWith("/clinic/50/journal-entries/9/post", {}, expect.anything());
    });

    it("holds posting while unbalanced, is read only when finished and shows errors", () => {
        const unbalanced = mount([line], { totals: { debit: "100.0000", credit: "0.0000", difference: "100.0000", count: 1 } });
        expect(button(unbalanced, "Post")!.disabled).toBe(true);
        expect(unbalanced.querySelector('[role="note"]')).not.toBeNull();

        inertia.errors = { account_id: "Choose an active account of this clinic." };
        const failed = mount([line]);
        expect(failed.textContent).toContain("Choose an active account of this clinic.");

        const posted = mount([line], { can: { create: false, update: false, post: false } });
        for (const name of ["Edit", "Remove", "Post"]) expect(button(posted, name)).toBeUndefined();
        expect(posted.querySelectorAll("form")).toHaveLength(1);
    });
});
