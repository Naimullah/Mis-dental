// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import DoctorCommissions from "@/pages/clinic/doctor-commission-entries/index";

const inertia = vi.hoisted(() => ({ router: { get: vi.fn(), post: vi.fn() } }));
vi.mock("@inertiajs/react", () => ({ Head: () => null, router: inertia.router }));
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

type Props = ComponentProps<typeof DoctorCommissions>;
type Status = Props["entries"]["data"][number]["status"];
const url = "/clinics/1/branches/2/doctor-commission-entries";
const entry = (status: Status, id = 5) => ({
    id,
    accrued_on: "2026-12-26",
    first_name: "Ahmad",
    last_name: "Karimi",
    invoice_no: "INV-1",
    receipt_no: "RC-1",
    procedure_id: null,
    contract_id: 3,
    payment_allocation_id: 4,
    basis_amount: "100.0000",
    rate_percent: "30.00000",
    earned_amount: "30.0000",
    currency_code: "AFN",
    status,
});
const all = { view: true, create: true, update: true, approve: true, pay: true, reverse: true };
const props = (changes: Partial<Props> = {}): Props => ({
    url,
    branchName: "Main",
    filters: {},
    can: all,
    entries: { data: [entry("accrued")], current_page: 1, last_page: 1 },
    allocations: [],
    contracts: [],
    ...changes,
});

const roots: (() => void)[] = [];
function render(value: Props) {
    const node = document.body.appendChild(document.createElement("div"));
    const root = createRoot(node);
    act(() => root.render(<DoctorCommissions {...value} />));
    roots.push(() => {
        act(() => root.unmount());
        node.remove();
    });

    return node;
}
const buttons = (node: ParentNode) =>
    [...node.querySelectorAll("button")].map((button) => button.textContent?.trim());
const click = (node: ParentNode, label: string) =>
    act(() => {
        [...node.querySelectorAll("button")]
            .find((button) => button.textContent?.trim() === label)!
            .click();
    });

afterEach(() => {
    roots.splice(0).forEach((done) => done());
    lang.messages = {};
    lang.direction = "ltr";
    vi.clearAllMocks();
});

describe("Doctor commissions", () => {
    it("shows unmatched charges without an accrue action", () => {
        const node = render(props({ allocations: [{ id: 32, invoice_no: "INV-32", receipt_no: "R-1",
            amount: "20", currency_code: "AFN", replaces_id: null, contract_id: null }] }));
        expect(node.textContent).toContain("Charge requires commission review.");
        expect(node.textContent).toContain("INV-32");
        expect(node.querySelector("[name=contract_id]")).toBeNull();
        expect(buttons(node)).not.toContain("Accrue");
    });

    it("offers only the actions that the state and the user allow", () => {
        const expected: [Status, string[]][] = [
            ["accrued", ["Approve", "Reverse"]],
            ["approved", ["Mark paid", "Reverse"]],
            ["paid", ["Reverse"]],
            ["reversed", []],
        ];
        for (const [status, actions] of expected) {
            const node = render(
                props({ entries: { data: [entry(status)], current_page: 1, last_page: 1 } }),
            );
            const cell = node.querySelector("tbody tr td:last-child")!;
            expect(buttons(cell)).toEqual(actions);
        }

        const readOnly = render(props({ can: { ...all, update: false, create: false } }));
        expect(buttons(readOnly.querySelector("tbody tr td:last-child")!)).toEqual([]);
        expect(readOnly.textContent).not.toContain("Accrue commission");
    });

    it("shows the empty, unavailable and denied states", () => {
        const empty = render(props({ entries: { data: [], current_page: 1, last_page: 1 } }));
        expect(empty.textContent).toContain("No commission entries found.");
        expect(empty.textContent).toContain(
            "An available allocation and an approved contract are required.",
        );

        const denied = render(props({ can: { ...all, view: false } }));
        expect(denied.querySelector('[role="alert"]')?.textContent).toBe(
            "Commission access denied.",
        );
        expect(denied.querySelector("table")).toBeNull();
    });

    it("asks for a reason and a recovery reference before reversing a paid entry", () => {
        const node = render(
            props({ entries: { data: [entry("paid")], current_page: 1, last_page: 1 } }),
        );
        click(node, "Reverse");
        const dialog = document.querySelector('[role="dialog"]')!;
        const reason = dialog.querySelector<HTMLInputElement>('input[name="reason"]')!;
        const evidence = dialog.querySelector<HTMLInputElement>('input[name="evidence"]')!;
        expect(reason.required).toBe(true);
        expect(evidence.required).toBe(true);
        expect(dialog.textContent).toContain("Recovery reference");

        reason.value = "Wrong contract";
        evidence.value = "RC-9";
        act(() => {
            dialog.querySelector("form")!.requestSubmit();
        });
        expect(inertia.router.post).toHaveBeenCalledWith(
            `${url}/5/reverse`,
            { reason: "Wrong contract", evidence: "RC-9" },
            expect.anything(),
        );
    });

    it("sorts and pages through the server", () => {
        const node = render(
            props({ entries: { data: [entry("accrued")], current_page: 1, last_page: 3 } }),
        );
        click(node, "Earned amount");
        click(node, "Next");
        expect(inertia.router.get.mock.calls.map((call) => call[1])).toEqual([
            { sort: "earned_amount", dir: "desc" },
            { page: 2 },
        ]);
    });

    it.each(["fa-AF", "ps-AF"])("has %s text and lays out right to left", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const source = readFileSync(
            "resources/js/pages/clinic/doctor-commission-entries/index.tsx",
            "utf8",
        );
        const keys = [...source.matchAll(/"([A-Z][A-Za-z ,.…]+)"/g)].map((match) => match[1]);
        expect(keys.filter((key) => !lang.messages[key])).toEqual([]);

        const node = render(props());
        expect(node.querySelector("main")?.dir).toBe("rtl");
        expect(node.querySelector("h1")?.textContent).toBe(lang.messages["Doctor commissions"]);
    });
});
