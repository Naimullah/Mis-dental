// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import PatientCreditNotes from "@/pages/clinic/patient-credit-notes/index";

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn() }));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "rtl" }));
vi.mock("@inertiajs/react", () => ({ Head: () => null, router }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const row = {
    id: 1,
    credit_note_no: "CN-00001",
    invoice_no: "I-1",
    patient_no: "PT-000001",
    amount: "10.0000",
    currency_code: "AFN",
    reason: "Why",
    status: "draft" as const,
    created_at: "2026-12-20T04:00:00Z",
    own: false,
};
const props = {
    branchName: "Demo",
    url: "/notes",
    filters: { invoice: "I-1" },
    can: { create: true, update: true, approve: true },
    notes: {
        data: [
            row,
            { ...row, id: 2, credit_note_no: "CN-00002", own: true },
            { ...row, id: 3, credit_note_no: "CN-00003", status: "approved" as const },
            { ...row, id: 4, credit_note_no: "CN-00004", status: "posted" as const },
        ],
        current_page: 1,
        last_page: 1,
    },
    invoice: {
        id: 9,
        invoice_no: "I-1",
        patient_no: "PT-000001",
        currency_code: "AFN",
        total: "100.0000",
        available: "60.0000",
    },
};

afterEach(() => {
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

function render(locale: string, value: Parameters<typeof PatientCreditNotes>[0]) {
    lang.direction = locale === "en" ? "ltr" : "rtl";
    lang.messages = locale === "en" ? {} : JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
    const div = document.createElement("div");
    document.body.appendChild(div);
    act(() => createRoot(div).render(<PatientCreditNotes {...value} />));
    return div;
}
const t = (key: string) => lang.messages[key] ?? key;
const buttons = (scope: Element) =>
    [...scope.querySelectorAll("button")].map((button) => button.textContent);

it.each(["en", "fa-AF", "ps-AF"])("offers one button per allowed action in %s", (locale) => {
    vi.stubGlobal("confirm", () => true);
    const div = render(locale, props);
    expect(div.querySelector("main")!.getAttribute("dir")).toBe(locale === "en" ? "ltr" : "rtl");
    const [other, own, approved, posted] = [...div.querySelectorAll("article")];
    expect(buttons(other)).toEqual([t("Edit"), t("Approve"), t("Cancel credit note")]);
    expect(buttons(own)).toEqual([t("Edit"), t("Cancel credit note")]);
    expect(buttons(approved)).toEqual([t("Post"), t("Cancel credit note")]);
    expect(buttons(posted)).toEqual([]);
    act(() => (approved.querySelector("button") as HTMLButtonElement).click());
    expect(router.patch).toHaveBeenCalledWith("/notes/3/post", {}, expect.anything());
});

it("asks before changing a state and shows the empty and unmatched messages", () => {
    vi.stubGlobal("confirm", () => false);
    const div = render("en", props);
    act(() => (div.querySelectorAll("article")[0].querySelectorAll("button")[1] as HTMLElement).click());
    expect(router.patch).not.toHaveBeenCalled();

    document.body.innerHTML = "";
    const empty = render("en", {
        ...props,
        invoice: null,
        can: { create: true, update: false, approve: false },
        notes: { data: [], current_page: 1, last_page: 1 },
    });
    expect(empty.textContent).toContain("No credit notes found.");
    expect(empty.textContent).toContain("No invoice with this number can be credited.");
});
