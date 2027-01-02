// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import PatientPayments from "@/pages/clinic/patient-payments/index";

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn() }));
vi.mock("@inertiajs/react", () => ({ Head: () => null, router }));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string> }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: "rtl", t: (k: string) => lang.messages[k] ?? k }),
}));

const url = "/clinics/1/branches/5/patient-payments";
const row = {
    id: 1,
    patient_id: 2,
    amount: "10.0000",
    currency_code: "AFN",
    receipt_no: "RCT-1",
    payment_method: "CASH",
    paid_at: "2026-12-21 04:00:00",
    external_reference: null,
};
const everything = { create: true, update: true, post: true, reverse: true, reason: true };
const nothing = { create: false, update: false, post: false, reverse: false, reason: false };
const roots: (() => void)[] = [];

function mount(over: Partial<React.ComponentProps<typeof PatientPayments>> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    act(() =>
        root.render(
            <PatientPayments
                accounts={[{ id: 7, account_name: "Cash box", currency_code: "AFN" }]}
                patients={[{ id: 2, patient_no: "PT-000002", first_name: "احمد", last_name: "Demo" }]}
                methods={[{ code: "CASH", english_name: "Cash" }]}
                branchName="Demo"
                filters={{}}
                url={url}
                can={everything}
                minorUnits={{ AFN: 2, JPY: 0 }}
                payments={{ current_page: 1, last_page: 1, data: [{ ...row, status: "pending" }] }}
                {...over}
            />,
        ),
    );

    return div;
}

const buttons = (div: HTMLElement, text: string) =>
    [...div.querySelectorAll("button")].filter((b) => b.textContent === text);
const click = (element: Element) =>
    act(() => {
        element.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    });
const submit = (element: Element) =>
    act(() => {
        element.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
    });
const type = (input: HTMLInputElement, value: string) =>
    act(() => {
        const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!;
        setter.call(input, value);
        input.dispatchEvent(new Event("input", { bubbles: true }));
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    lang.messages = {};
});

describe("patient payments page", () => {
    it.each(["fa-AF", "ps-AF"])(
        "renders the %s workflow in RTL and separates posting from reversal",
        (locale) => {
            lang.messages = JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
            const div = mount();
            expect(div.querySelector("main")?.dir).toBe("rtl");
            expect(div.textContent).toContain(lang.messages["Post payment"]);
            expect(div.textContent).not.toContain(lang.messages["Reverse payment"]);

            const posted = mount({
                payments: { current_page: 1, last_page: 1, data: [{ ...row, status: "posted" }] },
            });
            click(posted.querySelector("article button")!);
            expect(posted.querySelector("input[name=reversal_reason]")).toBeTruthy();
            expect(posted.textContent).toContain(lang.messages["Confirm reversal"]);
        },
    );

    it("shows the empty state, hides actions without permission and shows amounts in the currency's decimals", () => {
        const empty = mount({ payments: { current_page: 1, last_page: 1, data: [] } });
        expect(empty.textContent).toContain("No payments found.");

        const denied = mount({ can: nothing });
        for (const label of ["Create payment", "Edit", "Post payment", "Reverse payment"]) {
            expect(buttons(denied, label)).toHaveLength(0);
        }
        expect(denied.querySelector("input[name=patient_q]")).toBeNull();
        expect(denied.textContent).toContain("10.00 AFN");

        const yen = mount({
            payments: { current_page: 1, last_page: 1, data: [{ ...row, amount: "101.0000", currency_code: "JPY", status: "posted" }] },
        });
        expect(yen.textContent).toContain("101 JPY");
    });

    it("shows loading while a call runs and field errors beside their fields", () => {
        const div = mount();
        submit(div.querySelector("select[name=patient_id]")!.closest("form")!);
        const [, body, options] = router.post.mock.calls[0];
        expect(body.idempotency_key).toMatch(/\S{8,}/);
        act(() => options.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe("Loading…");
        act(() => {
            options.onFinish();
            options.onError({ amount: "Bad amount.", patient_id: "Bad patient.", payment: "Invalid payment or unavailable selection." });
        });
        expect(div.querySelector("input[name=amount]")!.closest("label")!.textContent).toContain("Bad amount.");
        expect(div.querySelector("select[name=patient_id]")!.closest("label")!.textContent).toContain("Bad patient.");
        expect(div.querySelector("[role=alert]")?.textContent).toBe("Invalid payment or unavailable selection.");
        expect(div.querySelector("[role=alert]")?.textContent).not.toContain("Bad amount.");
    });

    it("keeps the idempotency key for a repeated send and changes it after a success", () => {
        const div = mount();
        const form = () => div.querySelector("select[name=patient_id]")!.closest("form")!;
        submit(form());
        submit(form());
        expect(router.post.mock.calls[1][1].idempotency_key).toBe(router.post.mock.calls[0][1].idempotency_key);
        act(() => router.post.mock.calls[1][2].onSuccess());
        submit(form());
        expect(router.post.mock.calls[2][1].idempotency_key).not.toBe(router.post.mock.calls[0][1].idempotency_key);
    });

    it("posts only after confirmation, edits a pending payment and reverses with a reason", () => {
        const confirm = vi.fn(() => false);
        vi.stubGlobal("confirm", confirm);
        const div = mount();
        click(buttons(div, "Post payment")[0]);
        expect(router.post).not.toHaveBeenCalled();
        confirm.mockReturnValue(true);
        click(buttons(div, "Post payment")[0]);
        expect(router.post).toHaveBeenCalledWith(url + "/1/post", {}, expect.anything());

        click(buttons(div, "Edit")[0]);
        const amount = div.querySelector<HTMLInputElement>("article input[name=amount]")!;
        expect(amount.defaultValue).toBe("10.00");
        submit(amount.closest("form")!);
        expect(router.put).toHaveBeenCalledWith(url + "/1", { amount: "10.00", external_reference: "" }, expect.anything());

        const posted = mount({ payments: { current_page: 1, last_page: 1, data: [{ ...row, status: "posted" }] } });
        click(buttons(posted, "Reverse payment")[0]);
        const reason = posted.querySelector<HTMLInputElement>("input[name=reversal_reason]")!;
        type(reason, "Entered twice (fictional)");
        submit(reason.closest("form")!);
        expect(router.patch).toHaveBeenCalledWith(url + "/1/reverse", { reversal_reason: "Entered twice (fictional)" }, expect.anything());
    });

    it("searches, sorts and pages with the current filters", () => {
        const div = mount({
            filters: { q: "RCT", status: "posted" },
            payments: { current_page: 2, last_page: 3, data: [{ ...row, status: "posted" }] },
        });
        submit(div.querySelector("input[name=q]")!.closest("form")!);
        expect(router.get.mock.calls[0][1]).toMatchObject({ q: "RCT" });
        click(buttons(div, "Next")[0]);
        expect(router.get.mock.calls[1][1]).toMatchObject({ q: "RCT", status: "posted", page: "3" });
        click(buttons(div, "Previous")[0]);
        expect(router.get.mock.calls[2][1]).toMatchObject({ page: "1" });
        expect(div.textContent).toContain("2 / 3");
    });

    it("uses responsive single-column layouts for create, filter and payment actions", () => {
        const div = mount();
        const createForm = div.querySelector("select[name=patient_id]")?.closest("form");
        const filterForm = div.querySelector("input[name=q]")?.closest("form");

        for (const form of [createForm, filterForm]) {
            expect(form?.className).toContain("grid-cols-1");
            expect(form?.className).toContain("sm:grid-cols-2");
        }

        click(buttons(div, "Edit")[0]);
        const editForm = div.querySelector("article form");
        expect(editForm?.className).toContain("grid-cols-1");
        expect(editForm?.className).toContain("sm:grid-cols-2");

        const posted = mount({
            payments: { current_page: 1, last_page: 1, data: [{ ...row, status: "posted" }] },
        });
        click(buttons(posted, "Reverse payment")[0]);
        const reversalForm = posted.querySelector("input[name=reversal_reason]")?.closest("form");
        expect(reversalForm?.className).toContain("grid-cols-1");
        expect(reversalForm?.className).toContain("sm:grid-cols-2");
    });

    it("has Dari and Pashto strings for every label it uses", () => {
        const source = readFileSync("resources/js/pages/clinic/patient-payments/index.tsx", "utf8");
        const keys = [...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]);
        expect(keys.length).toBeGreaterThan(30);
        for (const locale of ["fa-AF", "ps-AF"]) {
            const strings = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8")) as Record<string, string>;
            expect(keys.filter((key) => !strings[key])).toEqual([]);
        }
    });
});
