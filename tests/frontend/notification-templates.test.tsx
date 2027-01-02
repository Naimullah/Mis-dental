// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import NotificationTemplates from "@/pages/clinic/notification-templates";

vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));
vi.mock("@inertiajs/react", () => ({ Head: () => null }));

const path = "/clinic/50/notification-templates";
const request = vi.fn();
const row = { id: 1, subject: "Sample", body_template: "Visit {{appointment_date}}", event_code: "appointment_reminder", channel: "email", locale_code: "en", is_active: false };
const listing = { current_page: 1, last_page: 2, total: 11, data: [row] };
const grants = { view: true, create: true, update: true, archive: true, restore: true };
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

async function render(initial: Parameters<typeof NotificationTemplates>[0]["initial"] = listing, abilities: Record<string, boolean> = grants) {
    await act(async () => root.render(<NotificationTemplates path={path} initial={initial} filters={{}} abilities={abilities}
        events={["appointment_reminder"]} channels={["email", "sms"]} locales={[{code: "en", english_name: "English"}]} />));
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
    expect(div.textContent).toContain("No notification templates found.");
    expect(button("Add template")).toBeUndefined();
    expect(div.querySelectorAll("select")).toHaveLength(2);
});

it("pages, filters archived rows and restores only by named action", async () => {
    await render();
    request.mockResolvedValueOnce(Response.json({ ...listing, current_page: 2 }))
        .mockResolvedValueOnce(Response.json({ ...listing, data: [{ ...row, deleted_at: "2026-01-03" }] }))
        .mockResolvedValueOnce(Response.json({ id: 1 })).mockResolvedValueOnce(Response.json(listing));
    await click("Next");
    expect(request.mock.calls[0][0]).toContain("page=2");
    await select(0, "archived");
    await select(1, "sms");
    await select(2, "subject");
    await click("Search");
    expect(request.mock.calls[1][0]).toContain("status=archived&channel=sms&sort=subject");
    expect(button("Edit")).toBeUndefined();
    await click("Restore template");
    expect(div.textContent).toContain("Restore this template as inactive?");
    await click("Restore template");
    expect(request.mock.calls[2][0]).toBe(path + "/1/restore");
    expect(request.mock.calls[2][1].method).toBe("PATCH");
});

async function type(field: string, value: string) {
    const input = div.querySelector<HTMLInputElement | HTMLTextAreaElement>("[name=" + field + "]")!;
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(input), "value")!.set!.call(input, value);
        input.dispatchEvent(new Event("input", { bubbles: true }));
    });
}

it("previews sample values as plain text and keeps input after validation", async () => {
    request.mockResolvedValueOnce(Response.json({ errors: { subject: ["Invalid"] } }, { status: 422 }));
    await render();
    await click("Add template");
    await select(2, "en");
    await type("subject", "Hi {{clinic_name}}");
    await type("body_template", "Visit {{appointment_time}} <img>");
    expect(div.querySelector("section")?.textContent).toContain("Hi Demo clinic");
    expect(div.querySelector("section")?.textContent).toContain("Visit 09:30 <img>");
    expect(div.querySelector("img")).toBeNull();
    await click("Save");
    expect(JSON.parse(request.mock.calls[0][1].body)).toMatchObject({ locale_code: "en", subject: "Hi {{clinic_name}}", is_active: false });
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Invalid");
    expect(div.querySelector<HTMLInputElement>("[name=subject]")?.value).toBe("Hi {{clinic_name}}");
});

it("edits without a client clinic id and clears content on denial", async () => {
    request.mockResolvedValueOnce(Response.json({}, { status: 403 }));
    await render();
    await click("Edit");
    await type("subject", "Corrected");
    await click("Save");
    expect(request.mock.calls[0][1].method).toBe("PUT");
    const { id, ...fields } = row;
    expect(JSON.parse(request.mock.calls[0][1].body)).toEqual({ ...fields, subject: "Corrected" });
    expect(div.textContent).toBe("Access denied");
});

it("hides archive for active templates", async () => {
    await render({ ...listing, data: [{ ...row, is_active: true }] });
    expect(button("Archive template")).toBeUndefined();
});

it("hides unavailable actions and prevents repeated submissions", async () => {
    await render(listing, { view: true });
    expect(button("Archive template")).toBeUndefined();
    expect(button("Edit")).toBeUndefined();
    request.mockReturnValueOnce(new Promise(() => {}));
    await click("Search");
    expect(button("Search")?.closest("fieldset")?.disabled).toBe(true);
    await click("Search");
    expect(request).toHaveBeenCalledOnce();
    expect(div.textContent).toContain("Loading…");
});

it("archives an inactive template only after confirmation", async () => {
    request.mockResolvedValueOnce(Response.json({ id: 1 }))
        .mockResolvedValueOnce(Response.json({ ...listing, data: [], last_page: 1, total: 0 }));
    await render();
    await click("Archive template");
    expect(request).not.toHaveBeenCalled();
    expect(div.textContent).toContain("Archive this template?");
    await click("Archive template");
    expect(request.mock.calls[0][1].method).toBe("DELETE");
    expect(div.textContent).toContain("No notification templates found.");
});
