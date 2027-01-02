// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import ToothEvents from "@/pages/clinic/patients/tooth-events";

const router = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock("@inertiajs/react", () => ({ router, Head: () => null, Link: "a" }));
vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ t: (key: string) => key, direction: "rtl" }) }));

const path = "/patients/1/tooth-events";
const tooth = {
    number: "11", tooth_code: "11", event_id: 8, tooth_status_code: "TEST",
    english_name: "Synthetic status", occurred_at: "2026-01-01 10:00:00",
};
const row = {
    ...tooth, id: 7, recorded_by: 32, event_type: "procedure" as const, number: null,
    procedure_status: "entered_in_error", procedure_id: 2, examination_id: null,
};
const props = {
    profile: "/patients/1", patientNo: "PT-000001", numbering: "fdi", path,
    filters: { q: "TEST" }, chart: [tooth],
    events: {
        data: [row], current_page: 1, total: 11, last_page: 2, per_page: 10,
        from: 1, to: 10, prev_page_url: null, next_page_url: path + "?page=2",
    },
};
let div: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

beforeEach(() => {
    router.get.mockClear();
    div = document.createElement("div");
    document.body.appendChild(div);
    root = createRoot(div);
});

afterEach(async () => {
    await act(async () => root.unmount());
    div.remove();
});

it("keeps the dental orientation fixed and displays historical errors without write controls", async () => {
    await act(async () => root.render(<ToothEvents {...props} />));
    expect(div.querySelector("main")?.dir).toBe("rtl");
    expect(div.querySelector("section [dir=ltr]")?.textContent).toContain("11");
    expect(div.querySelector("article")?.textContent).toContain("Entered in error");
    expect(div.querySelector("article")?.textContent).toContain("Patient-level event");
    expect(div.querySelector("article button")).toBeNull();
    await act(async () => div.querySelector<HTMLButtonElement>("nav button:last-child")!.click());
    expect(router.get).toHaveBeenCalledWith(path, { q: "TEST", page: 2 }, expect.anything());
});

it("submits a new filter, disables controls while loading and shows validation feedback", async () => {
    await act(async () => root.render(<ToothEvents {...props} />));
    div.querySelector<HTMLInputElement>("[name=q]")!.value = " 11 ";
    div.querySelector<HTMLSelectElement>("[name=source]")!.value = "procedure";
    await act(async () => div.querySelector("form")!.requestSubmit());
    expect(router.get).toHaveBeenCalledWith(path, { q: "11", source: "procedure", sort: "newest" }, expect.anything());
    expect(div.querySelector("fieldset")?.disabled).toBe(true);
    expect(div.textContent).toContain("Loading…");
    const callbacks = router.get.mock.calls[0][2];
    await act(async () => {
        callbacks.onError({ to: "Invalid" });
        callbacks.onFinish();
    });
    expect(div.querySelector("[role=alert]")?.textContent).toContain("date range");
    expect(div.querySelector("fieldset")?.disabled).toBe(false);
});

it("keeps an empty timeline separate from the current chart and resets filters", async () => {
    await act(async () => root.render(<ToothEvents {...props} events={{ ...props.events, total: 0, data: [], last_page: 1 }} />));
    expect(div.textContent).toContain("No tooth events found.");
    expect(div.textContent).toContain("Synthetic status");
    expect(div.querySelector("nav")).toBeNull();
    await act(async () => div.querySelector<HTMLButtonElement>("form button[type=button]")!.click());
    expect(router.get).toHaveBeenCalledWith(path, {}, expect.anything());
});
