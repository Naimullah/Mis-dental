// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import Invoices from "@/pages/clinic/invoices/index";
import type { InvoiceDetail, InvoiceRow } from "@/pages/clinic/invoices/index";

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), patch: vi.fn(), reload: vi.fn() }));
const form = vi.hoisted(() => ({
    data: { patient_id: "", currency_code: "AFN", due_date: "", notes: "" },
    errors: {} as Record<string, string>,
    processing: false,
    setData: vi.fn(),
    clearErrors: vi.fn(),
    transform: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
}));

vi.mock("@inertiajs/react", () => ({ Head: () => null, router, useForm: () => form }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        t: (message: string, values?: Record<string, string | number>) =>
            Object.entries(values ?? {}).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
        direction: "rtl",
    }),
}));

const base = "/clinics/1/branches/5/invoices";
const row = (over: Partial<InvoiceRow> = {}): InvoiceRow => ({
    id: 1,
    patient: { id: 9, patient_no: "PT-000001", first_name: "احمد", last_name: "Demo" },
    invoice_no: null,
    issue_date: null,
    due_date: null,
    currency_code: "AFN",
    status: "draft",
    grand_total_snapshot: "0.0000",
    ...over,
});
const detail = (over: Partial<InvoiceDetail> = {}): InvoiceDetail => ({
    ...row(),
    subtotal_snapshot: "100.0000",
    discount_total_snapshot: "0.0000",
    tax_total_snapshot: "0.0000",
    grand_total_snapshot: "100.0000",
    notes: "A note",
    events: [{ id: 1, from_status: null, to_status: "draft", occurred_at: "2026-12-20T04:00:00.000000Z", reason: null }],
    ...over,
});
const all = { create: true, update: true, issue: true, void: true };
const roots: (() => void)[] = [];

function mount(props: Partial<React.ComponentProps<typeof Invoices>> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    roots.push(() => act(() => root.unmount()));
    act(() =>
        root.render(
            <Invoices
                branch={{ id: 5, name: "Main branch", currency_code: "USD" }}
                invoices={
                    {
                        data: [row(), row({ id: 2, invoice_no: "INV-2026-000002", status: "issued", issue_date: "2026-12-21T00:00:00.000000Z", grand_total_snapshot: "50.5000" })],
                        current_page: 1,
                        last_page: 2,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                statuses={["draft", "issued", "partly_paid", "paid", "void", "credited"]}
                currencies={["AFN", "USD"]}
                minorUnits={{ AFN: 2, USD: 2 }}
                selected={null}
                patients={[{ id: 9, patient_no: "PT-000001", name: "احمد Demo" }]}
                patientQuery=""
                canCreate
                abilities={all}
                base={base}
                {...props}
            />,
        ),
    );

    return container;
}

const buttons = (container: HTMLElement, text: string) =>
    [...container.querySelectorAll("button")].filter((b) => b.textContent === text);
const click = (element: Element) =>
    act(() => {
        element.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    });
const submit = (element: Element) =>
    act(() => {
        element.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    form.errors = {};
});

describe("invoices page", () => {
    it("lists invoices right to left with dates, currency decimals and status", () => {
        const container = mount();
        expect(container.querySelector("main")?.getAttribute("dir")).toBe("rtl");
        const rows = [...container.querySelectorAll("tbody tr")].map((r) => r.textContent ?? "");
        expect(rows).toHaveLength(2);
        expect(rows[0]).toContain("Draft");
        expect(rows[0]).toContain("0.00 AFN");
        expect(rows[1]).toContain("INV-2026-000002");
        expect(rows[1]).toContain("2026-12-21");
        expect(rows[1]).not.toContain("00:00");
        expect(rows[1]).toContain("50.50 AFN");
        click(buttons(container, "Open")[1]);
        expect(router.get).toHaveBeenCalledWith(base, { page: 1, invoice: 2 }, expect.anything());
    });

    it("shows the empty state and hides what the user may not do", () => {
        const none = { create: false, update: false, issue: false, void: false };
        const container = mount({
            invoices: { data: [], current_page: 1, last_page: 1, per_page: 25 } as never,
            abilities: none,
            canCreate: false,
            selected: detail(),
        });
        expect(container.textContent).toContain("No invoices found.");
        for (const label of ["New invoice", "Edit", "Issue invoice", "Void invoice"]) {
            expect(buttons(container, label)).toHaveLength(0);
        }
        expect(container.textContent).not.toContain("registered legal entity");

        const blocked = mount({ canCreate: false });
        expect(blocked.textContent).toContain("This branch has no registered legal entity for invoices.");
    });

    it("creates a draft in the branch currency, searches patients and shows server errors", () => {
        form.errors = { patient_id: "Select a patient of this branch." };
        const container = mount();
        click(buttons(container, "New invoice")[0]);
        expect(form.setData).toHaveBeenCalledWith({ patient_id: "", currency_code: "USD", due_date: "", notes: "" });
        expect(container.textContent).toContain("Select a patient of this branch.");
        expect(container.querySelector('input[name="grand_total_snapshot"]')).toBeNull();
        click(buttons(container.querySelector("form")!, "Search")[0]);
        expect(router.reload).toHaveBeenCalledWith({ only: ["patients", "patientQuery"], data: { patient_q: "" } });
        submit(container.querySelector("form")!);
        expect(form.post).toHaveBeenCalledWith(base, expect.anything());
    });

    it("edits a draft without patient or currency", () => {
        const container = mount({ selected: detail({ due_date: "2026-12-31T00:00:00.000000Z" }) });
        click(buttons(container, "Edit")[0]);
        expect(form.setData).toHaveBeenCalledWith({ patient_id: "", currency_code: "AFN", due_date: "2026-12-31", notes: "A note" });
        const editor = container.querySelector("form")!;
        expect(editor.querySelector('select[name="patient_id"]')).toBeNull();
        submit(editor);
        expect(form.put).toHaveBeenCalledWith(`${base}/1`, expect.anything());
    });

    it("issues only after confirmation and only with a total", () => {
        const confirm = vi.fn(() => false);
        vi.stubGlobal("confirm", confirm);
        const container = mount({ selected: detail() });
        click(buttons(container, "Issue invoice")[0]);
        expect(router.post).not.toHaveBeenCalled();
        confirm.mockReturnValue(true);
        click(buttons(container, "Issue invoice")[0]);
        expect(router.post).toHaveBeenCalledWith(`${base}/1/issue`, {}, expect.anything());

        const zero = mount({ selected: detail({ grand_total_snapshot: "0.0000" }) });
        expect(buttons(zero, "Issue invoice")[0].disabled).toBe(true);
        expect(zero.textContent).toContain("An invoice with a zero total cannot be issued.");
    });

    it("voids with a reason, and offers only the actions the state allows", () => {
        const issued = mount({ selected: detail({ status: "issued", invoice_no: "INV-1" }) });
        expect(buttons(issued, "Edit")).toHaveLength(0);
        expect(buttons(issued, "Issue invoice")).toHaveLength(0);
        click(buttons(issued, "Void invoice")[0]);
        const reason = issued.querySelector<HTMLInputElement>('input[name="reason"]')!;
        submit(reason.closest("form")!);
        expect(router.patch).toHaveBeenCalledWith(`${base}/1/void`, { reason: "" }, expect.anything());

        for (const status of ["partly_paid", "paid", "void", "credited"]) {
            const closed = mount({ selected: detail({ status, invoice_no: "INV-1" }) });
            expect(buttons(closed, "Void invoice")).toHaveLength(0);
        }
    });

    it("has Dari and Pashto strings for every label it uses", () => {
        const source = readFileSync("resources/js/pages/clinic/invoices/index.tsx", "utf8");
        const keys = [...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]);
        expect(keys.length).toBeGreaterThan(40);
        for (const locale of ["fa-AF", "ps-AF"]) {
            const strings = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8")) as Record<string, string>;
            expect(keys.filter((key) => !strings[key])).toEqual([]);
        }
    });
});
