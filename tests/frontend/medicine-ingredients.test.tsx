// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import Ingredients from "@/pages/medicine-ingredients";

vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));
vi.mock("@inertiajs/react", () => ({ Head: () => null }));

const path = "/platform/master-data/medicine-ingredients";
const request = vi.fn();
const row = { medicine_id: 1, ingredient_id: 2, code: "M", generic_name: "Test", eligible: 1, version: "v", name: "Synthetic" };
const listing = { current_page: 1, last_page: 2, total: 11, data: [row] };
const grants = { view: true, create: true, replace: true, remove: true, restore: true };
let div: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

beforeEach(() => {
    request.mockReset();
    vi.clearAllMocks();
    vi.stubGlobal("IS_REACT_ACT_ENVIRONMENT", true);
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

async function render(initial: Parameters<typeof Ingredients>[0]["initial"] = listing, abilities: Record<string, boolean> = grants) {
    await act(async () => root.render(<Ingredients path={path} initial={initial} filters={{}} abilities={abilities}
        medicines={[{ id: 1, code: "M", generic_name: "Test" }]} ingredients={[{ id: 2, name: "Synthetic" }, { id: 3, name: "Other" }]} />));
}
async function select(index: number, value: string) {
    const el = div.querySelectorAll("select")[index];
    await act(async () => {
        el.value = value;
        el.dispatchEvent(new Event("change", { bubbles: true }));
    });
}


it("renders an empty read-only clinic catalog", async () => {
    await render({ ...listing, data: [], total: 0, last_page: 1 }, {});
    expect(div.querySelector("main")?.dir).toBe("rtl");
    expect(div.textContent).toContain("No medicine ingredients found.");
    expect(button("Link ingredient")).toBeUndefined();
    expect(div.querySelectorAll("select")).toHaveLength(1);
});

it("pages, filters removed rows and restores only by named action", async () => {
    await render();
    request.mockResolvedValueOnce(Response.json({ ...listing, current_page: 2 }))
        .mockResolvedValueOnce(Response.json({ ...listing, data: [{ ...row, deleted_at: "2026-01-03" }] }))
        .mockResolvedValueOnce(Response.json({ id: 1 })).mockResolvedValueOnce(Response.json(listing));
    await click("Next");
    expect(request.mock.calls[0][0]).toContain("page=2");
    await select(0, "removed");
    await select(1, "ingredient");
    await click("Search");
    expect(request.mock.calls[1][0]).toContain("status=removed&sort=ingredient");
    expect(button("Replace ingredient")).toBeUndefined();
    await click("Restore link");
    expect(div.textContent).toContain("Restore this link?");
    await click("Restore link");
    expect(request.mock.calls[2][0]).toBe(path + "/1/2/restore");
    expect(request.mock.calls[2][1].method).toBe("PATCH");
});

it("shows validation and keeps the selection on a rejected create", async () => {
    request.mockResolvedValueOnce(Response.json({ errors: { name: ["Reserved"] } }, { status: 422 }));
    await render();
    await click("Link ingredient");
    await select(0, "1");
    await select(1, "2");
    await click("Save");
    expect(JSON.parse(request.mock.calls[0][1].body)).toEqual({ medicine_id: "1", ingredient_id: "2" });
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Reserved");
    expect(div.querySelector<HTMLInputElement>("[name=ingredient_id]")?.value).toBe("2");
});

it("submits the replacement and version and clears the page on access denial", async () => {
    request.mockResolvedValueOnce(Response.json({}, { status: 403 }));
    await render();
    await click("Replace ingredient");
    await select(0, "3");
    await click("Save");
    expect(request.mock.calls[0][1].method).toBe("PUT");
    expect(JSON.parse(request.mock.calls[0][1].body)).toEqual({ replacement_id: "3", version: "v" });
    expect(div.textContent).toBe("Access denied");
});

it("hides unavailable actions and prevents repeated submissions", async () => {
    await render(listing, { view: true });
    expect(button("Remove link")).toBeUndefined();
    expect(button("Replace ingredient")).toBeUndefined();
    request.mockReturnValueOnce(new Promise(() => {}));
    await click("Search");
    expect(button("Search")?.closest("fieldset")?.disabled).toBe(true);
    await click("Search");
    expect(request).toHaveBeenCalledOnce();
    expect(div.textContent).toContain("Loading…");
});

it("removes a link only after confirmation", async () => {
    request.mockResolvedValueOnce(Response.json({ id: 1 }))
        .mockResolvedValueOnce(Response.json({ ...listing, data: [], last_page: 1, total: 0 }));
    await render();
    await click("Remove link");
    expect(request).not.toHaveBeenCalled();
    expect(div.textContent).toContain("Remove this link and keep its history?");
    await click("Remove link");
    expect(request.mock.calls[0][1].method).toBe("DELETE");
    expect(div.textContent).toContain("No medicine ingredients found.");
});
