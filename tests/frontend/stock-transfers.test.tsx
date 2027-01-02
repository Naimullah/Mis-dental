// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import StockTransfers from "@/pages/clinic/stock-transfers/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), patch: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));
vi.mock("@inertiajs/react", () => ({ Head: () => null, router: inertia.router }));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "ltr" }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const row = (over = {}) => ({
    id: 1, transfer_no: "TR-1", status: "requested", from_location_id: 3, to_location_id: 4,
    from: "Main store", from_branch: "Main", to: "Surgery", to_branch: "North", outgoing: true, ...over,
});
const all = { view: true, create: true, update: true, approve: true, cancel: true };

let root: ReturnType<typeof createRoot> | undefined;
const render = (rows = [row()], abilities = all) => {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() =>
        root!.render(
            <StockTransfers
                clinic={{ id: 5, name: "Clinic" }}
                branch={{ id: 6, name: "Main" }}
                filters={{ q: "", status: "all", direction: "all", sort: "id", dir: "desc" }}
                locations={[{ id: 3, name: "Main store", branch: "Main", own: true }, { id: 4, name: "Surgery", branch: "North", own: false }]}
                transfers={{ data: rows, current_page: 1, last_page: 1 } as never}
                abilities={abilities}
            />,
        ),
    );
    return host;
};
const button = (host: HTMLElement, label: string) => [...host.querySelectorAll("button")].find((b) => b.textContent === label);
const click = (host: HTMLElement, label: string) => act(() => button(host, label)!.click());

afterEach(() => {
    act(() => root?.unmount());
    document.body.innerHTML = "";
    lang.messages = {};
    lang.direction = "ltr";
    vi.clearAllMocks();
});

describe("stock transfers page", () => {
    it("shows both ends and keeps approval off with a reason", () => {
        const host = render();
        expect(host.textContent).toContain("Surgery — North");
        expect(button(host, "Approve")!.disabled).toBe(true);
        expect(host.textContent).toContain("Add at least one line before posting.");
    });

    it("requires confirmation before approving a populated transfer", () => {
        const host = render([row({items: [{item_id: 17, name: "Synthetic", lot_code: "LOT-1", quantity: "6", base_unit_code: "pcs"}]})]);
        expect(host.textContent).toContain("LOT-1");
        expect(button(host, "Edit")).toBeUndefined();
        click(host, "Approve");
        expect(inertia.router.patch).not.toHaveBeenCalled();
        click(host, "Confirm");
        expect(inertia.router.patch.mock.calls[0][0]).toBe("/clinics/5/branches/6/stock-transfers/1/approve");
    });

    it("asks before cancelling or archiving", () => {
        const host = render();
        click(host, "Cancel transfer");
        expect(inertia.router.patch).not.toHaveBeenCalled();
        click(host, "Confirm");
        expect(inertia.router.patch.mock.calls[0][0]).toBe("/clinics/5/branches/6/stock-transfers/1/cancel");
    });

    it("offers no action on a finished transfer or to a viewer", () => {
        expect(button(render([row({ status: "cancelled" })]), "Edit")).toBeUndefined();
        act(() => root?.unmount());
        const host = render([row()], { view: true, create: false, update: false, approve: false, cancel: false });
        for (const label of ["New stock transfer", "Edit", "Approve", "Cancel transfer", "Archive"]) expect(button(host, label)).toBeUndefined();
    });

    it("shows the empty state and the form", () => {
        const host = render([]);
        expect(host.textContent).toContain("No stock transfers found.");
        click(host, "New stock transfer");
        expect(host.querySelector('input[name="transfer_no"]')).not.toBeNull();
        expect(host.querySelectorAll('select[name="from_location_id"] option')).toHaveLength(3);
    });

    it.each(["fa-AF", "ps-AF"])("is labelled and right to left in %s", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const host = render();
        expect(host.querySelector("[dir=rtl]")).not.toBeNull();
        expect(host.textContent).toContain(lang.messages["Stock transfers"]);
        expect(host.textContent).not.toContain("Cancel transfer");
    });
});
