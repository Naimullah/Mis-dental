// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import Deliveries from "@/pages/clinic/notification-deliveries";

vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));
vi.mock("@inertiajs/react", () => ({ Head: () => null }));

const path = "/clinic/50/notification-deliveries";
const request = vi.fn();
const row = { id: 1, channel: "email", status: "queued", attempted_at: "2026-12-31 10:00:00",
    recipient_masked: "***@***", locale_code_snapshot: "en", delivered_at: null, error_code: null };
const listing = { current_page: 1, last_page: 2, total: 11, data: [row] };
const grants = { view: true, queue: true, accept: true, confirm: true, fail: true, cancel: true };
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

async function render(initial: Parameters<typeof Deliveries>[0]["initial"] = listing, abilities: Record<string, boolean> = grants) {
    await act(async () => root.render(<Deliveries path={path} initial={initial} filters={{}} abilities={abilities}
        events={["appointment_reminder"]} channels={["email", "sms"]} branchName="Main" />));
}

it("keeps the operation key on a queue retry and only posts approved inputs", async () => {
    await render();
    request.mockResolvedValueOnce(Response.json({ errors: { delivery: ["Invalid"] } }, { status: 422 }))
        .mockResolvedValueOnce(Response.json({ id: 1 })).mockResolvedValueOnce(Response.json(listing));
    await click("Queue delivery");
    div.querySelector<HTMLInputElement>("[name=appointment_no]")!.value = "AP-001";
    await click("Queue delivery");
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Invalid");
    await click("Queue delivery");
    const body = JSON.parse(request.mock.calls[0][1].body);
    expect(body).toEqual({ appointment_no: "AP-001", channel: "email", event_code: "appointment_reminder", request_key: expect.any(String) });
    expect(request.mock.calls[1][1].body).toBe(request.mock.calls[0][1].body);
    expect(div.textContent).toContain("Delivery recorded");
});

it("limits provider controls and clears the page on denial", async () => {
    await render(listing, { view: true, cancel: true });
    expect(button("Simulate acceptance")).toBeUndefined();
    expect(button("Queue delivery")).toBeUndefined();
    request.mockResolvedValueOnce(Response.json({}, { status: 403 }));
    await click("Cancel delivery");
    expect(request).not.toHaveBeenCalled();
    await click("Cancel delivery");
    expect(request.mock.calls[0][0]).toBe(path + "/1/cancel");
    expect(request.mock.calls[0][1].method).toBe("PATCH");
    expect(div.textContent).toBe("Access denied");
});

it("shows only legal named actions and no terminal edits", async () => {
    await render({ ...listing, data: [{ ...row, status: "sent" }] });
    expect(button("Cancel delivery")).toBeUndefined();
    expect(button("Simulate acceptance")).toBeUndefined();
    request.mockResolvedValueOnce(Response.json({ id: 1 }))
        .mockResolvedValueOnce(Response.json({ ...listing, data: [{ ...row, status: "delivered" }] }));
    await click("Simulate delivery");
    await click("Simulate delivery");
    expect(request.mock.calls[0][0]).toBe(path + "/1/simulate-confirm");
    expect(div.querySelector("article button")).toBeNull();
});

it("uses error codes without a free-text error field", async () => {
    await render();
    request.mockResolvedValueOnce(Response.json({ id: 1 })).mockResolvedValueOnce(Response.json(listing));
    await click("Simulate failure");
    div.querySelector<HTMLSelectElement>("[name=error_code]")!.value = "timeout";
    await click("Simulate failure");
    expect(JSON.parse(request.mock.calls[0][1].body)).toEqual({ error_code: "timeout" });
});

it("filters and pages in RTL and displays empty results", async () => {
    await render();
    expect(div.querySelector("main")?.dir).toBe("rtl");
    request.mockResolvedValueOnce(Response.json(listing))
        .mockResolvedValueOnce(Response.json({ ...listing, data: [], total: 0, last_page: 1 }));
    div.querySelector<HTMLSelectElement>("[name=status]")!.value = "queued";
    await click("Search");
    await click("Next");
    expect(request.mock.calls[1][0]).toContain("status=queued");
    expect(request.mock.calls[1][0]).toContain("page=2");
    expect(div.textContent).toContain("No deliveries found.");
});

it("blocks double submission while loading", async () => {
    await render();
    request.mockReturnValueOnce(new Promise(() => {}));
    await click("Search");
    await click("Search");
    expect(request).toHaveBeenCalledOnce();
    expect(div.textContent).toContain("Loading…");
});
