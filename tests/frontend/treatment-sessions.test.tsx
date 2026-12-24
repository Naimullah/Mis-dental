// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import TreatmentSessions from "@/pages/clinic/treatment-sessions/index";
import type { Props, Row } from "@/pages/clinic/treatment-sessions/index";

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

const BASE = "/clinics/1/branches/2/treatment-sessions";
const dentists = [{ id: 4, first_name: "Demo", last_name: "Dentist" }];
const row = (id: number, more: Partial<Row> = {}): Row => ({
    id,
    patient_id: 3,
    patient_no: `PT-00000${id}`,
    plan_id: null,
    appointment_id: null,
    dentist_id: 4,
    room_id: null,
    started_at: null,
    completed_at: null,
    status: "planned",
    created_at: "2026-12-19 04:00:00",
    ...more,
});

function mount(props: Partial<Props> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <TreatmentSessions
                base={BASE}
                branchName="Main branch"
                sessions={
                    {
                        data: [
                            row(1),
                            row(2, {
                                status: "in_progress",
                                started_at: "2026-12-19 05:00:00",
                            }),
                            row(3, { status: "signed" }),
                        ],
                        current_page: 2,
                        last_page: 3,
                        per_page: 25,
                    } as never
                }
                filters={{}}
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
const flush = () =>
    act(async () => void (await new Promise((r) => setTimeout(r, 200))));
const click = (el: Element | null | undefined) =>
    act(
        () =>
            void el?.dispatchEvent(new MouseEvent("click", { bubbles: true })),
    );
const button = (label: string) =>
    [...document.body.querySelectorAll("button")].find(
        (b) => b.textContent === label,
    );

window.confirm = () => true;

afterEach(() => {
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    router.get.mockReset();
    router.reload.mockReset();
});

const none = {
    update: false,
    start: false,
    complete: false,
    sign: false,
    cancel: false,
};
const detail = (more: object = {}) => ({
    ...row(1),
    clinical_notes: "Private session notes",
    plan_no: null,
    signed_at: null,
    events: [
        {
            id: 1,
            from_status: null,
            to_status: "planned",
            occurred_at: "2026-12-19 04:00:00",
        },
    ],
    abilities: { ...none, update: true, start: true, cancel: true },
    ...more,
});

describe("Treatment sessions page", () => {
    it("lists sessions right to left with patient, dentist, start and status, and never notes", () => {
        mount();
        const text = document.body.textContent ?? "";

        expect(document.querySelector("main")?.getAttribute("dir")).toBe("rtl");
        expect(text).toContain("PT-000001");
        expect(text).toContain("Demo Dentist");
        expect(text).toContain("In progress");
        expect(text).toContain("Signed");
        expect(text).toContain("2026-12-19 05:00:00");
        expect(text).not.toContain("Private session notes");
        expect(text).toContain("Page 2 of 3");
    });

    it("shows an empty state, and hides New treatment session without permission", () => {
        mount({
            sessions: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 25,
            } as never,
            canCreate: false,
        });

        expect(document.body.textContent).toContain(
            "No treatment sessions found.",
        );
        expect(button("New treatment session")).toBeUndefined();
    });

    it("searches, resets and pages through the server", async () => {
        mount();
        const form = document.querySelector("form") as HTMLFormElement;
        (form.querySelector("input[name=q]") as HTMLInputElement).value =
            "PT-1";
        act(
            () =>
                void form.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            expect.objectContaining({ q: "PT-1" }),
            expect.anything(),
        );
        await click(button("Reset"));
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            {},
            expect.anything(),
        );
        await click(button("Next"));
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            expect.objectContaining({ page: 3 }),
            expect.anything(),
        );
    });

    it("opens a session, shows notes and history, and offers only the allowed buttons", async () => {
        vi.stubGlobal(
            "fetch",
            vi.fn(async () => respond(200, detail())),
        );
        mount();
        await click(button("PT-000001"));
        await flush();
        const text = document.body.textContent ?? "";

        expect(text).toContain("Private session notes");
        expect(text).toContain("Planned");
        expect(button("Start")).toBeDefined();
        expect(button("Edit session")).toBeDefined();
        expect(button("Cancel session")).toBeDefined();
        expect(button("Sign")).toBeUndefined();
        expect(button("Complete")).toBeUndefined();
    });

    it("moves a session with one button, refreshing the list", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, detail()))
            .mockResolvedValueOnce(respond(200, { id: 1 }))
            .mockResolvedValueOnce(
                respond(
                    200,
                    detail({
                        status: "in_progress",
                        abilities: { ...none, complete: true, cancel: true },
                    }),
                ),
            );
        vi.stubGlobal("fetch", fetcher);
        mount();
        await click(button("PT-000001"));
        await flush();
        await click(button("Start"));
        await flush();

        expect(fetcher.mock.calls[1][0]).toBe(BASE + "/1/start");
        expect(fetcher.mock.calls[1][1].method).toBe("PATCH");
        expect(router.reload).toHaveBeenCalled();
        expect(button("Complete")).toBeDefined();
        expect(button("Start")).toBeUndefined();
    });

    it("asks before signing and does nothing when the user declines", async () => {
        const fetcher = vi.fn().mockResolvedValue(
            respond(
                200,
                detail({
                    status: "completed",
                    abilities: { ...none, sign: true },
                }),
            ),
        );
        vi.stubGlobal("fetch", fetcher);
        mount();
        await click(button("PT-000001"));
        await flush();
        window.confirm = () => false;
        await click(button("Sign"));
        await flush();
        window.confirm = () => true;

        expect(fetcher).toHaveBeenCalledTimes(1);
    });

    it("shows server validation errors without leaving the form", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, detail()))
            .mockResolvedValueOnce(
                respond(422, {
                    errors: { status: ["The plan must be in progress."] },
                }),
            );
        vi.stubGlobal("fetch", fetcher);
        mount();
        await click(button("PT-000001"));
        await flush();
        await click(button("Start"));
        await flush();

        expect(
            document.body.querySelector("[role=alert]")?.textContent,
        ).toContain("The plan must be in progress.");
        expect(button("Start")).toBeDefined();
    });

    it("shows an access denied page when the server refuses", async () => {
        vi.stubGlobal(
            "fetch",
            vi.fn(async () => respond(403)),
        );
        mount();
        await click(button("PT-000001"));
        await flush();

        expect(document.body.querySelector("h1")?.textContent).toBe(
            "Access denied",
        );
    });

    it("creates a session from the chosen patient, sending only filled fields", async () => {
        const fetcher = vi.fn(async (url: string) => {
            if (url.includes("/options?q="))
                return respond(200, {
                    patients: [{ id: 3, patient_no: "PT-000001" }],
                });
            if (url.includes("/options?patient_id="))
                return respond(200, {
                    dentists: dentists,
                    plans: [],
                    appointments: [],
                    rooms: [],
                });
            if (url === BASE) return respond(201, { id: 9 });
            return respond(200, detail({ id: 9 }));
        });
        vi.stubGlobal("fetch", fetcher);
        mount();
        await click(button("New treatment session"));
        await flush();
        const select = (name: string) =>
            document.body.querySelector(
                `[role=dialog] select[name=${name}]`,
            ) as HTMLSelectElement;
        await act(async () => {
            const patient = select("patient_id");
            patient.value = "3";
            patient.dispatchEvent(new Event("change", { bubbles: true }));
        });
        await flush();
        await flush();
        await act(async () => {
            const dentist = select("dentist_id");
            dentist.value = "4";
        });
        const form = document.body.querySelector(
            "form form, [role=dialog] form",
        ) as HTMLFormElement;
        await act(
            async () =>
                void form.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        await flush();

        const post = fetcher.mock.calls.find(
            (c) => c[0] === BASE,
        ) as unknown as [string, RequestInit];
        expect(post).toBeDefined();
        expect(JSON.parse(post[1].body as string)).toEqual({
            patient_id: "3",
            dentist_id: "4",
        });
    });
});

describe("Session procedures section", () => {
    const P = BASE + "/1/procedures";
    const proc = (id: number, more: object = {}) => ({
        id,
        plan_item_id: null,
        clinic_service_id: 7,
        actual_fee: "1500.0000",
        currency_code: "AFN",
        performed_at: "2026-12-19 04:00:00",
        status: "planned",
        service_code: "SVC-1",
        service_name: "Filling",
        ...more,
    });
    const pdetail = (more: object = {}) => ({
        ...proc(5),
        notes: "Private procedure note",
        events: [
            {
                id: 1,
                from_status: null,
                to_status: "planned",
                occurred_at: "2026-12-19 04:00:00",
            },
        ],
        abilities: { update: true, perform: true, sign: false, void: true },
        ...more,
    });
    const choices = {
        services: [
            {
                id: 7,
                code: "SVC-1",
                display_name: "Filling",
                prices: [{ currency_code: "AFN", unit_price: "1200.0000" }],
            },
        ],
        currencies: [{ code: "AFN", minor_units: 2 }],
        session_currency: null,
        plan_items: [
            {
                id: 11,
                clinic_service_id: 7,
                estimated_fee: "1300.0000",
                currency_code: "AFN",
                priority: 1,
            },
        ],
    };
    const counts = { procedure_counts: { planned: 1 } };
    function stub(overrides: Record<string, () => Response> = {}) {
        const fetcher = vi.fn(async (url: string, init?: RequestInit) => {
            const key = (init?.method ?? "GET") + " " + url.replace(BASE, "");
            if (overrides[key]) return overrides[key]();
            if (url === BASE + "/1") return respond(200, detail(counts));
            if (url === P + "?per_page=100")
                return respond(200, {
                    data: [proc(5)],
                    abilities: { create: true },
                });
            if (url === P + "/options") return respond(200, choices);
            if (url === P + "/5") return respond(200, pdetail());
            return respond(200, { id: 5 });
        });
        vi.stubGlobal("fetch", fetcher);

        return fetcher;
    }
    const body = (
        fetcher: ReturnType<typeof stub>,
        method: string,
        url: string,
    ) => {
        const call = fetcher.mock.calls.find(
            (c) => c[0] === url && (c[1] as RequestInit)?.method === method,
        ) as unknown as [string, RequestInit] | undefined;

        return call ? JSON.parse((call[1].body as string) ?? "{}") : undefined;
    };
    async function openSession() {
        mount();
        await click(button("PT-000001"));
        await flush();
    }

    it("lists the procedures without notes and opens one with notes, history and only its allowed buttons", async () => {
        stub();
        await openSession();
        let text = document.body.textContent ?? "";
        expect(text).toContain("Procedures");
        expect(text).toContain("Filling");
        expect(text).toContain("1500 AFN");
        expect(text).not.toContain("Private procedure note");
        expect(button("Add procedure")).toBeDefined();

        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        text = document.body.textContent ?? "";
        expect(text).toContain("Private procedure note");
        expect(button("Perform")).toBeDefined();
        expect(button("Edit procedure")).toBeDefined();
        expect(button("Void")).toBeDefined();
        expect(button("Sign procedure")).toBeUndefined();
    });

    it("hides the section without the view permission and shows an empty state", async () => {
        stub({ ["GET " + "/1/procedures?per_page=100"]: () => respond(403) });
        await openSession();
        expect(document.body.textContent).not.toContain("Procedures");
        expect(button("Add procedure")).toBeUndefined();
        expect(button("Start")).toBeDefined();

        document.body.innerHTML = "";
        stub({
            ["GET " + "/1/procedures?per_page=100"]: () =>
                respond(200, { data: [], abilities: { create: false } }),
        });
        await openSession();
        expect(document.body.textContent).toContain("No procedures yet.");
        expect(button("Add procedure")).toBeUndefined();
    });

    it("adds a procedure from a plan item, offers the current price and posts the fields", async () => {
        const fetcher = stub();
        await openSession();
        await click(button("Add procedure"));
        await flush();
        const select = (name: string) =>
            document.body.querySelector(
                `select[name=${name}]`,
            ) as HTMLSelectElement;
        await act(async () => {
            const item = select("plan_item_id");
            item.value = "11";
            item.dispatchEvent(new Event("change", { bubbles: true }));
        });
        expect((select("clinic_service_id") as HTMLSelectElement).value).toBe(
            "7",
        );
        expect(
            (
                document.body.querySelector(
                    "input[name=actual_fee]",
                ) as HTMLInputElement
            ).value,
        ).toBe("1300");
        await click(button("Use this price"));
        expect(
            (
                document.body.querySelector(
                    "input[name=actual_fee]",
                ) as HTMLInputElement
            ).value,
        ).toBe("1200");
        const form = document.body.querySelector(
            "[role=dialog] section form",
        ) as HTMLFormElement;
        await act(
            async () =>
                void form.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        await flush();

        expect(body(fetcher, "POST", P)).toEqual({
            clinic_service_id: "7",
            actual_fee: "1200",
            currency_code: "AFN",
            plan_item_id: "11",
            notes: null,
        });
        expect(router.reload).toHaveBeenCalled();
    });

    it("edits only what changed and shows server validation errors", async () => {
        const fetcher = stub({
            ["PUT " + "/1/procedures/5"]: () =>
                respond(422, {
                    errors: { actual_fee: ["Too many decimals."] },
                }),
        });
        await openSession();
        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        await click(button("Edit procedure"));
        await flush();
        await act(async () => {
            const input = document.body.querySelector(
                "input[name=actual_fee]",
            ) as HTMLInputElement;
            const set = Object.getOwnPropertyDescriptor(
                HTMLInputElement.prototype,
                "value",
            )!.set!;
            set.call(input, "10.555");
            input.dispatchEvent(new Event("input", { bubbles: true }));
        });
        const form = document.body.querySelector(
            "[role=dialog] section form",
        ) as HTMLFormElement;
        await act(
            async () =>
                void form.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        await flush();

        expect(body(fetcher, "PUT", P + "/5")).toEqual({
            actual_fee: "10.555",
        });
        expect(
            document.body.querySelector("[role=alert]")?.textContent,
        ).toContain("Too many decimals.");
    });

    it("performs and signs after a confirmation, and voids only with a written reason", async () => {
        const fetcher = stub({
            ["GET " + "/1/procedures/5"]: () =>
                respond(
                    200,
                    pdetail({
                        status: "performed",
                        abilities: {
                            update: false,
                            perform: false,
                            sign: true,
                            void: true,
                        },
                    }),
                ),
        });
        await openSession();
        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        window.confirm = () => false;
        await click(button("Sign procedure"));
        await flush();
        window.confirm = () => true;
        expect(body(fetcher, "PATCH", P + "/5/sign")).toBeUndefined();
        await click(button("Sign procedure"));
        await flush();
        expect(
            fetcher.mock.calls.some(
                (c) =>
                    c[0] === P + "/5/sign" &&
                    (c[1] as RequestInit).method === "PATCH",
            ),
        ).toBe(true);

        await click(button("Void"));
        const reason = document.body.querySelector(
            "textarea[name=reason]",
        ) as HTMLTextAreaElement;
        expect(reason.required).toBe(true);
        expect(reason.maxLength).toBe(500);
        await act(async () => {
            const set = Object.getOwnPropertyDescriptor(
                HTMLTextAreaElement.prototype,
                "value",
            )!.set!;
            set.call(reason, "Wrong tooth (fictional)");
            reason.dispatchEvent(new Event("input", { bubbles: true }));
        });
        const form = reason.closest("form") as HTMLFormElement;
        await act(
            async () =>
                void form.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        await flush();
        expect(body(fetcher, "PATCH", P + "/5/void")).toEqual({
            reason: "Wrong tooth (fictional)",
        });
    });

    it("shows a loading state and keeps buttons disabled while a request runs", async () => {
        let release: (r: Response) => void = () => {};
        stub({
            ["PATCH " + "/1/procedures/5/perform"]: () => undefined as never,
        });
        const fetcher = vi.fn(async (url: string, init?: RequestInit) => {
            if (init?.method === "PATCH")
                return new Promise<Response>((r) => (release = r));
            if (url === BASE + "/1") return respond(200, detail(counts));
            if (url === P + "?per_page=100")
                return respond(200, {
                    data: [proc(5)],
                    abilities: { create: true },
                });
            return respond(200, pdetail());
        });
        vi.stubGlobal("fetch", fetcher);
        await openSession();
        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        await click(button("Perform"));
        expect(document.body.textContent).toContain("Loading...");
        expect((button("Perform") as HTMLButtonElement).disabled).toBe(true);
        await act(async () => release(respond(200, { id: 5 })));
        await flush();
    });
});

describe("Procedure teeth in the procedure form", () => {
    const P = BASE + "/1/procedures";
    const tooth = (id: number, code: string, kind = "permanent") => ({
        id,
        tooth_code: code,
        tooth_name: "Tooth " + code,
        dentition_type: kind,
        display_code: code,
    });
    const choices = (more: object = {}) => ({
        services: [
            { id: 7, code: "SVC-1", display_name: "Filling", prices: [] },
        ],
        currencies: [{ code: "AFN", minor_units: 2 }],
        session_currency: null,
        plan_items: [
            {
                id: 11,
                clinic_service_id: 7,
                estimated_fee: "1300.0000",
                currency_code: "AFN",
                priority: 1,
                tooth_id: 2,
            },
        ],
        teeth: [tooth(1, "11"), tooth(2, "12"), tooth(3, "51", "primary")],
        can_add_teeth: true,
        ...more,
    });
    const proc = {
        id: 5,
        plan_item_id: null,
        clinic_service_id: 7,
        actual_fee: "1500.0000",
        currency_code: "AFN",
        performed_at: "2026-12-19 04:00:00",
        status: "planned",
        service_code: "SVC-1",
        service_name: "Filling",
    };
    const pdetail = (more: object = {}) => ({
        ...proc,
        notes: null,
        events: [
            {
                id: 1,
                from_status: null,
                to_status: "planned",
                occurred_at: "2026-12-19 04:00:00",
            },
        ],
        abilities: {
            update: true,
            perform: false,
            sign: false,
            void: false,
            teeth: true,
        },
        teeth_list: [
            {
                tooth_id: 1,
                tooth_code: "11",
                tooth_name: "Tooth 11",
                dentition_type: "permanent",
                display_code: "11",
            },
        ],
        ...more,
    });
    function stub(extra: Record<string, unknown> = {}, options = choices()) {
        const fetcher = vi.fn(async (url: string) => {
            if (url === BASE + "/1")
                return respond(
                    200,
                    detail({ procedure_counts: { planned: 1 } }),
                );
            if (url === P + "?per_page=100")
                return respond(200, {
                    data: [{ ...proc, tooth_codes: "11" }],
                    abilities: { create: true },
                });
            if (url === P + "/options") return respond(200, options);
            if (url === P + "/5") return respond(200, pdetail(extra));
            return respond(200, { id: 5 });
        });
        vi.stubGlobal("fetch", fetcher);

        return fetcher;
    }
    const sent = (
        fetcher: ReturnType<typeof stub>,
        method: string,
        url: string,
    ) => {
        const call = fetcher.mock.calls.find(
            (c) => c[0] === url && (c[1] as RequestInit)?.method === method,
        ) as unknown as [string, RequestInit] | undefined;

        return call ? JSON.parse(call[1].body as string) : undefined;
    };
    async function openSession() {
        mount();
        await click(button("PT-000001"));
        await flush();
    }
    const submit = () =>
        act(
            async () =>
                void (
                    document.body.querySelector(
                        "[role=dialog] section form",
                    ) as HTMLFormElement
                ).dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
    const box = (code: string) =>
        [...document.body.querySelectorAll("input[name=tooth]")].find(
            (x) => x.closest("label")?.textContent === code,
        ) as HTMLInputElement;

    it("shows the teeth in the list and the detail with the clinic's numbering", async () => {
        stub();
        await openSession();
        expect(document.body.textContent).toContain("Teeth: 11");
        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        expect(document.body.textContent).toContain("Teeth: 11");
    });

    it("hides every tooth element without tooth view", async () => {
        const fetcher = vi.fn(async (url: string) => {
            if (url === BASE + "/1")
                return respond(
                    200,
                    detail({ procedure_counts: { planned: 1 } }),
                );
            if (url === P + "?per_page=100")
                return respond(200, {
                    data: [{ ...proc, tooth_codes: null }],
                    abilities: { create: true },
                });
            if (url === P + "/options")
                return respond(200, choices({ teeth: [] }));
            return respond(200, pdetail({ teeth_list: null }));
        });
        vi.stubGlobal("fetch", fetcher);
        await openSession();
        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        await click(button("Add procedure"));
        await flush();
        expect(document.body.textContent).not.toContain("Teeth");
        expect(document.body.querySelector("input[name=tooth]")).toBeNull();
    });

    it("chooses teeth when adding, preselects the plan item's tooth and posts the set", async () => {
        const fetcher = stub();
        await openSession();
        await click(button("Add procedure"));
        await flush();
        expect(document.body.textContent).toContain("Permanent teeth");
        expect(document.body.textContent).toContain("Primary teeth");
        await act(async () => {
            const item = document.body.querySelector(
                "select[name=plan_item_id]",
            ) as HTMLSelectElement;
            item.value = "11";
            item.dispatchEvent(new Event("change", { bubbles: true }));
        });
        expect(box("12").checked).toBe(true);
        expect(box("11").checked).toBe(false);
        await click(box("11"));
        await click(box("51"));
        await submit();
        await flush();

        expect(sent(fetcher, "POST", P).tooth_ids).toEqual([1, 2, 3]);
    });

    it("sends the teeth only when they changed and offers no chooser to someone who may not set them", async () => {
        const fetcher = stub();
        await openSession();
        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        await click(button("Edit procedure"));
        await flush();
        expect(box("11").checked).toBe(true);
        await submit();
        await flush();
        expect(document.body.textContent).toContain("Nothing to change.");
        await click(box("12"));
        await submit();
        await flush();
        expect(sent(fetcher, "PUT", P + "/5")).toEqual({ tooth_ids: [1, 2] });

        document.body.innerHTML = "";
        stub({
            abilities: {
                update: true,
                perform: false,
                sign: false,
                void: false,
                teeth: false,
            },
        });
        await openSession();
        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        await click(button("Edit procedure"));
        await flush();
        expect(document.body.querySelector("input[name=tooth]")).toBeNull();
    });

    it("shows the server's refusal inline", async () => {
        const fetcher = vi.fn(async (url: string, init?: RequestInit) => {
            if (init?.method === "PUT")
                return respond(422, {
                    errors: {
                        status: [
                            "The teeth of a procedure can change only while it is planned.",
                        ],
                    },
                });
            if (url === BASE + "/1")
                return respond(
                    200,
                    detail({ procedure_counts: { planned: 1 } }),
                );
            if (url === P + "?per_page=100")
                return respond(200, {
                    data: [proc],
                    abilities: { create: true },
                });
            if (url === P + "/options") return respond(200, choices());
            return respond(200, pdetail());
        });
        vi.stubGlobal("fetch", fetcher);
        await openSession();
        await click(document.querySelector("[data-procedure='5']"));
        await flush();
        await click(button("Edit procedure"));
        await flush();
        await click(box("12"));
        await submit();
        await flush();
        expect(
            document.body.querySelector("[role=alert]")?.textContent,
        ).toContain("can change only while it is planned");
    });
});
