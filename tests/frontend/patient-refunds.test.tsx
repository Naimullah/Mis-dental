// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import PatientRefunds from "@/pages/clinic/patient-refunds/index";

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn() }));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "rtl" }));
vi.mock("@inertiajs/react", () => ({ Head: () => null, router }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const row = {
    id: 1,
    refund_no: "RF-00001",
    receipt_no: "RC-1",
    patient_no: "PT-000001",
    invoice_no: null,
    financial_account_id: 5,
    account_code: "CASH",
    amount: "10.0000",
    currency_code: "AFN",
    reason: "Why",
    status: "requested" as const,
    created_at: "2026-12-20T04:00:00Z",
    own: false,
};
const props = {
    branchName: "Demo",
    url: "/refunds",
    filters: { receipt: "RC-1" },
    can: { create: true, update: true, approve: true, pay: true },
    accounts: [
        { id: 5, code: "CASH", name: "Cash box", currency_code: "AFN" },
        { id: 6, code: "USD", name: "Dollar bank", currency_code: "USD" },
    ],
    refunds: {
        data: [
            row,
            { ...row, id: 2, own: true },
            { ...row, id: 3, status: "approved" as const },
            { ...row, id: 4, status: "paid" as const },
        ],
        current_page: 1,
        last_page: 1,
    },
    payment: {
        id: 9,
        receipt_no: "RC-1",
        patient_no: "PT-000001",
        currency_code: "AFN",
        amount: "100.0000",
        financial_account_id: 5,
        free: "20.0000",
        invoices: [{ id: 7, invoice_no: "I-1", available: "30.0000" }],
    },
};

afterEach(() => {
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

function render(locale: string, value: Parameters<typeof PatientRefunds>[0]) {
    lang.direction = locale === "en" ? "ltr" : "rtl";
    lang.messages = locale === "en" ? {} : JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
    const div = document.createElement("div");
    document.body.appendChild(div);
    act(() => createRoot(div).render(<PatientRefunds {...value} />));
    return div;
}
const t = (key: string) => lang.messages[key] ?? key;
const buttons = (scope: Element) =>
    [...scope.querySelectorAll("button")].map((button) => button.textContent);

it.each(["en", "fa-AF", "ps-AF"])("offers one button per allowed action in %s", (locale) => {
    vi.stubGlobal("confirm", () => true);
    const div = render(locale, props);
    expect(div.querySelector("main")!.getAttribute("dir")).toBe(locale === "en" ? "ltr" : "rtl");
    if (locale !== "en") expect(t("Patient refunds")).not.toBe("Patient refunds");
    const [other, own, approved, paid] = [...div.querySelectorAll("article")];
    expect(buttons(other)).toEqual([t("Edit"), t("Approve"), t("Reject")]);
    expect(buttons(own)).toEqual([t("Edit"), t("Reject")]);
    expect(buttons(approved)).toEqual([t("Pay"), t("Reject")]);
    expect(buttons(paid)).toEqual([]);
    act(() => (approved.querySelector("button") as HTMLButtonElement).click());
    expect(router.patch).toHaveBeenCalledWith("/refunds/3/pay", {}, expect.anything());
});

it("requests a refund of the chosen money from an account in the payment currency", () => {
    const div = render("en", props);
    const form = div.querySelector<HTMLSelectElement>('select[name="invoice_id"]')!.form!;
    expect([...form.querySelectorAll('select[name="financial_account_id"] option')]).toHaveLength(1);
    form.querySelector<HTMLSelectElement>('select[name="invoice_id"]')!.value = "7";
    form.querySelector<HTMLInputElement>('input[name="amount"]')!.value = "5";
    form.querySelector<HTMLInputElement>('input[name="reason"]')!.value = "Credit";
    act(() => {
        form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
    });
    expect(router.post).toHaveBeenCalledWith(
        "/refunds",
        expect.objectContaining({
            payment_id: 9,
            invoice_id: "7",
            financial_account_id: "5",
            amount: "5",
            reason: "Credit",
            idempotency_key: expect.any(String),
        }),
        expect.anything(),
    );
});

it("asks before changing a state and shows the empty and unmatched messages", () => {
    vi.stubGlobal("confirm", () => false);
    const div = render("en", props);
    act(() => (div.querySelectorAll("article")[0].querySelectorAll("button")[1] as HTMLElement).click());
    expect(router.patch).not.toHaveBeenCalled();

    document.body.innerHTML = "";
    const empty = render("en", {
        ...props,
        payment: null,
        can: { create: true, update: false, approve: false, pay: false },
        refunds: { data: [], current_page: 1, last_page: 1 },
    });
    expect(empty.textContent).toContain("No refunds found.");
    expect(empty.textContent).toContain("No posted payment with this receipt number.");
});
