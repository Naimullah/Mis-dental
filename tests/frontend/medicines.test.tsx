// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import Medicines from "@/pages/medicines";
import MedicineLookup from "@/pages/clinic/prescriptions/medicine-lookup";

vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));
vi.mock("@inertiajs/react", () => ({ Head: () => null }));

const path = "/platform/master-data/medicines";
const request = vi.fn();
const row = { id: 1, code: "TEST", generic_name: "Synthetic", is_active: false };
const listing = { current_page: 1, last_page: 2, total: 11, data: [row] };
const grants = { view: true, create: true, update: true, delete: true, restore: true };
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

async function render(initial: Parameters<typeof Medicines>[0]["initial"] = listing, abilities: Record<string, boolean> = grants) {
    await act(async () => root.render(<Medicines path={path} initial={initial} filters={{}} abilities={abilities} />));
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
    expect(div.textContent).toContain("No medicines found.");
    expect(button("Add medicine")).toBeUndefined();
    expect(div.querySelectorAll("select")).toHaveLength(1);
});

it("pages, filters archived rows and restores only by named action", async () => {
    await render();
    request.mockResolvedValueOnce(Response.json({ ...listing, current_page: 2 }))
        .mockResolvedValueOnce(Response.json({ ...listing, data: [{ ...row, deleted_at: "2026-01-03" }] }))
        .mockResolvedValueOnce(Response.json({ id: 1 })).mockResolvedValueOnce(Response.json(listing));
    await click("Next");
    expect(request.mock.calls[0][0]).toContain("page=2");
    await select(0, "archived");
    await select(1, "code");
    await click("Search");
    expect(request.mock.calls[1][0]).toContain("status=archived&sort=code");
    expect(button("Edit")).toBeUndefined();
    await click("Restore medicine");
    expect(div.textContent).toContain("The restored medicine will remain inactive.");
    await click("Restore medicine");
    expect(request.mock.calls[2][0]).toBe(path + "/1/restore");
    expect(request.mock.calls[2][1].method).toBe("PATCH");
});

it("keeps validation feedback and submitted code on the create form", async () => {
    request.mockResolvedValueOnce(Response.json({ errors: { code: ["Reserved"] } }, { status: 422 }));
    await render();
    await click("Add medicine");
    div.querySelector<HTMLInputElement>("[name=code]")!.value = "EXISTING";
    div.querySelector<HTMLInputElement>("[name=generic_name]")!.value = "Test";
    await click("Save");
    expect(JSON.parse(request.mock.calls[0][1].body)).toEqual({ code: "EXISTING", generic_name: "Test", is_active: false });
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Reserved");
    expect(div.querySelector<HTMLInputElement>("[name=code]")?.value).toBe("EXISTING");
});

it("does not submit the code when editing and clears the page on access denial", async () => {
    request.mockResolvedValueOnce(Response.json({}, { status: 403 }));
    await render();
    await click("Edit");
    expect(div.querySelector("[name=code]")).toBeNull();
    await click("Save");
    expect(request.mock.calls[0][1].method).toBe("PUT");
    expect(JSON.parse(request.mock.calls[0][1].body)).not.toHaveProperty("code");
    expect(div.textContent).toBe("Access denied");
});

it("hides archive for active rows and prevents repeat submissions", async () => {
    await render({ ...listing, data: [{ ...row, is_active: true }] });
    expect(button("Archive medicine")).toBeUndefined();
    request.mockReturnValueOnce(new Promise(() => {}));
    await click("Search");
    expect(button("Search")?.closest("fieldset")?.disabled).toBe(true);
    await click("Search");
    expect(request).toHaveBeenCalledOnce();
    expect(div.textContent).toContain("Loading…");
});

it("keeps the allergy lookup read-only and sends only the typed term in the body", async () => {
    request.mockResolvedValueOnce(Response.json(listing));
    await act(async () => root.render(<MedicineLookup path="/lookup" />));
    const input = div.querySelector<HTMLInputElement>("input")!;
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(input, "TEST");
        input.dispatchEvent(new Event("input", { bubbles: true }));
    });
    await act(async () => { await new Promise((resolve) => setTimeout(resolve, 320)); });
    expect(request.mock.calls[0][0]).toBe("/lookup");
    expect(JSON.parse(request.mock.calls[0][1].body)).toEqual({ q: "TEST", page: 1 });
    expect(div.textContent).toContain("Synthetic");
    expect(button("Use name")).toBeUndefined();
});
