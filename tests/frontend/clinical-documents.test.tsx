// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import ClinicalDocuments from "@/pages/clinic/patients/clinical-documents";

vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));
vi.mock("@inertiajs/react", () => ({ Head: () => null, Link: "a" }));

const path = "/documents";
const request = vi.fn();
const row = {
    id: 1, original_name: "Synthetic.png", document_type: "radiograph" as const, status: "active" as const,
    captured_at: "2026-01-03 04:00:00", created_at: "2026-01-04 04:00:00", mime_type: "image/png", size_bytes: 68,
    uploaded_by: 1, content_locale_code: null, examination_id: null, session_id: null,
};
const listing = {
    patientNo: "PT-01", can: { download: true, upload: true, supersede: true, "mark-error": true },
    documents: [row], sources: { examination_id: [5], session_id: [3] }, languages: ["en", "fa-AF"],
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

async function render(initial: Parameters<typeof ClinicalDocuments>[0]["initial"] = listing) {
    await act(async () => root.render(<ClinicalDocuments path={path} profile="/profile" initial={initial} />));
}
async function select(index: number, value: string) {
    const el = div.querySelectorAll("select")[index];
    await act(async () => {
        el.value = value;
        el.dispatchEvent(new Event("change", { bubbles: true }));
    });
}


it("keeps search and paging local, filters status and sorts by capture time", async () => {
    await render({ ...listing, documents: Array.from({ length: 9 }, (_, i) => ({
        ...row, id: i + 1, original_name: "Fixture " + (i + 1), status: i ? "active" : "superseded",
    })) });
    expect(div.querySelector("main")?.dir).toBe("rtl");
    expect(div.querySelectorAll("article")).toHaveLength(8);
    await click("Next");
    expect(div.querySelector("article")?.textContent).toContain("Fixture 9");
    await select(1, "superseded");
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(button("Download")).toBeUndefined();
    expect(button("Supersede")).toBeUndefined();
    await select(1, "");
    await select(2, "oldest");
    expect(div.querySelector("article")?.textContent).toContain("Fixture 9");
    const search = div.querySelector<HTMLInputElement>("input[type=search]")!;
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(search, "FIXTURE 3");
        search.dispatchEvent(new Event("input", { bubbles: true }));
    });
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(div.textContent).toContain("Fixture 3");
    expect(request).not.toHaveBeenCalled();
});

it("posts multipart fields without storage metadata and shows validation", async () => {
    await render({ ...listing, documents: [] });
    expect(div.textContent).toContain("No matching clinical documents.");
    await click("Upload document");
    await select(0, "clinical_photo");
    request.mockResolvedValueOnce(Response.json({ errors: { file: ["Invalid image"] } }, { status: 422 }));
    const form = div.querySelector("form")!;
    await act(async () => { form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
    const [url, options] = request.mock.calls[0];
    expect(url).toBe(path);
    expect(options.body.get("document_type")).toBe("clinical_photo");
    expect(options.body.has("storage_key")).toBe(false);
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Invalid image");
    expect(div.querySelector("form")).toBe(form);
});

it("uses the named correction endpoint and reloads retained history", async () => {
    await render();
    request.mockResolvedValueOnce(Response.json({ id: 1 }))
        .mockResolvedValueOnce(Response.json({ ...listing, documents: [{ ...row, status: "entered_in_error" }] }));
    await click("Mark entered in error");
    await select(0, "wrong_file");
    await click("Mark entered in error");
    expect(request.mock.calls[0][0]).toBe(path + "/1/mark-error");
    expect(request.mock.calls[0][1].method).toBe("PATCH");
    expect(JSON.parse(request.mock.calls[0][1].body)).toEqual({ reason: "wrong_file" });
    expect(div.textContent).toContain("Entered in error");
    expect(button("Mark entered in error")).toBeUndefined();
});

it("clears file names when download access is revoked", async () => {
    request.mockResolvedValueOnce(Response.json({}, { status: 403 }));
    await render();
    await click("Download");
    expect(request.mock.calls[0][0]).toBe(path + "/1/download");
    expect(request.mock.calls[0][1].cache).toBe("no-store");
    expect(div.textContent).toContain("Access denied");
    expect(div.textContent).not.toContain("Synthetic.png");
});

it("blocks duplicate submissions while a download is pending", async () => {
    request.mockReturnValueOnce(new Promise(() => {}));
    await render();
    await click("Download");
    expect(div.textContent).toContain("Loading…");
    expect(button("Download")?.disabled).toBe(true);
    expect(request).toHaveBeenCalledOnce();
});

it("restricts sensitive actions to granted permissions", async () => {
    await render({ ...listing, can: {} });
    expect(div.textContent).toContain("Synthetic.png");
    expect(div.querySelector("button")).toBeNull();
});

const tooth = (id: number, code: string) => ({
    id, tooth_code: code, display_code: code, tooth_name: "Tooth " + code, dentition_type: "permanent",
});
const tagged = {
    ...listing, teeth: [tooth(1, "11"), tooth(2, "12")], can: { ...listing.can, teeth: true, teeth_create: true },
    documents: [{ ...row, teeth: [tooth(1, "11")] }],
};
const boxes = () => Array.from(div.querySelectorAll<HTMLInputElement>("input[type=checkbox]"));

it("adds only missing teeth and cannot remove linked ones", async () => {
    await render(tagged);
    expect(div.textContent).toContain("Teeth 11");
    await click("Add teeth");
    expect(boxes().map((box) => box.value)).toEqual(["2"]);
    await click("Add teeth");
    expect(request).not.toHaveBeenCalled();
    expect(div.querySelector("[role=alert]")?.textContent).toBe("Choose teeth from the tooth list.");
    request.mockResolvedValueOnce(Response.json({ id: 1 })).mockResolvedValueOnce(Response.json(tagged));
    await act(async () => boxes()[0].click());
    await click("Add teeth");
    expect(request.mock.calls[0][0]).toBe(path + "/1/teeth");
    expect(request.mock.calls[0][1].method).toBe("PATCH");
    expect(JSON.parse(request.mock.calls[0][1].body)).toEqual({ tooth_ids: [2] });
});

it("preselects the old teeth on a replacement and posts them as tooth_ids", async () => {
    await render(tagged);
    await click("Supersede");
    expect(boxes().filter((box) => box.checked).map((box) => box.value)).toEqual(["1"]);
    request.mockResolvedValueOnce(Response.json({ errors: { file: ["Invalid image"] } }, { status: 422 }));
    await act(async () => { div.querySelector("form")!.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })); });
    const body = request.mock.calls[0][1].body as FormData;
    expect(body.getAll("tooth_ids[]")).toEqual(["1"]);
    expect(body.has("tooth")).toBe(false);
});
