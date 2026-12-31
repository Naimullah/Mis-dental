// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import TreatmentPlans from "@/pages/clinic/treatment-plans/index";
import type { Props, Row } from "@/pages/clinic/treatment-plans/index";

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

const BASE = "/clinics/1/branches/2/treatment-plans";
const dentists = [{ id: 4, first_name: "Demo", last_name: "Dentist" }];
const row = (id: number, more: Partial<Row> = {}): Row => ({
    id,
    patient_id: 3,
    patient_no: `PT-00000${id}`,
    primary_dentist_id: 4,
    plan_no: `TP-00000${id}`,
    plan_date: "2026-12-19",
    status: "draft",
    supersedes_plan_id: null,
    ...more,
});

function mount(props: Partial<Props> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <TreatmentPlans
                base={BASE}
                branchName="Main branch"
                plans={
                    {
                        data: [
                            row(1),
                            row(2, { status: "accepted" }),
                            row(3, { status: "superseded" }),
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

/** Answers the items requests of the plan panel with an empty list and hands every other request to the test's own sequence. */
const withItems =
    (fetcher: (url: string, init?: RequestInit) => unknown) =>
    (url: string, init?: RequestInit) =>
        url.includes("/items")
            ? Promise.resolve(
                  respond(200, { data: [], abilities: { create: false } }),
              )
            : fetcher(url, init);

afterEach(() => {
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    router.get.mockReset();
    router.reload.mockReset();
});

const none = {
    update: false,
    propose: false,
    accept: false,
    reject: false,
    start: false,
    complete: false,
    cancel: false,
    revise: false,
};
const detail = (more: object = {}) => ({
    ...row(1),
    notes: "Private plan notes",
    consent: {
        id: 5,
        consent_type: "GENERAL",
        given_at: "2026-12-01 09:00:00",
    },
    consent_given: true,
    supersedes_plan_no: null,
    superseded_by: null,
    events: [
        {
            id: 1,
            from_status: null,
            to_status: "draft",
            occurred_at: "2026-12-19 04:00:00",
        },
    ],
    abilities: { ...none, update: true, propose: true, cancel: true },
    ...more,
});

describe("Treatment plans page", () => {
    it("lists plans right to left with number, patient, dentist, date and status, and never notes", () => {
        mount();
        const text = document.body.textContent ?? "";

        expect(document.querySelector("main")?.getAttribute("dir")).toBe("rtl");
        expect(document.querySelector("main header h2")?.textContent).toBe(
            "Treatment plans",
        );
        expect(
            document.querySelectorAll("main table th[scope=col]"),
        ).toHaveLength(5);
        expect(
            document
                .querySelector("tbody button")
                ?.getAttribute("aria-haspopup"),
        ).toBe("dialog");
        expect(text).toContain("Treatment plans");
        expect(text).toContain("Main branch");
        expect(text).toContain("TP-000001");
        expect(text).toContain("PT-000002");
        expect(text).toContain("Demo Dentist");
        expect(text).toContain("2026-12-19");
        expect(text).toContain("Accepted");
        expect(text).toContain("Superseded");
        expect(text).toContain("Page 2 of 3");
        expect(text).not.toContain("Private plan notes");
    });

    it("shows the new plan button only with create permission, and an empty state", () => {
        mount({
            canCreate: false,
            plans: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 25,
            } as never,
        });
        expect(button("New treatment plan")).toBeUndefined();
        expect(document.body.textContent).toContain(
            "No treatment plans found.",
        );
    });

    it("searches, resets and pages through the server", () => {
        mount();
        const form = document.querySelector("form") as HTMLFormElement;
        (form.querySelector('input[name="q"]') as HTMLInputElement).value =
            "TP-1";
        (
            form.querySelector('select[name="status"]') as HTMLSelectElement
        ).value = "accepted";
        act(
            () =>
                void form.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            expect.objectContaining({
                q: "TP-1",
                status: "accepted",
                dir: "desc",
                sort: "plan_date",
            }),
            expect.anything(),
        );
        click(button("Reset"));
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            {},
            expect.anything(),
        );
        click(button("Next"));
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            { page: 3 },
            expect.anything(),
        );
        click(button("Previous"));
        expect(router.get).toHaveBeenLastCalledWith(
            BASE,
            { page: 1 },
            expect.anything(),
        );
    });

    it("opens a plan, shows notes, consent and history, and proposes it with its own button", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, detail()))
            .mockResolvedValueOnce(respond(200, { id: 1, status: "proposed" }))
            .mockResolvedValueOnce(
                respond(
                    200,
                    detail({
                        status: "proposed",
                        abilities: {
                            ...none,
                            accept: true,
                            reject: true,
                            cancel: true,
                        },
                        events: [
                            {
                                id: 1,
                                from_status: null,
                                to_status: "draft",
                                occurred_at: "2026-12-19 04:00:00",
                            },
                            {
                                id: 2,
                                from_status: "draft",
                                to_status: "proposed",
                                occurred_at: "2026-12-19 05:00:00",
                            },
                        ],
                    }),
                ),
            );
        vi.stubGlobal("fetch", withItems(fetcher));
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();

        expect(document.body.textContent).toContain("Private plan notes");
        expect(document.body.textContent).toContain("GENERAL");
        expect(button("Edit plan")).toBeDefined();
        expect(button("Propose")).toBeDefined();
        expect(button("Cancel plan")).toBeDefined();
        expect(button("Accept")).toBeUndefined();
        click(button("Propose"));
        await flush();

        expect(fetcher.mock.calls[1][0]).toBe(`${BASE}/1/propose`);
        expect((fetcher.mock.calls[1][1] as RequestInit).method).toBe("PATCH");
        expect(router.reload).toHaveBeenCalledWith({ only: ["plans"] });
        expect(button("Propose")).toBeUndefined();
        expect(button("Accept")).toBeDefined();
        expect(button("Reject")).toBeDefined();
        expect(document.body.querySelectorAll("ol li")).toHaveLength(2);
    });

    it("hides every action when the user may not act, and offers a new version of an accepted plan", async () => {
        vi.stubGlobal(
            "fetch",
            withItems(
                vi
                    .fn()
                    .mockResolvedValueOnce(
                        respond(200, detail({ abilities: none })),
                    ),
            ),
        );
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();
        for (const label of [
            "Edit plan",
            "Propose",
            "Accept",
            "Reject",
            "Start",
            "Complete",
            "New version",
            "Cancel plan",
        ])
            expect(button(label)).toBeUndefined();

        document.body.innerHTML = "";
        const second = vi
            .fn()
            .mockResolvedValueOnce(
                respond(
                    200,
                    detail({
                        status: "accepted",
                        abilities: { ...none, revise: true, start: true },
                    }),
                ),
            )
            .mockResolvedValueOnce(respond(201, { id: 9, status: "draft" }))
            .mockResolvedValueOnce(
                respond(
                    200,
                    detail({
                        id: 9,
                        plan_no: "TP-000009",
                        supersedes_plan_no: "TP-000001",
                    }),
                ),
            );
        vi.stubGlobal("fetch", withItems(second));
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();
        expect(button("Start")).toBeDefined();
        click(button("New version"));
        await flush();
        expect(second.mock.calls[1][0]).toBe(`${BASE}/1/revise`);
        expect((second.mock.calls[1][1] as RequestInit).method).toBe("POST");
        expect(document.body.textContent).toContain("Replaces plan");
        expect(document.body.textContent).toContain("TP-000001");
    });

    it("records a plan from the choices the server allows", async () => {
        const choices = {
            patients: [{ id: 3, patient_no: "PT-000001" }],
            consents: [],
            dentists,
        };
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(respond(200, choices))
            .mockResolvedValueOnce(
                respond(200, {
                    patients: [],
                    dentists,
                    consents: [
                        {
                            id: 5,
                            consent_type: "GENERAL",
                            given_at: "2026-12-01 09:00:00",
                        },
                    ],
                }),
            )
            .mockResolvedValueOnce(respond(201, { id: 9, status: "draft" }))
            .mockResolvedValueOnce(respond(200, detail({ id: 9 })));
        vi.stubGlobal("fetch", withItems(fetcher));
        mount();
        click(button("New treatment plan"));
        await flush();

        const dialog = document.body.querySelector(
            '[role="dialog"]',
        ) as HTMLElement;
        const set = (name: string, value: string) => {
            const el = dialog.querySelector(`[name="${name}"]`) as
                HTMLSelectElement | HTMLTextAreaElement | HTMLInputElement;
            const proto =
                el instanceof HTMLSelectElement
                    ? HTMLSelectElement.prototype
                    : el instanceof HTMLTextAreaElement
                      ? HTMLTextAreaElement.prototype
                      : HTMLInputElement.prototype;
            act(() => {
                Object.getOwnPropertyDescriptor(proto, "value")?.set?.call(
                    el,
                    value,
                );
                el.dispatchEvent(
                    new Event(
                        el instanceof HTMLSelectElement ? "change" : "input",
                        { bubbles: true },
                    ),
                );
            });
        };
        set("patient_id", "3");
        await flush();
        set("primary_dentist_id", "4");
        set("plan_date", "2026-12-19");
        set("consent_id", "5");
        set("notes", "Demo notes");
        act(
            () =>
                void dialog.querySelector("form")?.dispatchEvent(
                    new Event("submit", {
                        bubbles: true,
                        cancelable: true,
                    }),
                ),
        );
        await flush();

        expect(fetcher.mock.calls[0][0]).toContain(`${BASE}/options?q=`);
        expect(fetcher.mock.calls[1][0]).toBe(`${BASE}/options?patient_id=3`);
        const [url, init] = fetcher.mock.calls[2] as [string, RequestInit];
        expect([url, init.method]).toEqual([BASE, "POST"]);
        expect(JSON.parse(String(init.body))).toEqual({
            patient_id: "3",
            primary_dentist_id: "4",
            plan_date: "2026-12-19",
            consent_id: "5",
            notes: "Demo notes",
        });
        expect(router.reload).toHaveBeenCalledWith({ only: ["plans"] });
    });

    it("shows validation messages and the access-denied state", async () => {
        vi.stubGlobal(
            "fetch",
            withItems(
                vi
                    .fn()
                    .mockResolvedValueOnce(respond(200, detail()))
                    .mockResolvedValueOnce(
                        respond(422, {
                            errors: {
                                consent_id: [
                                    "A given treatment consent of this patient is required.",
                                ],
                            },
                        }),
                    )
                    .mockResolvedValueOnce(respond(403)),
            ),
        );
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();
        click(button("Propose"));
        await flush();
        expect(
            document.body.querySelector('[role="alert"]')?.textContent,
        ).toContain("A given treatment consent");

        click(button("Cancel plan"));
        await flush();
        expect(document.body.textContent).toContain("Access denied");
        expect(button("New treatment plan")).toBeUndefined();
    });
});

describe("Treatment plan items", () => {
    const ITEMS = `${BASE}/1/items`;
    const itemRow = (id: number, more: object = {}) => ({
        id,
        plan_id: 1,
        clinic_service_id: 8,
        estimated_fee: "1500.5000",
        currency_code: "AFN",
        priority: id,
        status: "proposed",
        service_code: "FILL-1",
        service_name: "Composite filling",
        ...more,
    });
    const itemDetail = (id: number, more: object = {}) => ({
        ...itemRow(id),
        diagnosis: {
            id: 3,
            status: "confirmed",
            english_name: "Dental caries",
        },
        events: [
            {
                id: 1,
                from_status: null,
                to_status: "proposed",
                occurred_at: "2026-12-19 04:00:00",
            },
        ],
        abilities: { update: true, complete: false, cancel: true },
        ...more,
    });
    const choices = {
        diagnoses: [
            { id: 3, status: "confirmed", english_name: "Dental caries" },
        ],
        services: [
            {
                id: 8,
                code: "FILL-1",
                display_name: "Composite filling",
                prices: [{ currency_code: "AFN", unit_price: "1500.0000" }],
            },
        ],
        currencies: [{ code: "AFN", minor_units: 2 }],
        plan_currency: null,
    };

    /** Serves requests by "METHOD path"; anything else is a 404. Returns the list of calls made. */
    function serve(routes: Record<string, (init?: RequestInit) => unknown>) {
        const calls: [string, string, unknown][] = [];
        vi.stubGlobal("fetch", async (url: string, init?: RequestInit) => {
            const method = init?.method ?? "GET";
            calls.push([
                method,
                url,
                init?.body ? JSON.parse(String(init.body)) : undefined,
            ]);
            const handler =
                routes[`${method} ${url}`] ??
                routes[`${method} ${url.split("?")[0]}`];
            if (!handler) return respond(404);
            const result = handler(init);
            return result instanceof Object && "ok" in result
                ? (result as Response)
                : respond(200, result);
        });
        return calls;
    }
    const openPlan = async () => {
        mount();
        click(document.querySelectorAll("section button")[0]);
        await flush();
    };
    const setField = (name: string, value: string) => {
        const el = document.body.querySelector(
            `[role="dialog"] [name="${name}"]`,
        ) as HTMLSelectElement | HTMLInputElement;
        const proto =
            el instanceof HTMLSelectElement
                ? HTMLSelectElement.prototype
                : HTMLInputElement.prototype;
        act(() => {
            Object.getOwnPropertyDescriptor(proto, "value")?.set?.call(
                el,
                value,
            );
            el.dispatchEvent(
                new Event(
                    el instanceof HTMLSelectElement ? "change" : "input",
                    { bubbles: true },
                ),
            );
        });
    };

    it("lists the items of a plan with service, fee, priority and status, and no diagnosis", async () => {
        serve({
            [`GET ${BASE}/1`]: () => detail(),
            [`GET ${ITEMS}`]: () => ({
                data: [
                    itemRow(1),
                    itemRow(2, {
                        status: "cancelled",
                        estimated_fee: "300.0000",
                    }),
                ],
                abilities: { create: false },
            }),
        });
        await openPlan();
        const text =
            document.body.querySelector('[role="dialog"]')?.textContent ?? "";

        expect(text).toContain("Items");
        expect(text).toContain("Composite filling");
        expect(text).toContain("1500.5 AFN");
        expect(text).toContain("300 AFN");
        expect(text).toContain("Cancelled");
        expect(text).not.toContain("Dental caries");
        expect(button("Add item")).toBeUndefined();
    });

    it("shows the empty state and asks for an item before proposing", async () => {
        serve({
            [`GET ${BASE}/1`]: () =>
                detail({
                    item_counts: {
                        proposed: 0,
                        accepted: 0,
                        done: 0,
                        cancelled: 0,
                    },
                }),
            [`GET ${ITEMS}`]: () => ({ data: [], abilities: { create: true } }),
        });
        await openPlan();
        const text =
            document.body.querySelector('[role="dialog"]')?.textContent ?? "";

        expect(text).toContain("No items yet.");
        expect(text).toContain("Add at least one item before proposing.");
        expect(button("Add item")).toBeDefined();
    });

    it("adds an item from the choices the server allows and offers the price list", async () => {
        let created = false;
        const calls = serve({
            [`GET ${BASE}/1`]: () => detail(),
            [`GET ${ITEMS}`]: () => ({
                data: created ? [itemRow(5)] : [],
                abilities: { create: true },
            }),
            [`GET ${ITEMS}/options`]: () => choices,
            [`POST ${ITEMS}`]: () => {
                created = true;
                return respond(201, { id: 5, status: "proposed", plan_id: 1 });
            },
            [`GET ${ITEMS}/5`]: () => itemDetail(5),
        });
        await openPlan();
        click(button("Add item"));
        await flush();
        setField("diagnosis_id", "3");
        setField("clinic_service_id", "8");
        setField("currency_code", "AFN");
        expect(document.body.textContent).toContain(
            "Current price list: 1500 AFN",
        );
        click(button("Use this price"));
        setField("priority", "2");
        act(
            () =>
                void document.body
                    .querySelector('[role="dialog"] form')
                    ?.dispatchEvent(
                        new Event("submit", {
                            bubbles: true,
                            cancelable: true,
                        }),
                    ),
        );
        await flush();

        const post = calls.find(([method]) => method === "POST");
        expect(post?.[1]).toBe(ITEMS);
        expect(post?.[2]).toEqual({
            diagnosis_id: "3",
            clinic_service_id: "8",
            estimated_fee: "1500",
            currency_code: "AFN",
            priority: "2",
        });
        expect(router.reload).toHaveBeenCalledWith({ only: ["plans"] });
        expect(document.body.textContent).toContain("Dental caries");
        expect(button("Edit item")).toBeDefined();
    });

    it("shows the server's validation message in the item form", async () => {
        serve({
            [`GET ${BASE}/1`]: () => detail(),
            [`GET ${ITEMS}`]: () => ({ data: [], abilities: { create: true } }),
            [`GET ${ITEMS}/options`]: () => choices,
            [`POST ${ITEMS}`]: () =>
                respond(422, {
                    errors: {
                        estimated_fee: [
                            "This currency does not allow that many decimal places.",
                        ],
                    },
                }),
        });
        await openPlan();
        click(button("Add item"));
        await flush();
        setField("diagnosis_id", "3");
        setField("clinic_service_id", "8");
        setField("currency_code", "AFN");
        setField("estimated_fee", "10.555");
        act(
            () =>
                void document.body
                    .querySelector('[role="dialog"] form')
                    ?.dispatchEvent(
                        new Event("submit", {
                            bubbles: true,
                            cancelable: true,
                        }),
                    ),
        );
        await flush();

        expect(
            document.body.querySelector('[role="dialog"] [role="alert"]')
                ?.textContent,
        ).toContain("decimal places");
        expect(
            document.body.querySelector('[role="dialog"] form'),
        ).not.toBeNull();
    });

    it("marks an item done and cancels another with their own buttons, and hides buttons the user may not use", async () => {
        const calls = serve({
            [`GET ${BASE}/1`]: () => detail(),
            [`GET ${ITEMS}`]: () => ({
                data: [
                    itemRow(1, { status: "accepted" }),
                    itemRow(2, { status: "accepted" }),
                ],
                abilities: { create: false },
            }),
            [`GET ${ITEMS}/1`]: () =>
                itemDetail(1, {
                    status: "accepted",
                    abilities: { update: false, complete: true, cancel: true },
                }),
            [`GET ${ITEMS}/2`]: () =>
                itemDetail(2, {
                    status: "accepted",
                    abilities: {
                        update: false,
                        complete: false,
                        cancel: false,
                    },
                }),
            [`PATCH ${ITEMS}/1/complete`]: () => ({
                id: 1,
                status: "done",
                plan_id: 1,
            }),
        });
        await openPlan();
        click(document.querySelector('[data-item="2"]'));
        await flush();
        expect(button("Mark done")).toBeUndefined();
        expect(button("Cancel item")).toBeUndefined();
        expect(button("Edit item")).toBeUndefined();

        click(document.querySelector('[data-item="1"]'));
        await flush();
        expect(button("Edit item")).toBeUndefined();
        expect(button("Mark done")).toBeDefined();
        expect(button("Cancel item")).toBeDefined();
        click(button("Mark done"));
        await flush();
        expect(
            calls.some(
                ([method, url]) =>
                    method === "PATCH" && url === `${ITEMS}/1/complete`,
            ),
        ).toBe(true);
        expect(router.reload).toHaveBeenCalledWith({ only: ["plans"] });

        const cancel = serve({
            [`GET ${BASE}/1`]: () => detail(),
            [`GET ${ITEMS}`]: () => ({
                data: [itemRow(1)],
                abilities: { create: false },
            }),
            [`GET ${ITEMS}/1`]: () => itemDetail(1),
            [`PATCH ${ITEMS}/1/cancel`]: () => ({
                id: 1,
                status: "cancelled",
                plan_id: 1,
            }),
        });
        document.body.innerHTML = "";
        await openPlan();
        click(document.querySelector('[data-item="1"]'));
        await flush();
        click(button("Cancel item"));
        await flush();
        expect(
            cancel.some(
                ([method, url]) =>
                    method === "PATCH" && url === `${ITEMS}/1/cancel`,
            ),
        ).toBe(true);
    });

    const toothChoices = [
        {
            id: 1,
            tooth_code: "11",
            tooth_name: "Tooth 11",
            dentition_type: "permanent",
            display_code: "11",
        },
        {
            id: 2,
            tooth_code: "12",
            tooth_name: "Tooth 12",
            dentition_type: "permanent",
            display_code: "12",
        },
        {
            id: 3,
            tooth_code: "51",
            tooth_name: "Tooth 51",
            dentition_type: "primary",
            display_code: "51",
        },
    ];
    const boxes = () =>
        [
            ...document.body.querySelectorAll("input[name=tooth]"),
        ] as HTMLInputElement[];
    const submitItem = async () => {
        act(
            () =>
                void document.body
                    .querySelector('[role="dialog"] form')
                    ?.dispatchEvent(
                        new Event("submit", {
                            bubbles: true,
                            cancelable: true,
                        }),
                    ),
        );
        await flush();
    };

    it("shows item teeth, preselects the diagnosis tooth and posts the chosen set", async () => {
        const calls = serve({
            [`GET ${BASE}/1`]: () => detail(),
            [`GET ${ITEMS}`]: () => ({
                data: [itemRow(1, { tooth_codes: "11,12" })],
                abilities: { create: true },
            }),
            [`GET ${ITEMS}/options`]: () => ({
                ...choices,
                diagnoses: [{ ...choices.diagnoses[0], tooth_id: 2 }],
                teeth: toothChoices,
                can_add_teeth: true,
            }),
            [`POST ${ITEMS}`]: () => respond(201, { id: 5 }),
            [`GET ${ITEMS}/5`]: () => itemDetail(5),
        });
        await openPlan();
        expect(document.body.textContent).toContain("Teeth: 11, 12");
        click(button("Add item"));
        await flush();
        expect(document.body.textContent).toContain("Primary teeth");
        setField("diagnosis_id", "3");
        expect(boxes().map((x) => x.checked)).toEqual([false, true, false]);
        click(boxes()[0]);
        setField("clinic_service_id", "8");
        setField("currency_code", "AFN");
        setField("estimated_fee", "100");
        await submitItem();

        const post = calls.find(([method]) => method === "POST");
        expect((post?.[2] as { tooth_ids: number[] }).tooth_ids).toEqual([
            1, 2,
        ]);
    });

    it("edits item teeth only when changed and hides them without tooth view", async () => {
        let list: unknown = [
            { tooth_id: 1, tooth_name: "Tooth 11", display_code: "11" },
        ];
        const calls = serve({
            [`GET ${BASE}/1`]: () => detail(),
            [`GET ${ITEMS}`]: () => ({
                data: [itemRow(1)],
                abilities: { create: false },
            }),
            [`GET ${ITEMS}/options`]: () => ({
                ...choices,
                teeth: toothChoices,
                can_add_teeth: true,
            }),
            [`GET ${ITEMS}/1`]: () =>
                itemDetail(1, {
                    teeth_list: list,
                    abilities: {
                        update: true,
                        teeth: list !== null,
                        complete: false,
                        cancel: false,
                    },
                }),
            [`PUT ${ITEMS}/1`]: () => ({ id: 1 }),
        });
        await openPlan();
        const open = async () => {
            click(
                document.body.querySelector('[data-item="1"]') as HTMLElement,
            );
            await flush();
            click(button("Edit item"));
            await flush();
        };
        const puts = () =>
            calls
                .filter(([method]) => method === "PUT")
                .map(([, , body]) => body as { tooth_ids?: number[] });

        await open();
        expect(boxes().map((x) => x.checked)).toEqual([true, false, false]);
        await submitItem();
        expect(puts()[0]).not.toHaveProperty("tooth_ids");

        await open();
        click(boxes()[0]);
        click(boxes()[2]);
        await submitItem();
        expect(puts()[1].tooth_ids).toEqual([3]);

        list = null;
        await open();
        expect(boxes()).toHaveLength(0);
        expect(document.body.textContent).not.toContain("Teeth");
    });

    it("shows the access-denied state when the items are refused", async () => {
        serve({
            [`GET ${BASE}/1`]: () => detail(),
            [`GET ${ITEMS}`]: () => respond(403),
        });
        await openPlan();
        expect(document.body.textContent).toContain("Access denied");
    });
});
