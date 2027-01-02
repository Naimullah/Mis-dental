// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import Prescriptions from "@/pages/clinic/prescriptions/index";
import { printPrescription } from "@/pages/clinic/prescriptions/print-prescription";

const router = vi.hoisted(() => ({ get: vi.fn(), reload: vi.fn() }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null }));
vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));

const request = vi.fn();
const row = {
    id: 8, patient_id: 1, patient_no: "PT-01", dentist_id: 3, prescription_no: "RX-42",
    status: "draft" as const, prescribed_at: "2026-01-03 04:00:00",
};
const detail = {
    ...row, notes: "Synthetic only", version: "original", canSign: true, editable: true, prescriber: true,
};
const props = {
    base: "/rx", branchName: "Demo", filters: { q: "RX" }, languages: ["en"],
    dentists: [{ id: 3, first_name: "Demo", last_name: "Dentist" }],
    evidenceAvailable: false,
    can: { create: true, detail: true, "cancel-draft": true, print: true, "cancel-signed": true },
    prescriptions: {
        data: [row], current_page: 1, last_page: 2, total: 11,
        per_page: 10, from: 1, to: 10, prev_page_url: null, next_page_url: "/rx?page=2",
    },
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
    vi.restoreAllMocks();
});

const button = (text: string) => Array.from(document.querySelectorAll("button")).find((b) => b.textContent === text);
async function choose(text: string) {
    await act(async () => button(text)!.click());
}
async function render() {
    await act(async () => root.render(<Prescriptions {...props} />));
}

it("keeps notes out of the list and restricts unavailable issuance even for a prescriber", async () => {
    request.mockResolvedValueOnce(Response.json(detail));
    await render();
    expect(div.querySelector("main")?.dir).toBe("rtl");
    expect(request).not.toHaveBeenCalled();
    await choose("View prescription");
    expect(document.body.textContent).toContain("Synthetic only");
    expect(button("Sign prescription")?.disabled).toBe(true);
    expect(button("Print prescription")).toBeUndefined();
    await choose("Edit draft");
    const notes = document.querySelector("textarea")!;
    expect(notes.value).toBe(detail.notes);
    notes.value = "Changed";
    request.mockResolvedValueOnce(Response.json({ errors: { version: ["Reopen the draft"] } }, { status: 422 }));
    await choose("Save draft");
    expect(request.mock.calls[1][1].method).toBe("PUT");
    expect(JSON.parse(request.mock.calls[1][1].body)).toMatchObject({ version: "original", notes: "Changed" });
    expect(document.querySelector("[role=alert]")?.textContent).toContain("Reopen the draft");
});

it("requires a reason and sends only that code and the version when cancelling", async () => {
    request.mockResolvedValueOnce(Response.json(detail)).mockResolvedValueOnce(Response.json({}));
    await render();
    await choose("View prescription");
    await choose("Cancel draft");
    const reason = document.querySelector<HTMLSelectElement>("select[name=reason]")!;
    expect(reason.required).toBe(true);
    reason.value = "duplicate";
    await choose("Cancel draft");
    expect(request.mock.calls[1][0]).toBe("/rx/8/cancel-draft");
    expect(JSON.parse(request.mock.calls[1][1].body)).toEqual({ reason: "duplicate", version: "original" });
    expect(router.reload).toHaveBeenCalledOnce();
});

it("shows a denied detail state and never displays the returned content", async () => {
    request.mockResolvedValueOnce(Response.json(detail, { status: 403 }));
    await render();
    await choose("View prescription");
    expect(document.querySelector("[role=alert]")?.textContent).toBe("Access denied");
    expect(document.body.textContent).not.toContain(detail.notes);
    expect(button("Edit draft")).toBeUndefined();
});

it("shows empty and loading states and retains the search on pagination", async () => {
    await render();
    await choose("Next");
    expect(router.get).toHaveBeenCalledWith("/rx", { q: "RX", page: 2 }, expect.anything());
    expect(div.textContent).toContain("Loading…");
    await act(async () => router.get.mock.calls[0][2].onFinish());
    await act(async () => root.render(<Prescriptions {...props} can={{}} prescriptions={{ ...props.prescriptions, data: [], total: 0, last_page: 1 }} />));
    expect(div.textContent).toContain("No prescriptions found.");
    expect(button("New prescription")).toBeUndefined();
});

it("creates a separate text-only print document and removes it immediately", () => {
    // The test DOM disables iframe navigation. Give the print frame its own document.
    const doc = document.implementation.createHTMLDocument();
    const print = vi.fn();
    const remove = vi.fn();
    vi.spyOn(document.body, "appendChild").mockImplementation((node) => {
        if (node instanceof HTMLIFrameElement) {
            Object.defineProperty(node, "contentWindow", { value: { document: doc, print } });
            node.remove = remove;
        }
        return node;
    });
    const data = {
        ...detail, signed_at: "2026-01-04 04:00:00", signed_by: 42, authored_locale_code: "en",
        items: [{ medicine_name_snapshot: "Synthetic item", instructions: "<img src=x>" }],
    };
    printPrescription(data, (s) => s, "rtl");
    expect(print).toHaveBeenCalledOnce();
    expect(remove).toHaveBeenCalledOnce();
    expect(doc.querySelector("img")).toBeNull();
    expect(doc.documentElement.dir).toBe("rtl");
    const printed = doc.body.textContent;
    expect(printed).toContain("<img src=x>");
    expect(printed).toContain("RX-42");
    expect(printed).not.toContain(detail.notes);
    expect(document.querySelector("iframe")).toBeNull();
});
