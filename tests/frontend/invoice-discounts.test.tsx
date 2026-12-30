// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import InvoiceDiscounts from "@/components/invoice-discounts";
import type { InvoiceDiscount, InvoiceDiscountsProps } from "@/components/invoice-discounts";

const router = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn(), patch: vi.fn() }));

vi.mock("@inertiajs/react", () => ({ router }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ t: (message: string) => message, direction: "rtl" }),
}));

const url = "/clinics/1/branches/5/invoices/3/discounts";
const row = (over: Partial<InvoiceDiscount> = {}): InvoiceDiscount => ({
    id: 7,
    discount_type: "percentage",
    discount_value: "10.0000",
    applied_amount_snapshot: "20.0000",
    reason: "مشکل مالی",
    status: "requested",
    deleted_at: null,
    own: false,
    ...over,
});
const roots: (() => void)[] = [];
Object.assign(globalThis, { IS_REACT_ACT_ENVIRONMENT: true });

function mount(props: Partial<InvoiceDiscountsProps> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    roots.push(() => act(() => root.unmount()));
    act(() =>
        root.render(
            <InvoiceDiscounts
                url={url}
                draft
                currency="AFN"
                minorUnits={2}
                discounts={[row()]}
                abilities={{ view: true, create: true, update: true, approve: true }}
                {...props}
            />,
        ),
    );

    return container;
}

const buttons = (container: HTMLElement) => [...container.querySelectorAll("button")].map((b) => b.textContent);
const press = (container: HTMLElement, label: string) =>
    act(() => {
        [...container.querySelectorAll("button")].find((b) => b.textContent === label)!.click();
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.restoreAllMocks();
});

describe("invoice discounts", () => {
    it("shows access denied, then the empty state with a request button", () => {
        expect(mount({ abilities: { view: false, create: false, update: false, approve: false } }).textContent).toContain(
            "You do not have access to invoice discounts.",
        );

        const empty = mount({ discounts: [] });
        expect(empty.textContent).toContain("No discount on this invoice.");
        press(empty, "Request discount");
        act(() => {
            empty.querySelector("form")!.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
        });
        expect(router.post).toHaveBeenCalledWith(
            url,
            { discount_type: "percentage", discount_value: "", reason: "" },
            expect.anything(),
        );
    });

    it("has one button per action for each state and confirms before approving", () => {
        const requested = mount();
        expect(buttons(requested)).toEqual(["Edit", "Approve", "Reject", "Archive"]);
        window.confirm = vi.fn().mockReturnValueOnce(false).mockReturnValue(true);
        press(requested, "Approve");
        expect(router.patch).not.toHaveBeenCalled();
        press(requested, "Approve");
        expect(router.patch).toHaveBeenCalledWith(`${url}/7/approve`, {}, expect.anything());

        expect(buttons(mount({ discounts: [row({ status: "approved" })] }))).toEqual(["Revoke"]);
        expect(buttons(mount({ discounts: [row({ status: "rejected" })] }))).toEqual(["Request discount", "Archive"]);
        expect(buttons(mount({ discounts: [row({ deleted_at: "2026-12-20" })] }))).toEqual(["Request discount", "Restore"]);
        expect(buttons(mount({ draft: false }))).toEqual([]);
    });

    it("disables approving your own request and shows only permitted buttons", () => {
        const own = mount({ discounts: [row({ own: true })] });
        expect([...own.querySelectorAll("button")].find((b) => b.textContent === "Approve")!.disabled).toBe(true);
        expect(own.textContent).toContain("You cannot approve your own discount request.");
        expect(buttons(mount({ abilities: { view: true, create: false, update: false, approve: false } }))).toEqual([]);
    });

    it("has every message in Dari and Pashto", () => {
        const source = readFileSync("resources/js/components/invoice-discounts.tsx", "utf8");
        const messages = [...source.matchAll(/(?:\bt|button)\(\s*"([^"]+)"/g), ...source.matchAll(/"([A-Z][^"]*\?)"/g)].map((m) => m[1]);
        expect(messages.length).toBeGreaterThan(20);

        for (const locale of ["fa-AF", "ps-AF"]) {
            const catalog = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8")) as Record<string, string>;
            expect(messages.filter((message) => !catalog[message])).toEqual([]);
        }
    });
});
