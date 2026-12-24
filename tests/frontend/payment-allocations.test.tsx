// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { expect, it, vi } from "vitest";
import PaymentAllocations from "@/pages/clinic/payment-allocations/index";

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "rtl" }));
vi.mock("@inertiajs/react", () => ({ Head: () => null, router }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

it.each(["en", "fa-AF", "ps-AF"])(
    "applies and corrects amounts with %s controls",
    async (locale) => {
        vi.clearAllMocks();
        lang.direction = locale === "en" ? "ltr" : "rtl";
        lang.messages =
            locale === "en" ? {} : JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
        const t = (key: string) => (locale === "en" ? key : lang.messages[key]);
        const div = document.createElement("div");
        document.body.appendChild(div);
        const root = createRoot(div);
        const row = {
            id: 8,
            receipt_no: "R-1",
            invoice_no: "I-1",
            invoice_status: "partly_paid",
            applied_amount: "1.2000",
            applied_at: "2026-12-21T11:00:00Z",
            currency_code: "AFN",
        };
        const props = {
            url: "/allocations",
            branchName: "Demo",
            filters: { payment: "3" },
            can: { create: true, update: true },
            payments: [{ id: 3, receipt_no: "R-1", remaining: "9", currency_code: "AFN" }],
            invoices: [{ id: 4, invoice_no: "I-1", remaining: "8" }],
            allocations: { current_page: 1, last_page: 2, data: [row] },
        };
        await act(async () => root.render(<PaymentAllocations {...props} />));
        expect(div.querySelector("main")?.dir).toBe(lang.direction);
        expect(div.textContent).toContain(t("Payment allocations"));
        expect(div.textContent).toContain(t("Invoice and balance"));
        const input = div.querySelector<HTMLInputElement>("input[name=applied_amount]")!;
        expect(input.dir).toBe("ltr");
        input.value = "2.50";
        div.querySelector<HTMLSelectElement>("select[name=invoice_id]")!.value = "4";
        await act(async () => input.form!.requestSubmit());
        expect(router.post).toHaveBeenCalledWith(
            props.url,
            { payment_id: 3, invoice_id: "4", applied_amount: "2.50" },
            expect.anything(),
        );
        const callbacks = router.post.mock.calls[0][2];
        await act(async () => callbacks.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(t("Loading…"));
        await act(async () => {
            callbacks.onError({
                applied_amount: t("Amount exceeds the available payment or invoice balance."),
            });
            callbacks.onFinish();
        });
        expect(div.querySelector("[role=alert]")?.textContent).toBe(
            t("Amount exceeds the available payment or invoice balance."),
        );
        await act(async () => div.querySelector<HTMLButtonElement>("article button")!.click());
        const reason = div.querySelector<HTMLInputElement>("input[name=reason]")!;
        expect(reason.required).toBe(true);
        reason.value = "Correction";
        div.querySelector<HTMLInputElement>("article input[name=applied_amount]")!.value = "3";
        await act(async () => reason.form!.requestSubmit());
        expect(router.put).toHaveBeenCalledWith(
            "/allocations/8",
            { reason: "Correction", applied_amount: "3" },
            expect.anything(),
        );
        await act(async () =>
            div.querySelector<HTMLButtonElement>("nav button:last-child")!.click(),
        );
        expect(router.get).toHaveBeenCalledWith(
            props.url,
            expect.objectContaining({ page: "2" }),
            expect.anything(),
        );
        await act(async () =>
            root.render(
                <PaymentAllocations
                    {...props}
                    can={{ create: false, update: false }}
                    allocations={{ ...props.allocations, data: [] }}
                />,
            ),
        );
        expect(div.textContent).toContain(t("No allocations found."));
        expect(div.querySelector("input[name=applied_amount]")).toBeNull();
        await act(async () => root.unmount());
        div.remove();
    },
);
