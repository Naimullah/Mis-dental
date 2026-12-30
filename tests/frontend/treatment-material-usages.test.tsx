// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act, type ComponentProps } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import TreatmentMaterials from "@/pages/clinic/treatment-material-usages/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));
const lang = vi.hoisted(() => ({ direction: "ltr", messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));
type Props = ComponentProps<typeof TreatmentMaterials>;
const base = "/clinics/50/branches/2/treatment-sessions/4/materials";
const draft: Props["usages"]["data"][number] = {
    id: 8, item_id: 7, name: "Gloves", sku: "GL-01", status: "draft", editable: true, base_unit_code: "box",
    stock_location_id: 2, location: "Store", lot_id: 5, lot_code: "LOT-1", procedure_id: 11,
    quantity_base: "3.0000", unit_cost_snapshot: "1.2350", currency: "AFN", total: "3.71", posted_at: null,
};
const props: Props = {
    clinic: 50, branch: { id: 2, name: "Main", currency_code: "AFN" }, session: 4,
    items: [{ id: 7, sku: "GL-01", name: "Gloves", base_unit_code: "box", lot_tracking: true },
        { id: 9, sku: "MIRROR", name: "Mirror", base_unit_code: "pcs", lot_tracking: false }],
    lots: [{ id: 5, item_id: 7, stock_location_id: 2, lot_code: "LOT-1" }],
    procedures: [{ id: 11, name: "Cleaning" }], locations: [{ id: 2, name: "Store" }, { id: 3, name: "Room" }],
    usages: { data: [draft], current_page: 1, last_page: 2, next_page_url: base + "?page=2",
        prev_page_url: null, total: 26, from: 1, to: 25, per_page: 25 },
    filters: { q: "", status: "all", sort: "id", dir: "desc" },
    abilities: { view: true, create: true, update: true, post: true, reverse: true, editable: true, lots: true, procedures: true },
};
let root: ReturnType<typeof createRoot>;
function render(over: Partial<Props> = {}) {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() => root.render(<TreatmentMaterials {...props} {...over} />));
    return host;
}
function button(label: string) {
    return [...document.querySelectorAll("button")].find((item) => item.textContent === label)!;
}
function click(label: string) {
    act(() => button(label).click());
}
function input(name: string) {
    return document.querySelector<HTMLInputElement | HTMLSelectElement>('[name="' + name + '"]')!;
}
function select(name: string, value: string) {
    act(() => {
        input(name).value = value;
        input(name).dispatchEvent(new Event("change", { bubbles: true }));
    });
}
afterEach(() => {
    act(() => root.unmount());
    document.body.innerHTML = "";
    lang.direction = "ltr";
    lang.messages = {};
    vi.clearAllMocks();
});

it("limits lot options to the item and stock location and submits decimal strings", () => {
    const host = render({ usages: { ...props.usages, data: [], total: 0, last_page: 1 } });
    expect(host.textContent).toContain("No material usage found.");
    click("Add material");
    select("item_id", "7");
    select("stock_location_id", "3");
    expect(host.textContent).toContain("No usable lot at this location.");
    expect(button("Save draft").disabled).toBe(true);
    select("stock_location_id", "2");
    select("lot_id", "5");
    select("procedure_id", "11");
    input("quantity_base").value = "3";
    input("unit_cost_snapshot").value = "1.2350";
    click("Save draft");
    const [url, data, options] = router.post.mock.calls[0];
    expect(url).toBe(base);
    expect(data).toEqual({ expected_currency: "AFN", item_id: "7", stock_location_id: "2", lot_id: "5", procedure_id: "11", quantity_base: "3", unit_cost_snapshot: "1.2350" });
    act(() => options.onStart());
    expect(host.querySelector('[role="status"]')?.textContent).toBe("Loading…");
    act(() => { options.onError({ quantity_base: "Invalid quantity" }); options.onFinish(); });
    expect(host.querySelector('[role="alert"]')?.textContent).toBe("Invalid quantity");
    expect(input("quantity_base").value).toBe("3");
});

it("renders server-rounded cost and clears stale lot and procedure references when editing", () => {
    const host = render();
    expect(host.textContent).toContain("3.71 AFN");
    expect(button("Post").disabled).toBe(true);
    click("Edit");
    expect(input("lot_id").value).toBe("5");
    select("item_id", "9");
    select("procedure_id", "");
    expect(input("lot_id")).toBeNull();
    click("Save draft");
    expect(router.put.mock.calls[0].slice(0, 2)).toEqual([base + "/8", {
        expected_currency: "AFN", item_id: "9", stock_location_id: "2", lot_id: null, procedure_id: null, quantity_base: "3.0000", unit_cost_snapshot: "1.2350",
    }]);
});

it.each(["posted", "reversed"] as const)("preserves %s rows without writes", (status) => {
    const row = { ...draft, status, editable: false, posted_at: "2026-12-29T04:30:00Z" };
    const host = render({ usages: { ...props.usages, data: [row] } });
    expect(host.querySelector("li")?.textContent).toContain(row.posted_at);
    expect(host.querySelector("li button:not(:disabled)")).toBeNull();
    if (status === "posted") expect(button("Reverse").disabled).toBe(true);
});

it("retains read access with search and pagination after signing", () => {
    const host = render({ abilities: { ...props.abilities, editable: false } });
    expect(host.textContent).toContain("This session is read-only");
    expect(button("Edit")).toBeUndefined();
    expect(button("Add material")).toBeUndefined();
    input("q").value = "gloves";
    click("Search");
    expect(router.get.mock.calls[0][1].q).toBe("gloves");
    click("Next");
    expect(router.get.mock.calls[1][0]).toBe(props.usages.next_page_url);
});

it("hides controls without grants", () => {
    const host = render({ abilities: { ...props.abilities, create: false, update: false, post: false, reverse: false } });
    expect(host.querySelector("li button")).toBeNull();
    expect(button("Add material")).toBeUndefined();
});

it.each(["fa-AF", "ps-AF"])("renders RTL controls and LTR decimals in %s", (locale) => {
    lang.direction = "rtl";
    lang.messages = JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
    const host = render();
    click(lang.messages["Add material"]);
    expect(host.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
    expect(host.textContent).toContain(lang.messages["Treatment materials"]);
    expect(host.textContent).not.toContain("Unit cost");
    expect(input("quantity_base").dir).toBe("ltr");
    expect(input("unit_cost_snapshot").dir).toBe("ltr");
});
