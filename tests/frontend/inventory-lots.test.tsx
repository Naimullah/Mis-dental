// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import InventoryLots from "@/pages/clinic/inventory-lots/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
const lang = vi.hoisted(() => ({ direction: "ltr", messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

type Props = ComponentProps<typeof InventoryLots>;
const row = { id: 8, lot_code: "LOT-008", sku: "GLOVE-M", item_name: "Gloves", expiry_tracking: true,
    expiry_date: "2027-01-03", received_on: "2026-03-01", manufacturer: "Demo", location_ids: [5], editable: true };
const filters: Props["filters"] = { q: "", status: "live", location: "", sort: "lot_code", dir: "asc" };
const lots = { data: [row], current_page: 1, last_page: 2, next_page_url: "/clinic/50/inventory-lots?page=2",
    prev_page_url: null, total: 26, from: 1, to: 25, per_page: 25 };
let root: ReturnType<typeof createRoot>;
const render = (over: Partial<Props> = {}) => {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() => root.render(<InventoryLots clinic={{ id: 50, name: "Clinic" }} filters={filters} lots={lots}
        abilities={{ create: true, update: true, archive: true, restore: true }}
        items={[{ id: 2, sku: "GLOVE-M", name: "Gloves", expiry_tracking: true }]}
        locations={[{ id: 5, name: "Store", code: "M", branch: "Main", today: "2027-01-04", create: true, update: true }]}
        {...over} />));
    return host;
};
const click = (host: HTMLElement, label: string) => act(() =>
    [...host.querySelectorAll("button")].find((button) => button.textContent === label)!.click());
afterEach(() => {
    act(() => root.unmount());
    document.body.innerHTML = "";
    lang.direction = "ltr";
    lang.messages = {};
    vi.clearAllMocks();
});

it("shows local expiry and hides actions without write access", () => {
    const host = render({ abilities: { create: false, update: false, archive: false, restore: false },
        lots: { ...lots, data: [{ ...row, editable: false }] } });
    expect(host.textContent).toContain("Expired");
    expect(host.textContent).toContain("Main · Store");
    expect(host.textContent).not.toContain("Add lot");
    expect(host.querySelector("tbody button")).toBeNull();
});

it("edits only mutable fields and displays server validation", () => {
    const host = render();
    click(host, "Edit");
    expect(host.querySelector('[name="lot_code"]')).toBeNull();
    expect(host.querySelector<HTMLInputElement>('[name="expiry_date"]')?.required).toBe(true);
    click(host, "Save");
    const [url, data, options] = router.put.mock.calls[0];
    expect(url).toBe("/clinic/50/inventory-lots/8");
    expect(data).toEqual({ expiry_date: row.expiry_date, received_on: row.received_on, manufacturer: "Demo", location_ids: [5] });
    act(() => options.onError({ expiry_date: "This item requires an expiry date." }));
    expect(host.textContent).toContain("This item requires an expiry date.");
});

it("allows creation without locations and shows empty results", () => {
    const host = render({ locations: [], lots: { ...lots, data: [], last_page: 1 } });
    expect(host.textContent).toContain("No inventory lots found.");
    click(host, "Add lot");
    expect(host.textContent).toContain("No available locations.");
    expect(host.querySelector<HTMLInputElement>('[name="lot_code"]')?.maxLength).toBe(40);
    expect(host.querySelector<HTMLInputElement>('[name="lot_code"]')?.required).toBe(true);
});

it("requires confirmation to archive", () => {
    const host = render();
    click(host, "Archive");
    expect(router.delete).not.toHaveBeenCalled();
    click(host, "Confirm");
    expect(router.delete.mock.calls[0][0]).toBe("/clinic/50/inventory-lots/8");
});

it("restores from the archive without showing an editor", () => {
    const host = render({ filters: { ...filters, status: "archived" } });
    expect(host.textContent).not.toContain("Edit");
    click(host, "Restore");
    click(host, "Confirm");
    expect(router.post.mock.calls[0][0]).toBe("/clinic/50/inventory-lots/8/restore");
});

it("keeps clinic search, sorting and pagination scoped and reports loading", () => {
    const host = render();
    host.querySelector<HTMLInputElement>('[name="q"]')!.value = "Gloves";
    click(host, "Search");
    expect(router.get.mock.calls[0][1].q).toBe("Gloves");
    click(host, "Expiry date");
    expect(router.get.mock.calls[1][1].sort).toBe("expiry_date");
    click(host, "Next");
    const [url, , options] = router.get.mock.calls[2];
    expect(url).toBe(lots.next_page_url);
    act(() => options.onStart());
    expect(host.querySelector('[aria-busy="true"] [role="status"]')?.textContent).toBe("Loading…");
    act(() => options.onFinish());
    expect(host.querySelector('[aria-busy="true"]')).toBeNull();
});

it.each(["fa-AF", "ps-AF"])("uses translated RTL labels and LTR dates in %s", (locale) => {
    lang.direction = "rtl";
    lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
    const host = render();
    click(host, lang.messages["Add lot"]);
    expect(host.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
    expect(host.textContent).toContain(lang.messages["Inventory lots"]);
    expect(host.textContent).not.toContain("Manufacturer");
    expect(host.querySelector('[name="expiry_date"]')?.getAttribute("dir")).toBe("ltr");
    expect(host.querySelector('[name="lot_code"]')?.getAttribute("dir")).toBe("ltr");
});
