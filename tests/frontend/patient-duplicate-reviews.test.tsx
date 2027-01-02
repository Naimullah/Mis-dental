// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import PatientDuplicateReviews from "@/components/patients/patient-duplicate-reviews";

const router = vi.hoisted(() => ({ post: vi.fn(), patch: vi.fn() }));
vi.mock("@inertiajs/react", () => ({ router, Link: "a" }));
vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "ltr" }) }));

const reviews = Array.from({ length: 6 }, (_, index) => ({
    id: 6 - index,
    other_id: index + 2,
    patient_no: "PT-00000" + (index + 2),
    result: index === 0 ? null : "distinct",
    reviewed_at: index === 0 ? null : "2026-01-01 10:00:00",
}));
const url = "/patients/1/duplicate-reviews";
const request = vi.fn();
let div: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

beforeEach(() => {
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

async function render(canOpen = false, canDecide = false, rows = reviews) {
    await act(async () => root.render(
        <PatientDuplicateReviews reviews={rows} base="/patients" url={url} canOpen={canOpen} canDecide={canDecide} />,
    ));
}

async function choose(select: HTMLSelectElement, value: string) {
    await act(async () => {
        select.value = value;
        select.dispatchEvent(new Event("change", { bubbles: true }));
    });
}

it("opens a pair without decision rights and shows validation feedback", async () => {
    await render(true, false, []);
    expect(div.textContent).toContain("No duplicate reviews.");
    await render(true);
    expect(div.querySelector("select[name=result]")).toBeNull();
    const number = div.querySelector<HTMLInputElement>("[name=patient_no]")!;
    number.value = "PT-000008";
    await act(async () => number.form!.requestSubmit());
    expect(router.post).toHaveBeenCalledWith(url, { patient_no: number.value }, expect.anything());
    expect(div.textContent).toContain("Loading…");
    const callbacks = router.post.mock.calls[0][2];
    await act(async () => {
        callbacks.onError({ patient_no: "Invalid pair" });
        callbacks.onFinish();
    });
    expect(div.querySelector('[role="alert"]')?.textContent).toBe("Invalid pair");
});

it("submits one pending decision and resets the notes after success", async () => {
    await render(false, true);
    expect(div.querySelector("[name=patient_no]")).toBeNull();
    expect(div.querySelectorAll("form")).toHaveLength(1);
    await choose(div.querySelector("select[name=result]")!, "inconclusive");
    const notes = div.querySelector<HTMLInputElement>("[name=notes]")!;
    notes.value = "Synthetic decision";
    await act(async () => notes.form!.requestSubmit());
    expect(router.patch).toHaveBeenCalledWith(url + "/6",
        { result: "inconclusive", notes: "Synthetic decision" }, expect.anything());
    await act(async () => {
        router.patch.mock.calls[0][2].onSuccess();
        router.patch.mock.calls[0][2].onFinish();
    });
    expect(notes.value).toBe("");
    expect(div.textContent).toContain("Changes saved.");
});

it("paginates, filters and sorts by review opening order without fetching notes", async () => {
    await render();
    expect(div.querySelectorAll("article")).toHaveLength(5);
    await act(async () => div.querySelectorAll<HTMLButtonElement>("nav button")[1].click());
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(div.textContent).toContain("PT-000007");
    const [filter, order] = div.querySelectorAll("select");
    await choose(filter, "pending");
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(div.textContent).toContain("PT-000002");
    await choose(filter, "distinct");
    await choose(order, "oldest");
    expect(div.querySelector("article")?.textContent).toContain("PT-000007");
    const search = div.querySelector<HTMLInputElement>("input[type=search]")!;
    async function find(value: string) {
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(search, value);
            search.dispatchEvent(new Event("input", { bubbles: true }));
        });
    }
    await find("pt-000003");
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(div.querySelector("article a")?.getAttribute("href")).toBe("/patients/3");
    await find("missing");
    expect(div.textContent).toContain("No reviews found.");
    expect(request).not.toHaveBeenCalled();
});

it("loads details on demand, discards closed notes and handles revoked access", async () => {
    await render();
    expect(div.querySelector("form")).toBeNull();
    expect(request).not.toHaveBeenCalled();
    const button = div.querySelector<HTMLButtonElement>("button[aria-expanded]")!;
    request.mockResolvedValueOnce({ ok: true, json: async () => ({ notes: "Private fixture" }) });
    await act(async () => button.click());
    expect(request).toHaveBeenCalledWith(url + "/5/notes", expect.objectContaining({ cache: "no-store" }));
    expect(div.textContent).toContain("Private fixture");
    await act(async () => button.click());
    expect(div.textContent).not.toContain("Private fixture");
    request.mockResolvedValueOnce({ ok: false, status: 403 });
    await act(async () => button.click());
    expect(div.querySelector('[role="alert"]')?.textContent).toBe("Access denied");
    expect(div.textContent).not.toContain("Private fixture");
});
