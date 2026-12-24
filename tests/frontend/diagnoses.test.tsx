// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import Diagnoses from "@/pages/clinic/diagnoses/index";
import type { Props, Row } from "@/pages/clinic/diagnoses/index";

const router = vi.hoisted(() => ({ get: vi.fn(), reload: vi.fn() }));

vi.mock("@inertiajs/react", () => ({ Head: () => null, router }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        t: (message: string, values?: Record<string, string | number>) =>
            Object.entries(values ?? {}).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
        direction: "rtl",
    }),
}));

const BASE = "/clinics/1/branches/2/diagnoses";
const teeth = [
    { id: 1, tooth_code: "16", tooth_name: "Upper right first molar" },
    { id: 2, tooth_code: "21", tooth_name: "Upper left central incisor" },
];
const dentists = [{ id: 4, first_name: "Demo", last_name: "Dentist" }];
const row = (id: number, more: Partial<Row> = {}): Row => ({
    id,
    examination_id: 7,
    patient_id: 3,
    patient_no: `PT-00000${id}`,
    dentist_id: 4,
    tooth_id: 1,
    status: "provisional",
    created_at: "2026-12-19 04:00:00",
    ...more,
});

function mount(props: Partial<Props> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <Diagnoses
                base={BASE}
                branchName="Main branch"
                diagnoses={
                    {
                        data: [
                            row(1),
                            row(2, { tooth_id: null, status: "confirmed" }),
                            row(3, { status: "entered_in_error" }),
                        ],
                        current_page: 2,
                        last_page: 3,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                teeth={teeth}
                dentists={dentists}
                canCreate
                {...props}
            />,
        ),
    );

    return container;
}

const respond = (status: number, body: unknown = {}) =>
    ({ ok: status < 400, status, json: async () => body }) as Response;
const flush = () => act(async () => void (await new Promise((r) => setTimeout(r, 200))));
const click = (el: Element | null | undefined) =>
    act(() => void el?.dispatchEvent(new MouseEvent("click", { bubbles: true })));
const button = (label: string) =>
    [...document.body.querySelectorAll("button")].find((b) => b.textContent === label);

window.confirm = () => true;

afterEach(() => {
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    router.get.mockReset();
    router.reload.mockReset();
});

const detail = (more: object = {}) => ({
    ...row(1),
    diagnosis_code: "DENTAL_CARIES",
    code_name: "Dental caries",
    diagnosis_text: "Private diagnosis text",
    authored_locale_code: "fa-AF",
    events: [{ id: 1, from_status: null, to_status: "provisional", occurred_at: "2026-12-19 04:00:00" }],
    abilities: { confirm: true, resolve: true, void: true },
    ...more,
});

describe("Diagnoses page", () => {
    it("lists diagnoses right to left with tooth, dentist, time and status, and never code or text", () => {
        mount();
        const text = document.body.textContent ?? "";

        expect(document.querySelector("main")?.getAttribute("dir")).toBe("rtl");
        expect(document.querySelector("main header h2")?.textContent).toBe("Diagnoses");
        expect(document.querySelectorAll("main table th[scope=col]")).toHaveLength(5);
        expect(document.querySelector("tbody button")?.getAttribute("aria-haspopup")).toBe("dialog");
        expect(text).toContain("Diagnoses");
        expect(text).toContain("Main branch");
        expect(text).toContain("16 · Upper right first molar");
        expect(text).toContain("Whole mouth");
        expect(text).toContain("Demo Dentist");
        expect(text).toContain("Provisional");
        expect(text).toContain("Entered in error");
        expect(text).toContain("Page 2 of 3");
        expect(text).not.toContain("Private diagnosis text");
        expect(text).not.toContain("DENTAL_CARIES");
    });

    it("shows the new diagnosis button only with create permission, and an empty state", () => {
        mount({ canCreate: false, diagnoses: { data: [], current_page: 1, last_page: 1, per_page: 25 } as never });
        expect(button("New diagnosis")).toBeUndefined();
        expect(document.body.textContent).toContain("No diagnoses found.");
    });

    it("searches, resets and pages through the server", () => {
        mount();
        const form = document.querySelector("form") as HTMLFormElement;
        (form.querySelector('input[name="q"]') as HTMLInputElement).value = "PT-1";
        (form.querySelector('select[name="status"]') as HTMLSelectElement).value = "confirmed";
        act(() => void form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            expect.objectContaining({ q: "PT-1", status: "confirmed", dir: "desc", sort: "created_at" }),
            expect.anything(),
        );
        click(button("Reset"));
        expect(router.get).toHaveBeenLastCalledWith(BASE, {}, expect.anything());
        click(button("Next"));
        expect(router.get).toHaveBeenLastCalledWith(BASE, { page: 3 }, expect.anything());
        click(button("Previous"));
        expect(router.get).toHaveBeenLastCalledWith(BASE, { page: 1 }, expect.anything());
    });

    it("opens a diagnosis, shows code, text and history, and confirms it with its own button", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, detail()))
            .mockResolvedValueOnce(respond(200, { id: 1, status: "confirmed" }))
            .mockResolvedValueOnce(
                respond(
                    200,
                    detail({
                        status: "confirmed",
                        abilities: { confirm: false, resolve: true, void: true },
                        events: [
                            { id: 1, from_status: null, to_status: "provisional", occurred_at: "2026-12-19 04:00:00" },
                            { id: 2, from_status: "provisional", to_status: "confirmed", occurred_at: "2026-12-19 05:00:00" },
                        ],
                    }),
                ),
            );
        vi.stubGlobal("fetch", fetcher);
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();

        expect(document.body.textContent).toContain("Private diagnosis text");
        expect(document.body.textContent).toContain("Dental caries");
        expect(button("Confirm")).toBeDefined();
        expect(button("Resolve")).toBeDefined();
        expect(button("Mark as entered in error")).toBeDefined();
        click(button("Confirm"));
        await flush();

        expect(fetcher.mock.calls[1][0]).toBe(`${BASE}/1/confirm`);
        expect((fetcher.mock.calls[1][1] as RequestInit).method).toBe("PATCH");
        expect(router.reload).toHaveBeenCalledWith({ only: ["diagnoses"] });
        expect(button("Confirm")).toBeUndefined();
        expect(document.body.querySelectorAll("ol li")).toHaveLength(2);
    });

    it("hides every action when the user may not act, and marks entered in error after confirmation", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, detail({ abilities: { confirm: false, resolve: false, void: false } })));
        vi.stubGlobal("fetch", fetcher);
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();
        expect(button("Confirm")).toBeUndefined();
        expect(button("Resolve")).toBeUndefined();
        expect(button("Mark as entered in error")).toBeUndefined();

        document.body.innerHTML = "";
        const second = vi
            .fn()
            .mockResolvedValueOnce(respond(200, detail()))
            .mockResolvedValueOnce(respond(200, { id: 1, status: "entered_in_error" }))
            .mockResolvedValueOnce(respond(200, detail({ status: "entered_in_error", abilities: { confirm: false, resolve: false, void: false } })));
        vi.stubGlobal("fetch", second);
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();
        click(button("Mark as entered in error"));
        await flush();
        expect(second.mock.calls[1][0]).toBe(`${BASE}/1/void`);
        expect(button("Mark as entered in error")).toBeUndefined();
    });

    it("records a diagnosis from the choices the server allows", async () => {
        const choices = {
            patients: [{ id: 3, patient_no: "PT-000001" }],
            examinations: [],
            dentists,
            teeth,
            codes: [{ code: "DENTAL_CARIES", english_name: "Dental caries" }],
            languages: ["fa-AF", "en-US"],
        };
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, choices))
            .mockResolvedValueOnce(respond(200, { ...choices, patients: [], examinations: [{ id: 7, status: "draft", examined_at: "2026-12-19 04:00:00" }] }))
            .mockResolvedValueOnce(respond(201, { id: 9, status: "provisional" }))
            .mockResolvedValueOnce(respond(200, detail({ id: 9 })));
        vi.stubGlobal("fetch", fetcher);
        mount();
        click(button("New diagnosis"));
        await flush();

        const dialog = document.body.querySelector('[role="dialog"]') as HTMLElement;
        const set = (name: string, value: string) => {
            const el = dialog.querySelector(`[name="${name}"]`) as HTMLSelectElement | HTMLTextAreaElement;
            const proto = el instanceof HTMLSelectElement ? HTMLSelectElement.prototype : HTMLTextAreaElement.prototype;
            act(() => {
                Object.getOwnPropertyDescriptor(proto, "value")?.set?.call(el, value);
                el.dispatchEvent(new Event(el instanceof HTMLSelectElement ? "change" : "input", { bubbles: true }));
            });
        };
        set("patient_id", "3");
        await flush();
        set("examination_id", "7");
        set("dentist_id", "4");
        set("tooth_id", "");
        set("diagnosis_code", "DENTAL_CARIES");
        set("diagnosis_text", "Demo text");
        set("authored_locale_code", "fa-AF");
        act(() => void dialog.querySelector("form")?.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        await flush();

        expect(fetcher.mock.calls[0][0]).toContain(`${BASE}/options?q=`);
        expect(fetcher.mock.calls[1][0]).toBe(`${BASE}/options?patient_id=3`);
        const [url, init] = fetcher.mock.calls[2] as [string, RequestInit];
        expect([url, init.method]).toEqual([BASE, "POST"]);
        expect(JSON.parse(String(init.body))).toEqual({
            patient_id: "3",
            examination_id: "7",
            dentist_id: "4",
            diagnosis_code: "DENTAL_CARIES",
            diagnosis_text: "Demo text",
            authored_locale_code: "fa-AF",
        });
        expect(document.body.textContent).toContain("Diagnosis details");
    });

    it("says so when no reviewed code or own dentist record exists", async () => {
        vi.stubGlobal(
            "fetch",
            vi.fn().mockResolvedValue(respond(200, { patients: [], examinations: [], dentists: [], teeth, codes: [], languages: [] })),
        );
        mount();
        click(button("New diagnosis"));
        await flush();

        const text = document.body.textContent ?? "";
        expect(text).toContain("No reviewed diagnosis codes are available yet.");
        expect(text).toContain("Only the diagnosing dentist can record a diagnosis.");
        expect(text).toContain("No patients found.");
    });

    it("shows validation errors and the access-denied page", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, { patients: [], examinations: [], dentists, teeth, codes: [], languages: [] }))
            .mockResolvedValueOnce(respond(422, { errors: { diagnosis_code: ["Select an active, reviewed diagnosis code."] } }));
        vi.stubGlobal("fetch", fetcher);
        mount();
        click(button("New diagnosis"));
        await flush();
        const dialog = document.body.querySelector('[role="dialog"]') as HTMLElement;
        act(() => void dialog.querySelector("form")?.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        await flush();
        expect(document.body.querySelector('[role="alert"]')?.textContent).toContain("Select an active, reviewed diagnosis code.");

        document.body.innerHTML = "";
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue(respond(403)));
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();
        expect(document.body.textContent).toContain("Access denied");
    });
});
