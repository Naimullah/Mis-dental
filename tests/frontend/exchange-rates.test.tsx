// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import ExchangeRates from "@/pages/platform/master-data/exchange-rates/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), patch: vi.fn() },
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

const row = (over = {}) => ({
    id: 1,
    base_currency_code: "USD",
    quote_currency_code: "AFN",
    exchange_rate: "70.2500000000",
    rate_date: "2026-01-15",
    source_name: "Synthetic bank",
    archived: false,
    ...over,
});
const all = { create: true, update: true, archive: true, restore: true };
const none = { create: false, update: false, archive: false, restore: false };

let root: ReturnType<typeof createRoot> | undefined;
const render = (rows = [row()], abilities = all, clinicId?: number, next: string | null = null) => {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() =>
        root!.render(
            <ExchangeRates
                clinicId={clinicId}
                rates={{ data: rows, current_page: 1, last_page: next ? 2 : 1, prev_page_url: null, next_page_url: next } as never}
                currencies={["AFN", "USD"]}
                latestDate="2026-12-28"
                filters={{ q: "", base: "", quote: "", from: "", to: "", state: "live", sort: "rate_date", dir: "desc" }}
                abilities={abilities}
            />,
        ),
    );
    return host;
};
const click = (host: HTMLElement, label: string) =>
    act(() => [...host.querySelectorAll("button")].find((b) => b.textContent === label)!.click());

afterEach(() => {
    act(() => root?.unmount());
    document.body.innerHTML = "";
    lang.messages = {};
    lang.direction = "ltr";
    inertia.errors = {};
    vi.clearAllMocks();
});

describe("exchange rates page", () => {
    it("states what each rate means without trailing zeros", () => {
        expect(render().textContent).toContain("1 USD = 70.25 AFN");
    });

    it("shows the empty state", () => {
        expect(render([]).textContent).toContain("No exchange rates found.");
    });

    it("offers no action or form to a viewer", () => {
        const host = render([row()], none);
        const labels = [...host.querySelectorAll("button")].map((b) => b.textContent);
        expect(labels).not.toContain("Add exchange rate");
        expect(labels).not.toContain("Edit");
        expect(labels).not.toContain("Archive");
        expect(host.querySelector('input[name="source_name"]')).toBeNull();
    });

    it("keeps clinic search and sorting on the live list with no management controls", () => {
        const host = render([row()], none, 50);
        expect(host.querySelector('select[aria-label="Status"]')).toBeNull();
        expect(host.querySelector('input[name="source_name"]')).toBeNull();
        expect(host.textContent).not.toContain("Actions");
        host.querySelector<HTMLInputElement>('input[name="q"]')!.value = "Bank";
        click(host, "Search");
        click(host, "Rate");
        expect(inertia.router.get.mock.calls[0]).toMatchObject([
            "/clinic/50/exchange-rates", { q: "Bank", state: "live" }, expect.anything(),
        ]);
        expect(inertia.router.get.mock.calls[1]).toMatchObject([
            "/clinic/50/exchange-rates", { sort: "exchange_rate", dir: "asc" }, expect.anything(),
        ]);
    });

    it("shows loading during pagination and clears it after the visit", () => {
        const next = "/clinic/50/exchange-rates?q=bank&page=2";
        const host = render([row()], none, 50, next);
        expect(host.textContent).toContain("1 / 2");
        click(host, "Next");
        const [url, , options] = inertia.router.get.mock.calls[0];
        expect(url).toBe(next);
        act(() => options.onStart());
        expect(host.querySelector('[aria-busy="true"] [role="status"]')?.textContent).toBe("Loading…");
        act(() => options.onFinish());
        expect(host.querySelector('[aria-busy="true"]')).toBeNull();
        expect(host.querySelector('[role="status"]')).toBeNull();
    });

    it("archives a live rate and restores an archived one", () => {
        const host = render([row(), row({ id: 2, archived: true })]);
        click(host, "Archive");
        click(host, "Restore");
        expect(inertia.router.patch.mock.calls.map((call) => call[0])).toEqual([
            "/platform/master-data/exchange-rates/1/archive",
            "/platform/master-data/exchange-rates/2/restore",
        ]);
    });

    it("shows validation errors", () => {
        inertia.errors = { exchange_rate: "Enter a rate above zero." };
        expect(render().textContent).toContain("Enter a rate above zero.");
    });

    it.each(["fa-AF", "ps-AF"])("is labelled and right to left in %s", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const host = render();
        expect(host.querySelector("[dir=rtl]")).not.toBeNull();
        expect(host.textContent).toContain(lang.messages["Exchange rates"]);
        expect(host.textContent).toContain(lang.messages["Add exchange rate"]);
        expect(host.textContent).not.toContain("Base currency");
    });
});
