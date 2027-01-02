// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import DentalFindings from "@/pages/clinic/dental-findings/index";
import type { Props, Row } from "@/pages/clinic/dental-findings/index";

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

const BASE = "/clinics/1/branches/2/dental-findings";
const teeth = [
    { id: 1, tooth_code: "16", tooth_name: "Upper right first molar" },
    { id: 2, tooth_code: "21", tooth_name: "Upper left central incisor" },
];
const codes = [{ code: "CARIES", english_name: "Caries" }];
const row = (id: number, more: Partial<Row> = {}): Row => ({
    id,
    examination_id: 7,
    patient_id: 3,
    patient_no: `PT-00000${id}`,
    tooth_id: 1,
    finding_code: "CARIES",
    severity: "moderate",
    status: "recorded",
    recorded_at: "2026-12-19 04:00:00",
    ...more,
});

function mount(props: Partial<Props> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <DentalFindings
                base={BASE}
                branchName="Main branch"
                findings={
                    {
                        data: [
                            row(1),
                            row(2, { tooth_id: null, severity: "severe" }),
                            row(3, { status: "withdrawn", severity: "mild" }),
                        ],
                        current_page: 2,
                        last_page: 3,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                teeth={teeth}
                codes={codes}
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
    notes: "Private finding note",
    examination_status: "draft",
    withdrawn_at: null,
    abilities: { update: true, withdraw: true },
    ...more,
});

describe("Dental findings page", () => {
    it("lists findings right to left with tooth, code, severity and status, and never notes", () => {
        mount();
        const text = document.body.textContent ?? "";

        expect(document.querySelector("main")?.getAttribute("dir")).toBe("rtl");
        expect(text).toContain("Dental findings");
        expect(text).toContain("Main branch");
        expect(text).toContain("16 · Upper right first molar");
        expect(text).toContain("Whole mouth");
        expect(text).toContain("Caries");
        expect(text).toContain("Moderate");
        expect(text).toContain("Withdrawn");
        expect(text).toContain("Page 2 of 3");
        expect(text).not.toContain("Private finding note");
    });

    it("shows the new finding button only with create permission, and an empty state", () => {
        mount({ canCreate: false, findings: { data: [], current_page: 1, last_page: 1, per_page: 25 } as never });
        expect(button("New finding")).toBeUndefined();
        expect(document.body.textContent).toContain("No findings found.");
    });

    it("searches, resets and pages through the server", () => {
        mount();
        const form = document.querySelector("form") as HTMLFormElement;
        (form.querySelector('input[name="q"]') as HTMLInputElement).value = "PT-1";
        (form.querySelector('select[name="severity"]') as HTMLSelectElement).value = "severe";
        act(() => void form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            expect.objectContaining({ q: "PT-1", severity: "severe", dir: "desc", sort: "recorded_at" }),
            expect.anything(),
        );
        click(button("Reset"));
        expect(router.get).toHaveBeenLastCalledWith(BASE, {}, expect.anything());
        click(button("Next"));
        expect(router.get).toHaveBeenLastCalledWith(BASE, { page: 3 }, expect.anything());
        click(button("Previous"));
        expect(router.get).toHaveBeenLastCalledWith(BASE, { page: 1 }, expect.anything());
    });

    it("opens a finding, shows its notes and withdraws it after confirmation", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, detail()))
            .mockResolvedValueOnce(respond(200, { id: 1, status: "withdrawn" }))
            .mockResolvedValueOnce(
                respond(200, detail({ status: "withdrawn", abilities: { update: false, withdraw: false }, withdrawn_at: "2026-12-19 05:00:00" })),
            );
        vi.stubGlobal("fetch", fetcher);
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();

        expect(document.body.textContent).toContain("Private finding note");
        expect(button("Edit finding")).toBeDefined();
        click(button("Withdraw"));
        await flush();

        expect(fetcher.mock.calls[1][0]).toBe(`${BASE}/1/withdraw`);
        expect((fetcher.mock.calls[1][1] as RequestInit).method).toBe("PATCH");
        expect(router.reload).toHaveBeenCalledWith({ only: ["findings"] });
        expect(button("Withdraw")).toBeUndefined();
        expect(document.body.textContent).toContain("Withdrawn");
    });

    it("explains that a signed examination's finding can only be withdrawn", async () => {
        vi.stubGlobal(
            "fetch",
            vi.fn().mockResolvedValue(respond(200, detail({ examination_status: "signed", abilities: { update: false, withdraw: true } }))),
        );
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();

        expect(document.body.textContent).toContain("can only be withdrawn");
        expect(button("Edit finding")).toBeUndefined();
        expect(button("Withdraw")).toBeDefined();
    });

    it("creates a finding from the choices the server allows", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(
                respond(200, {
                    examinations: [{ id: 7, patient_no: "PT-000001", status: "draft", examined_at: "2026-12-19 04:00:00" }],
                    teeth,
                    codes: [{ code: "CARIES", english_name: "Caries" }],
                }),
            )
            .mockResolvedValueOnce(respond(201, { id: 9, status: "recorded" }))
            .mockResolvedValueOnce(respond(200, detail({ id: 9 })));
        vi.stubGlobal("fetch", fetcher);
        mount();
        click(button("New finding"));
        await flush();

        const dialog = document.body.querySelector('[role="dialog"]') as HTMLElement;
        const set = (name: string, value: string) => {
            (dialog.querySelector(`[name="${name}"]`) as HTMLSelectElement | HTMLTextAreaElement).value = value;
        };
        set("examination_id", "7");
        set("tooth_id", "");
        set("finding_code", "CARIES");
        set("severity", "mild");
        set("notes", "Demo note");
        act(() => void dialog.querySelector("form")?.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        await flush();

        expect(fetcher.mock.calls[0][0]).toContain(`${BASE}/options?q=`);
        const [url, init] = fetcher.mock.calls[1] as [string, RequestInit];
        expect([url, init.method]).toEqual([BASE, "POST"]);
        expect(JSON.parse(String(init.body))).toEqual({ examination_id: "7", finding_code: "CARIES", severity: "mild", notes: "Demo note" });
        expect(document.body.textContent).toContain("Finding details");
    });

    it("records multiple surfaces and resets them when the tooth changes", async () => {
        const fetcher = vi.fn().mockResolvedValueOnce(respond(200, {
            examinations: [{ id: 7, patient_no: "PT-1", status: "draft", examined_at: "2026-12-19 04:00:00" }],
            teeth, codes, surfaces: [{ id: 4, code: "M", name: "Mesial" }, { id: 8, code: "D", name: "Distal" }],
        })).mockResolvedValueOnce(respond(201, { id: 9 })).mockResolvedValueOnce(respond(200, detail({ id: 9 })));
        vi.stubGlobal("fetch", fetcher);
        mount();
        click(button("New finding"));
        await flush();
        const dialog = document.querySelector('[role="dialog"]')!;
        const tooth = dialog.querySelector<HTMLSelectElement>('[name="tooth_id"]')!;
        const select = (value: string) => act(() => {
            tooth.value = value;
            tooth.dispatchEvent(new Event("change", { bubbles: true }));
        });
        select("1");
        click(dialog.querySelector('[name="surface_ids"]'));
        select("2");
        expect(dialog.querySelectorAll("input:checked")).toHaveLength(0);
        for (const el of dialog.querySelectorAll('[name="surface_ids"]')) click(el);
        act(() => void dialog.querySelector("form")?.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        await flush();
        expect(JSON.parse(fetcher.mock.calls[1][1].body)).toMatchObject({ tooth_id: "2", surface_ids: [4, 8] });
    });

    it("says so when no reviewed finding code exists", async () => {
        vi.stubGlobal(
            "fetch",
            vi.fn().mockResolvedValue(respond(200, { examinations: [], teeth, codes: [] })),
        );
        mount();
        click(button("New finding"));
        await flush();

        expect(document.body.textContent).toContain("No reviewed finding codes are available yet.");
        expect(document.body.textContent).toContain("No examinations found.");
    });

    it("shows validation errors and the access-denied page", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, { examinations: [], teeth, codes }))
            .mockResolvedValueOnce(respond(422, { errors: { finding_code: ["Select an active, reviewed finding code."] } }));
        vi.stubGlobal("fetch", fetcher);
        mount();
        click(button("New finding"));
        await flush();
        const dialog = document.body.querySelector('[role="dialog"]') as HTMLElement;
        act(() => void dialog.querySelector("form")?.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true })));
        await flush();
        expect(document.body.querySelector('[role="alert"]')?.textContent).toContain("Select an active, reviewed finding code.");

        document.body.innerHTML = "";
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue(respond(403)));
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();
        expect(document.body.textContent).toContain("Access denied");
    });
});
