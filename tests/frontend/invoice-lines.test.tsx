// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import InvoiceLines from "@/components/invoice-lines";
import type { InvoiceLine, InvoiceLinesProps } from "@/components/invoice-lines";

const router = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn(), delete: vi.fn() }));

vi.mock("@inertiajs/react", () => ({ router }));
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

const url = "/clinics/1/branches/5/invoices/3/items";
const line = (over: Partial<InvoiceLine> = {}): InvoiceLine => ({
    id: 7,
    procedure_id: null,
    description_snapshot: "پاک‌کاری",
    quantity: "2.0000",
    unit_price_snapshot: "100.0000",
    line_discount_snapshot: "0.0000",
    tax_code_id: 4,
    tax_amount_snapshot: "20.0000",
    line_total_snapshot: "220.0000",
    tax_code: { id: 4, code: "VAT", rate_percent: "10" },
    ...over,
});
const page = (data: InvoiceLine[], over: object = {}) =>
    ({ data, current_page: 1, last_page: 1, per_page: 10, ...over }) as never;
const roots: (() => void)[] = [];

function mount(props: Partial<InvoiceLinesProps> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    roots.push(() => act(() => root.unmount()));
    act(() =>
        root.render(
            <InvoiceLines
                url={url}
                draft
                currency="AFN"
                minorUnits={2}
                lines={page([line()])}
                lineQuery=""
                procedures={[{ id: 11, description: "Filling", fee: "1500.50", performed_at: "2026-12-19 04:00:00" }]}
                taxCodes={[{ id: 4, code: "VAT", description: "Value tax", rate_percent: "10.0000" }]}
                abilities={{ view: true, create: true, update: true }}
                onList={vi.fn()}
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
const choose = (element: HTMLSelectElement, value: string) =>
    act(() => {
        element.value = value;
        element.dispatchEvent(new Event("change", { bubbles: true }));
    });
const editor = (container: HTMLElement) =>
    container.querySelector('input[name="line_discount_snapshot"]')!.closest("form")!;

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

describe("invoice lines", () => {
    it("shows access denied, empty and no-match states", () => {
        expect(mount({ lines: null }).textContent).toContain("You do not have access to invoice lines.");
        expect(mount({ abilities: { view: false, create: false, update: false } }).querySelector("table")).toBeNull();
        expect(mount({ lines: page([]) }).textContent).toContain("No lines yet.");
        expect(mount({ lines: page([]), lineQuery: "x" }).textContent).toContain("No lines match.");
    });

    it("shows amounts in the currency and changes nothing outside a draft or without permission", () => {
        const issued = mount({ draft: false });
        const text = issued.querySelector("tbody")!.textContent;
        expect(text).toContain("220.00 AFN");
        expect(text).toContain("VAT");
        for (const container of [issued, mount({ abilities: { view: true, create: false, update: false } })]) {
            for (const label of ["Add line", "Edit line", "Remove"]) {
                expect(buttons(container, label)).toHaveLength(0);
            }
        }
    });

    it("adds a billed procedure without typed values and a typed line with them", () => {
        const container = mount();
        click(buttons(container, "Add line")[0]);
        submit(editor(container));
        expect(router.post).toHaveBeenLastCalledWith(
            url,
            { description_snapshot: "", quantity: "1", unit_price_snapshot: "", line_discount_snapshot: "", tax_code_id: "" },
            expect.anything(),
        );
        choose(container.querySelector('select[name="procedure_id"]')!, "11");
        expect(container.querySelector('input[name="unit_price_snapshot"]')).toBeNull();
        submit(editor(container));
        expect(router.post).toHaveBeenLastCalledWith(
            url,
            { procedure_id: "11", line_discount_snapshot: "", tax_code_id: "" },
            expect.anything(),
        );
    });

    it("edits with trimmed values, keeps an expired tax code and shows server errors", () => {
        const container = mount({ taxCodes: [] });
        click(buttons(container, "Edit line")[0]);
        expect(container.textContent).toContain("VAT — no longer applies");
        submit(editor(container));
        expect(router.put).toHaveBeenCalledWith(
            `${url}/7`,
            { description_snapshot: "پاک‌کاری", quantity: "2", unit_price_snapshot: "100", line_discount_snapshot: "0", tax_code_id: "4" },
            expect.anything(),
        );
        act(() => router.put.mock.calls[0][2].onError({ quantity: "Bad quantity." }));
        expect(container.textContent).toContain("Bad quantity.");

        const billed = mount({ lines: page([line({ procedure_id: 11 })]) });
        click(buttons(billed, "Edit line")[0]);
        submit(editor(billed));
        expect(router.put).toHaveBeenLastCalledWith(
            `${url}/7`,
            { line_discount_snapshot: "0", tax_code_id: "4" },
            expect.anything(),
        );
    });

    it("removes only after confirmation, and searches and pages", () => {
        const confirm = vi.fn(() => false);
        vi.stubGlobal("confirm", confirm);
        const onList = vi.fn();
        const container = mount({ onList, lineQuery: "fill", lines: page([line()], { last_page: 3, current_page: 2 }) });
        click(buttons(container, "Remove")[0]);
        expect(router.delete).not.toHaveBeenCalled();
        confirm.mockReturnValue(true);
        click(buttons(container, "Remove")[0]);
        expect(router.delete).toHaveBeenCalledWith(`${url}/7`, expect.anything());
        submit(container.querySelector('form[role="search"]')!);
        expect(onList).toHaveBeenLastCalledWith({ items_q: "fill" });
        click(buttons(container, "Next")[0]);
        expect(onList).toHaveBeenLastCalledWith({ items_q: "fill", items_page: 3 });
    });

    const teeth = [
        { id: 3, tooth_name: "Upper right central incisor", dentition_type: "permanent", display_code: "11" },
        { id: 6, tooth_name: "Upper right first molar", dentition_type: "permanent", display_code: "16" },
        { id: 40, tooth_name: "Upper right canine", dentition_type: "primary", display_code: "53" },
    ];
    const both = { view: true, create: true, update: true };
    const boxes = (container: HTMLElement) => [...container.querySelectorAll<HTMLInputElement>('input[name="tooth"]')];

    it("shows line teeth only to those who may view them", () => {
        const data = page([line({ tooth_ids: [6], tooth_codes: ["16"] }), line({ id: 8, tooth_ids: [], tooth_codes: [] })]);
        const seen = mount({ lines: data, toothAbilities: both });
        expect(seen.querySelector("thead")!.textContent).toContain("Teeth");
        expect(seen.querySelectorAll("tbody tr")[0].textContent).toContain("16");
        expect(seen.querySelectorAll("tbody tr")[1].querySelectorAll("td")[1].textContent).toBe("—");
        expect(mount().querySelector("thead")!.textContent).not.toContain("Teeth");
    });

    it("chooses teeth on typed lines only and sends them sorted", () => {
        const container = mount({ toothOptions: teeth, toothAbilities: both });
        click(buttons(container, "Add line")[0]);
        expect(container.textContent).toContain("Primary teeth");
        click(boxes(container)[2]);
        click(boxes(container)[0]);
        submit(editor(container));
        expect(router.post.mock.calls[0][1].tooth_ids).toEqual([3, 40]);

        choose(container.querySelector('select[name="procedure_id"]')!, "11");
        expect(boxes(container)).toHaveLength(0);
        submit(editor(container));
        expect(router.post.mock.calls[1][1]).not.toHaveProperty("tooth_ids");
    });

    it("displays validation on individual teeth and preserves selections while saving", () => {
        const container = mount({ toothOptions: teeth, toothAbilities: both });
        click(buttons(container, "Add line")[0]);
        const first = boxes(container)[0];
        expect(first.getAttribute("aria-label")).toContain(teeth[0].tooth_name);
        click(first);
        submit(editor(container));
        const visit = router.post.mock.calls[0][2];
        act(() => visit.onStart());
        expect(container.querySelector('[role="status"]')?.textContent).toBe("Loading...");
        act(() => {
            visit.onError({ "tooth_ids.0": "Choose teeth from the tooth list." });
            visit.onFinish();
        });
        expect(container.querySelector('[role="status"]')).toBeNull();
        expect(container.textContent).toContain("Choose teeth from the tooth list.");
        expect(first.checked).toBe(true);
    });

    it("omits the chooser for a new line when only removal is allowed", () => {
        const container = mount({ toothOptions: teeth, toothAbilities: { view: true, create: false, update: true } });
        click(buttons(container, "Add line")[0]);
        expect(boxes(container)).toHaveLength(0);
        submit(editor(container));
        expect(router.post.mock.calls[0][1]).not.toHaveProperty("tooth_ids");
    });

    it("preselects the line's teeth and limits changes to the permissions held", () => {
        const data = page([line({ tooth_ids: [6], tooth_codes: ["16"] })]);
        const adder = mount({ lines: data, toothOptions: teeth, toothAbilities: { view: true, create: true, update: false } });
        click(buttons(adder, "Edit line")[0]);
        expect(boxes(adder).map((box) => [box.checked, box.disabled])).toEqual([
            [false, false],
            [true, true],
            [false, false],
        ]);
        submit(editor(adder));
        expect(router.put.mock.calls[0][1].tooth_ids).toEqual([6]);
        act(() => router.put.mock.calls[0][2].onError({ tooth_ids: "Bad teeth." }));
        expect(adder.textContent).toContain("Bad teeth.");

        const remover = mount({ lines: data, toothOptions: teeth, toothAbilities: { view: true, create: false, update: true } });
        click(buttons(remover, "Edit line")[0]);
        expect(boxes(remover).map((box) => box.disabled)).toEqual([true, false, true]);
        click(boxes(remover)[1]);
        submit(editor(remover));
        expect(router.put.mock.calls[1][1].tooth_ids).toEqual([]);

        const viewer = mount({ lines: data, toothAbilities: { view: true, create: false, update: false } });
        click(buttons(viewer, "Edit line")[0]);
        expect(boxes(viewer)).toHaveLength(0);
        submit(editor(viewer));
        expect(router.put.mock.calls[2][1]).not.toHaveProperty("tooth_ids");
    });

    it("has Dari and Pashto strings for every label it uses", () => {
        const source = readFileSync("resources/js/components/invoice-lines.tsx", "utf8");
        const keys = [
            ...[...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]),
            "No lines match.",
            "No lines yet.",
            "Permanent teeth",
            "Primary teeth",
        ];
        expect(keys.length).toBeGreaterThan(25);
        for (const locale of ["fa-AF", "ps-AF"]) {
            const strings = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8")) as Record<string, string>;
            expect(keys.filter((key) => !strings[key])).toEqual([]);
        }
    });
});
