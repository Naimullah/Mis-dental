// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import PrescriptionItems from "@/pages/clinic/prescriptions/items";

vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));

const path = "/rx/4/items";
const close = vi.fn();
const request = vi.fn();
const sample = {
    medicine_name_snapshot: "Synthetic only", dose: "1 demo unit", strength: "2 demo units", duration: "3 demo days",
    route: "Fixture", frequency: "Fixture interval", quantity: "1.2000", quantity_unit: "demo unit", instructions: "Fixture instructions",
};
const listing = {
    status: "draft", canCreate: true, canUpdate: true, version: "original",
    items: Array.from({ length: 6 }, (_, index) => ({
        ...sample, id: index + 1, medicine_name_snapshot: "Sample " + (index + 1), route: index === 5 ? "Other" : "Fixture",
    })),
};
let div: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

beforeEach(() => {
    request.mockReset();
    vi.clearAllMocks();
    vi.stubGlobal("fetch", request);
    div = document.createElement("div");
    document.body.appendChild(div);
    root = createRoot(div);
});
afterEach(async () => {
    await act(async () => root.unmount());
    div.remove();
    vi.unstubAllGlobals();
});

const button = (text: string) => Array.from(div.querySelectorAll("button")).find((b) => b.textContent === text);
async function click(text: string) {
    await act(async () => button(text)!.click());
}
async function render() {
    await act(async () => root.render(<PrescriptionItems path={path} close={close} />));
}
async function select(index: number, value: string) {
    const el = div.querySelectorAll("select")[index];
    await act(async () => {
        el.value = value;
        el.dispatchEvent(new Event("change", { bubbles: true }));
    });
}

it("keeps search and route filters local, sorts and pages without changing the original order", async () => {
    request.mockResolvedValueOnce(Response.json(listing));
    await render();
    expect(div.querySelectorAll("article")).toHaveLength(5);
    await click("Next");
    expect(div.querySelector("h3")?.textContent).toBe("Sample 6");
    await select(0, "Other");
    expect(div.querySelectorAll("article")).toHaveLength(1);
    await select(0, "");
    await select(1, "newest");
    expect(div.querySelector("h3")?.textContent).toBe("Sample 6");
    await select(1, "original");
    expect(div.querySelector("h3")?.textContent).toBe("Sample 1");
    const search = div.querySelector<HTMLInputElement>("input[type=search]")!;
    await act(async () => {
        const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!;
        setter.call(search, "SAMPLE 2");
        search.dispatchEvent(new Event("input", { bubbles: true }));
    });
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(div.querySelector("h3")?.textContent).toBe("Sample 2");
    expect(request).toHaveBeenCalledOnce();
    expect(request.mock.calls[0][0]).toBe(path);
    expect(request.mock.calls[0][1].cache).toBe("no-store");
});

it("creates with the original version, keeps the exact quantity and refreshes the list", async () => {
    request.mockResolvedValueOnce(Response.json({ ...listing, items: [] }))
        .mockResolvedValueOnce(Response.json({ id: 1 }, { status: 201 }))
        .mockResolvedValueOnce(Response.json({ ...listing, version: "next", items: [{ ...sample, id: 1 }] }));
    await render();
    expect(div.textContent).toContain("No prescription items found.");
    await click("Add item");
    for (const [field, value] of Object.entries(sample)) {
        div.querySelector<HTMLInputElement>("[name=" + field + "]")!.value = value;
    }
    await click("Save item");
    expect(request.mock.calls[1][1].method).toBe("POST");
    expect(JSON.parse(request.mock.calls[1][1].body)).toEqual({ ...sample, version: "original" });
    expect(div.textContent).toContain("1.2000 demo unit");
    await click("Back to prescription");
    expect(close).toHaveBeenCalledOnce();
});

it("sends an update to its item and keeps validation feedback next to the entered value", async () => {
    request.mockResolvedValueOnce(Response.json(listing))
        .mockResolvedValueOnce(Response.json({ errors: { quantity: ["Invalid quantity"] } }, { status: 422 }));
    await render();
    await click("Edit item");
    const quantity = div.querySelector<HTMLInputElement>("[name=quantity]")!;
    quantity.value = "0.00001";
    await click("Save changes");
    expect(request.mock.calls[1][0]).toBe(path + "/1");
    expect(request.mock.calls[1][1].method).toBe("PUT");
    expect(quantity.value).toBe("0.00001");
    expect(quantity.closest("label")?.textContent).toContain("Invalid quantity");
    expect(div.querySelector("[role=alert]")).not.toBeNull();
});

it.each(["signed", "cancelled"])("retains %s items with no write controls", async (status) => {
    request.mockResolvedValueOnce(Response.json({ ...listing, status, canCreate: false, canUpdate: false }));
    await render();
    expect(div.textContent).toContain("Sample 1");
    expect(button("Edit item")).toBeUndefined();
    expect(button("Add item")).toBeUndefined();
});

it("clears private item data after access is revoked", async () => {
    request.mockResolvedValueOnce(Response.json(listing))
        .mockResolvedValueOnce(Response.json(listing, { status: 403 }));
    await render();
    await click("Edit item");
    await click("Save changes");
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Access denied");
    expect(div.querySelector("form")).toBeNull();
    expect(div.textContent).not.toContain("Sample 1");
});

it("indicates loading while awaiting the authorized response", async () => {
    request.mockReturnValueOnce(new Promise(() => {}));
    await render();
    expect(div.textContent).toContain("Loading…");
    expect(button("Add item")).toBeUndefined();
});
