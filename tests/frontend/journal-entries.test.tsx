// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import JournalEntries from "@/pages/clinic/journal-entries/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), post: vi.fn() },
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
const admin = { create: { branches: [1], whole: true }, update: { branches: [1], whole: true }, viewWhole: true };
const viewer = { create: { branches: [], whole: false }, update: { branches: [], whole: false }, viewWhole: false };
const entry = (id: number, extra: Record<string, unknown> = {}) => ({
    id, legal_entity_id: 3, branch_id: 1, journal_no: `JE-00000${id}`, accounting_date: "2026-01-15", currency_code: "AFN", description: "Opening",
    status: "draft", can_update: true, can_post: true, can_reverse: true, ...extra,
});

function mount(rows: unknown[] = [], access: unknown = admin) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = JournalEntries as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", entity: 0, branch: "all", status: "all", sort: "accounting_date", dir: "desc" }}
                entries={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 20, prev_page_url: null, next_page_url: null }}
                entities={[{ id: 3, legal_name: "Clinic Ltd", registration_status: "registered" }, { id: 4, legal_name: "Old Ltd", registration_status: "inactive" }]}
                branches={[{ id: 1, name: "Main", legal_entity_id: 3, currency_code: "AFN" }]}
                currencies={["AFN", "USD"]}
                defaultCurrency="AFN"
                access={access}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name) as HTMLButtonElement | undefined;
const click = (element: HTMLElement | undefined) => act(() => element!.click());
const submit = (form: Element) => act(() => { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
const options = (div: HTMLElement, name: string) => [...div.querySelectorAll(`select[name="${name}"] option`)].map((o) => o.textContent);
const type = (input: HTMLInputElement, value: string) =>
    act(() => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(input, value);
        input.dispatchEvent(new Event("input", { bubbles: true }));
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
});

describe("journal entries page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["No journal entries found."]);
        const source = readFileSync("resources/js/pages/clinic/journal-entries/index.tsx", "utf8");
        const php = readFileSync("app/Services/Finance/JournalEntries.php", "utf8");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            ...[...php.matchAll(/fail\('[a-z_]+', '([^']+)'/g)].map((match) => match[1]),
            "Draft", "Posted", "Reversed", "Number", "Date", "Edit journal entry", "Add journal entry",
        ];
        expect(keys.length).toBeGreaterThan(40);
        for (const key of keys) {
            expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
            expect(lang.messages[key], `${locale}: ${key}`).not.toContain("???");
        }
    });

    it("creates, edits, posts and voids a draft", () => {
        const div = mount([entry(1)]);
        expect(options(div, "legal_entity_id")).not.toContain("Old Ltd");
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/journal-entries", expect.anything());
        click(button(div, "Post"));
        expect(inertia.router.post).toHaveBeenCalledWith("/clinic/50/journal-entries/1/post", {}, expect.anything());
        expect(button(div, "Reverse")).toBeUndefined();

        click(button(div, "Edit"));
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.put).toHaveBeenCalledWith("/clinic/50/journal-entries/1", expect.anything());

        click(button(div, "Void"));
        type(div.querySelector<HTMLInputElement>('input[name="reason"]')!, "Twice");
        submit(div.querySelectorAll("form")[1]);
        expect(inertia.router.post).toHaveBeenCalledWith("/clinic/50/journal-entries/1/void", { reason: "Twice" }, expect.anything());
    });

    it("locks finished entries and is read only for viewers", () => {
        const posted = mount([entry(2, { status: "posted" })]);
        expect(button(posted, "Edit")).toBeUndefined();
        click(button(posted, "Reverse"));
        type(posted.querySelector<HTMLInputElement>('input[name="reversal_date"]')!, "2026-02-01");
        type(posted.querySelector<HTMLInputElement>('input[name="reason"]')!, "Wrong");
        submit(posted.querySelectorAll("form")[1]);
        expect(inertia.router.post).toHaveBeenLastCalledWith("/clinic/50/journal-entries/2/reverse", { reason: "Wrong", accounting_date: "2026-02-01" }, expect.anything());

        const linked = mount([entry(4, { can_lines: true })]);
        click(button(linked, "Lines"));
        expect(inertia.router.get).toHaveBeenLastCalledWith("/clinic/50/journal-entries/4/lines");

        const div = mount([entry(3, { can_update: false, can_post: false, can_reverse: false })], viewer);
        for (const name of ["Edit", "Post", "Void", "Add journal entry"]) expect(button(div, name)).toBeUndefined();
        expect(div.querySelectorAll("form")).toHaveLength(1);
    });

    it("sorts and shows loading and errors", () => {
        inertia.errors = { branch_id: "Choose a branch of the selected legal entity." };
        const div = mount([entry(1)]);
        expect(div.textContent).toContain("Choose a branch of the selected legal entity.");
        click(button(div, "Number"));
        const [url, query, visit] = inertia.router.get.mock.calls[0];
        expect([url, query.sort, query.dir]).toEqual(["/clinic/50/journal-entries", "journal_no", "asc"]);
        act(() => visit.onStart());
        expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    });
});
