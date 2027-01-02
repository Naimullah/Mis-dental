// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import SafetyReviews from "@/pages/clinic/prescriptions/safety-reviews";

vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));

const path = "/rx/4/safety-reviews";
const close = vi.fn();
const request = vi.fn();
const sample = {
    medicine_name_snapshot: "Synthetic only", dose: "1 demo unit", strength: "2 demo units", duration: "3 demo days",
    route: "Fixture", frequency: "Fixture interval", quantity: "1.2000", quantity_unit: "demo unit", instructions: "Fixture instructions",
};
const listing = {
    version: "original", status: "draft", can: { create: true, resolve: true, override: true, complete: true },
    items: [sample], allergies: [{ id: 45, substance_name: "Synthetic allergy", reaction: "Fixture", severity: "mild", status: "inactive" }],
    medications: [{ medication_name: "Fixture medication", dose_text: "Demo", frequency_text: "Demo", status: "stopped", started_on: "2026-01-02" }],
    reviews: Array.from({ length: 6 }, (_, index) => ({
        id: index + 1, warning_type: "other", review_status: index ? "pending" : "resolved", finding_text: "Finding " + (index + 1),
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
    await act(async () => root.render(<SafetyReviews path={path} close={close} />));
}
async function select(index: number, value: string) {
    const el = div.querySelectorAll("select")[index];
    await act(async () => {
        el.value = value;
        el.dispatchEvent(new Event("change", { bubbles: true }));
    });
}

it("shows the current evidence and keeps search, filters, order and pagination local", async () => {
    request.mockResolvedValueOnce(Response.json(listing));
    await render();
    expect(div.querySelector("section")?.dir).toBe("rtl");
    for (const text of ["Synthetic allergy", "Inactive", "Fixture medication", "Stopped", "Fixture instructions", "1.2000"]) {
        expect(div.textContent).toContain(text);
    }
    expect(div.querySelectorAll("article")).toHaveLength(5);
    expect(button("Complete review")).toBeUndefined();
    await click("Next");
    expect(div.querySelector("article")?.textContent).toContain("Finding 1");
    await select(1, "resolved");
    expect(div.querySelectorAll("article")).toHaveLength(1);
    await select(1, "");
    await select(2, "oldest");
    expect(div.querySelector("article")?.textContent).toContain("Finding 1");
    const search = div.querySelector<HTMLInputElement>("input[type=search]")!;
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(search, "FINDING 3");
        search.dispatchEvent(new Event("input", { bubbles: true }));
    });
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(div.querySelector("article")?.textContent).toContain("Finding 3");
    expect(button("Complete review")).toBeUndefined();
    expect(request).toHaveBeenCalledOnce();
    expect(request.mock.calls[0][0]).toBe(path);
    expect(request.mock.calls[0][1].cache).toBe("no-store");
});

it("posts an allergy warning only in the body and reloads the review", async () => {
    request.mockResolvedValueOnce(Response.json({ ...listing, reviews: [] }))
        .mockResolvedValueOnce(Response.json({ id: 1 }, { status: 201 }))
        .mockResolvedValueOnce(Response.json(listing));
    await render();
    expect(div.textContent).toContain("No matching reviews.");
    await select(0, "allergy");
    await select(1, "45");
    div.querySelector<HTMLTextAreaElement>("[name=finding_text]")!.value = "Sensitive finding";
    await click("Record warning");
    expect(request.mock.calls[1][0]).toBe(path);
    expect(JSON.parse(request.mock.calls[1][1].body)).toEqual({
        version: "original", warning_type: "allergy", patient_allergy_id: "45", finding_text: "Sensitive finding",
    });
    expect(div.querySelectorAll("article")).toHaveLength(5);
    await click("Back to prescription");
    expect(close).toHaveBeenCalledOnce();
});

it.each(["Resolve", "Override"])("submits a separate reason to %s and preserves validation feedback", async (action) => {
    request.mockResolvedValueOnce(Response.json(listing))
        .mockResolvedValueOnce(Response.json({ errors: { decision_reason: ["Invalid decision"] } }, { status: 422 }));
    await render();
    const reason = div.querySelector<HTMLTextAreaElement>("[name=decision_reason]")!;
    reason.value = "Fixture reason";
    await click(action);
    expect(request.mock.calls[1][0]).toBe(path + "/6/" + action.toLowerCase());
    expect(request.mock.calls[1][1].method).toBe("PATCH");
    expect(JSON.parse(request.mock.calls[1][1].body)).toEqual({ version: "original", decision_reason: "Fixture reason" });
    expect(reason.value).toBe("Fixture reason");
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Invalid decision");
});

it("requires confirmation and clears clinical details on access denial", async () => {
    request.mockResolvedValueOnce(Response.json({ ...listing, reviews: [], can: { complete: true } }))
        .mockResolvedValueOnce(Response.json({}, { status: 403 }));
    await render();
    div.querySelector<HTMLTextAreaElement>("[name=finding_text]")!.value = "Fixture summary";
    await click("Complete review");
    expect(request).toHaveBeenCalledOnce();
    div.querySelector<HTMLInputElement>("[name=confirmed]")!.click();
    await click("Complete review");
    expect(request.mock.calls[1][0]).toBe(path + "/complete");
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Access denied");
    expect(div.textContent).not.toContain("Synthetic allergy");
    expect(div.querySelector("form")).toBeNull();
});

it("shows read-only history and hides unavailable actions", async () => {
    request.mockResolvedValueOnce(Response.json({ ...listing, status: "signed", can: {} }));
    await render();
    expect(div.textContent).toContain("Finding 6");
    expect(div.querySelector("form")).toBeNull();
});

it("shows a loading state without clinical controls", async () => {
    request.mockReturnValueOnce(new Promise(() => {}));
    await render();
    expect(div.textContent).toContain("Loading…");
    expect(div.querySelector("form")).toBeNull();
});
