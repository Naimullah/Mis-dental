// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import PayrollPeriods from "@/pages/clinic/payroll-periods/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), visit: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    errors: {} as Record<string, string>,
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: inertia.router,
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: inertia.errors,
        processing: false,
        setData: vi.fn(),
        clearErrors: vi.fn(),
        reset: vi.fn(),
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

const period = (id: number, status: string, deleted_at: string | null = null) => ({
    id,
    status,
    deleted_at,
    legal_entity_id: 1,
    legal_entity: { legal_name: "Clinic Ltd" },
    start_date: "2026-01-01",
    end_date: "2026-01-31",
    payment_due_on: "2026-02-05",
});

function mount(rows: unknown[] = [], abilities = { view: true, create: true, update: true }, entities = [{ id: 1, legal_name: "Clinic Ltd" }]) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = PayrollPeriods as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", status: "all", sort: "start_date", dir: "desc" }}
                periods={{ data: rows, current_page: 1, last_page: 1, from: null, to: null, total: rows.length, per_page: 25, prev_page_url: null, next_page_url: null }}
                legalEntities={entities}
                abilities={abilities}
            />,
        ),
    );
    return div;
}

const button = (div: HTMLElement, name: string) => [...div.querySelectorAll("button")].find((b) => b.textContent === name);
const click = (element: HTMLElement | undefined) => act(() => element!.click());

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
});

describe("payroll periods page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["Payroll periods"]);
        expect(div.textContent).toContain(lang.messages["No payroll periods found."]);
        const source = readFileSync("resources/js/pages/clinic/payroll-periods/index.tsx", "utf8");
        const service = readFileSync("app/Services/Finance/PayrollPeriods.php", "utf8");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            ...[...service.matchAll(/(?:__\(|return )'([A-Z][^']+\.)'/g)].map((match) => match[1]),
            "All", "Open period", "Processing", "Closed", "Archived", "Legal entity", "Start date", "End date", "Payment due on", "Status", "Edit payroll period", "Add payroll period",
        ];
        for (const key of keys) expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
    });

    it("offers only the moves allowed in each state", () => {
        const div = mount([period(1, "open"), period(2, "processing"), period(3, "closed"), period(4, "open", "2026-03-01")]);
        const rows = [...div.querySelectorAll("tbody tr")].map((row) => [...row.querySelectorAll("button")].map((b) => b.textContent));
        expect(rows).toEqual([["Edit", "Start processing", "Archive"], ["Return to open", "Close period"], [], ["Restore"]]);

        click(button(div, "Start processing"));
        expect(inertia.router.visit).toHaveBeenLastCalledWith("/clinic/50/payroll-periods/1/start-processing", expect.objectContaining({ method: "post" }));
        click(button(div, "Archive"));
        expect(inertia.router.visit).toHaveBeenLastCalledWith("/clinic/50/payroll-periods/1", expect.objectContaining({ method: "delete" }));
    });

    it("asks before closing, because closing is final", () => {
        const confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
        vi.stubGlobal("confirm", confirm);
        const div = mount([period(2, "processing")]);
        click(button(div, "Close period"));
        expect(inertia.router.visit).not.toHaveBeenCalled();
        click(button(div, "Close period"));
        expect(inertia.router.visit).toHaveBeenLastCalledWith("/clinic/50/payroll-periods/2/close", expect.anything());
    });

    it("creates, sorts and shows loading and server errors", () => {
        inertia.errors = { start_date: "Payroll periods for a legal entity cannot overlap." };
        const div = mount([period(1, "open")]);
        expect(div.textContent).toContain("Payroll periods for a legal entity cannot overlap.");
        act(() => div.querySelectorAll("form")[1].dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        expect(inertia.post).toHaveBeenCalledWith("/clinic/50/payroll-periods", expect.anything());

        click(button(div, "Payment due on"));
        const [url, query, options] = inertia.router.get.mock.calls[0];
        expect([url, query.sort, query.dir]).toEqual(["/clinic/50/payroll-periods", "payment_due_on", "asc"]);
        act(() => options.onStart());
        expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    });

    it("hides writes without permission and blocks saving without a registered entity", () => {
        const readOnly = mount([period(1, "open")], { view: true, create: false, update: false });
        expect(button(readOnly, "Add payroll period")).toBeUndefined();
        expect(button(readOnly, "Edit")).toBeUndefined();
        expect(readOnly.querySelectorAll("form")).toHaveLength(1);

        const empty = mount([], { view: true, create: true, update: true }, []);
        expect(empty.textContent).toContain("No registered legal entity is available.");
        expect(button(empty, "Save")?.disabled).toBe(true);
    });
});
