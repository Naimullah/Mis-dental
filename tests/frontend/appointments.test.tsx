// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import Appointments from "@/pages/clinic/appointments/index";
import type { Appointment } from "@/pages/clinic/appointments/index";

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
const form = vi.hoisted(() => ({
    data: {
        patient_id: "",
        source: "staff",
        status: "confirmed",
        hold_minutes: "30",
        dentist_id: "",
        clinic_service_id: "",
        room_id: "",
        starts_at_local: "",
        duration_minutes: "",
        reason: "",
    },
    errors: {} as Record<string, string>,
    processing: false,
    setData: vi.fn(),
    clearErrors: vi.fn(),
    transform: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
}));

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => (
        <a href={href}>{children}</a>
    ),
    router,
    useForm: () => form,
}));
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

const base = {
    patient_id: 4,
    patient_no: "PT-000001",
    patient_name: "Demo Patient",
    dentist_id: 7,
    dentist_name: "Zahra Ahmadi",
    clinic_service_id: 2,
    service_name: "Checkup",
    room_id: null,
    room_code: null,
    source: "staff" as const,
    starts_at: "2026-12-19 03:30:00",
    ends_at: "2026-12-19 04:00:00",
    starts_at_local: "2026-12-19 08:00",
    ends_at_local: "08:30",
    pending_expires_at: null,
    lapsed: false,
    deleted_at: null,
};
const row = (id: number, status: Appointment["status"], more = {}) =>
    ({
        ...base,
        id,
        appointment_no: `AP-00000${id}`,
        status,
        ...more,
    }) as Appointment;
const rows: Appointment[] = [
    row(1, "pending", { lapsed: true, reason: "Private pain" }),
    row(2, "confirmed", { room_id: 3, room_code: "ROOM-01" }),
    row(3, "arrived", { source: "walk_in" }),
    row(4, "in_treatment"),
    row(5, "completed"),
    row(6, "cancelled"),
    row(7, "expired", { deleted_at: "2026-12-20" }),
];
const all = {
    create: true,
    update: true,
    cancel: true,
    archive: true,
    restore: true,
    reason: true,
};
const none = {
    create: false,
    update: false,
    cancel: false,
    archive: false,
    restore: false,
    reason: false,
};

function mount(props: Partial<React.ComponentProps<typeof Appointments>> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <Appointments
                branch={{ id: 5, name: "Main branch", time_zone: "Asia/Kabul" }}
                appointments={
                    {
                        data: rows,
                        current_page: 1,
                        last_page: 2,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                options={{
                    patients: [
                        {
                            id: 4,
                            patient_no: "PT-000001",
                            name: "Demo Patient",
                        },
                    ],
                    dentists: [{ id: 7, name: "Zahra Ahmadi" }],
                    services: [{ id: 2, name: "Checkup", minutes: 30 }],
                    rooms: [{ id: 3, code: "ROOM-01", name: "Demo room" }],
                }}
                base="/clinics/1/branches/5/appointments"
                abilities={all}
                {...props}
            />,
        ),
    );

    return container;
}

const buttons = (container: HTMLElement, label: string) =>
    [...container.querySelectorAll("button")].filter(
        (b) => b.textContent === label,
    );
const click = (button: HTMLElement | undefined) =>
    act(() =>
        button?.dispatchEvent(new MouseEvent("click", { bubbles: true })),
    );
const item = (container: HTMLElement, no: string) =>
    [...container.querySelectorAll("tbody tr")].find((row) =>
        row.textContent?.includes(no),
    ) as HTMLElement;
const names = (li: HTMLElement) =>
    [...li.querySelectorAll("button")].map((b) => b.textContent);

window.confirm = () => true;
window.prompt = () => "";

afterEach(() => {
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    for (const fn of [
        router.get,
        router.patch,
        form.post,
        form.put,
        form.transform,
        form.setData,
    ])
        fn.mockReset();
});

describe("Appointments page", () => {
    it("lists appointments in branch time, right to left, with numbers and times left to right", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(container.querySelector("main")?.getAttribute("dir")).toBe(
            "rtl",
        );
        expect(text).toContain("Main branch · Asia/Kabul");
        expect(text).toContain("Demo Patient");
        expect(text).toContain("2026-12-19 08:00–08:30");
        expect(text).toContain("Checkup");
        expect(text).toContain("Walk-in");
        expect(text).toContain("The hold has lapsed");
        expect(text).toContain("Archived (Expired)");
        expect(text).toContain("Reason: Private pain");
        const ltr = [...container.querySelectorAll('bdi[dir="ltr"]')].map(
            (n) => n.textContent,
        );
        expect(ltr).toContain("2026-12-19 08:00–08:30");
        expect(ltr).toContain("AP-000001");
        expect(text).toContain("Page 1 of 2");
    });

    it("offers one named button per allowed action for each state", () => {
        const container = mount();

        expect(names(item(container, "AP-000001"))).toEqual([
            "Edit",
            "Confirm",
            "Expire",
            "Cancel appointment",
        ]);
        expect(names(item(container, "AP-000002"))).toEqual([
            "Edit",
            "Check in",
            "Mark no-show",
            "Cancel appointment",
        ]);
        expect(names(item(container, "AP-000003"))).toEqual([
            "Edit",
            "Start treatment",
            "Cancel appointment",
        ]);
        expect(names(item(container, "AP-000004"))).toEqual([
            "Edit",
            "Complete",
        ]);
        expect(names(item(container, "AP-000005"))).toEqual([]);
        expect(names(item(container, "AP-000006"))).toEqual(["Archive"]);
        expect(names(item(container, "AP-000007"))).toEqual(["Restore"]);
    });

    it("sends each action to its own endpoint", () => {
        const container = mount();
        click(buttons(item(container, "AP-000002"), "Check in")[0]);
        click(buttons(item(container, "AP-000006"), "Archive")[0]);
        click(buttons(item(container, "AP-000007"), "Restore")[0]);
        click(buttons(item(container, "AP-000001"), "Cancel appointment")[0]);

        expect(router.patch.mock.calls.map((c) => c[0])).toEqual([
            "/clinics/1/branches/5/appointments/2/arrive",
            "/clinics/1/branches/5/appointments/6/archive",
            "/clinics/1/branches/5/appointments/7/restore",
            "/clinics/1/branches/5/appointments/1/cancel",
        ]);
    });

    it("does nothing when a confirmation is declined", () => {
        window.confirm = () => false;
        const container = mount();
        click(buttons(item(container, "AP-000006"), "Archive")[0]);
        window.confirm = () => true;

        expect(router.patch).not.toHaveBeenCalled();
    });

    it("hides every action and the reason without permissions", () => {
        const container = mount({ abilities: none });
        const text = container.textContent ?? "";

        expect(buttons(container, "Book appointment")).toHaveLength(0);
        expect(container.querySelectorAll("tbody tr button")).toHaveLength(0);
        expect(text).not.toContain("Private pain");
        expect(text).toContain(
            "You can view appointments but not change them.",
        );
    });

    it("books through a form without any status other than pending or confirmed", () => {
        const container = mount();
        click(buttons(container, "Book appointment")[0]);
        const form1 = container.querySelector("form") as HTMLFormElement;
        const options = [
            ...(form1.querySelectorAll(
                "select",
            ) as NodeListOf<HTMLSelectElement>),
        ].flatMap((s) => [...s.options].map((o) => o.textContent));

        expect(options).toContain("Walk-in (starts now)");
        expect(options).toContain("Pending hold");
        expect(options).not.toContain("Completed");
        expect(options).not.toContain("Cancelled");
        expect(form1.querySelector("textarea")).not.toBeNull();

        act(() =>
            form1.dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
            ),
        );
        expect(form.post).toHaveBeenCalledWith(
            "/clinics/1/branches/5/appointments",
            expect.anything(),
        );
        const transform = form.transform.mock.calls[0][0] as (
            data: typeof form.data,
        ) => Record<string, unknown>;
        const sent = transform({
            ...form.data,
            patient_id: "4",
            source: "walk_in",
            reason: "x",
        });
        expect(Object.keys(sent)).not.toContain("starts_at_local");
        expect(Object.keys(sent)).not.toContain("status");
        expect(sent.reason).toBe("x");
    });

    it("edits without sending the fixed patient, source or status", () => {
        const container = mount();
        click(buttons(item(container, "AP-000002"), "Edit")[0]);
        const edit = container.querySelector("form") as HTMLFormElement;
        act(() =>
            edit.dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
            ),
        );

        expect(form.put).toHaveBeenCalledWith(
            "/clinics/1/branches/5/appointments/2",
            expect.anything(),
        );
        const transform = form.transform.mock.calls[0][0] as (
            data: typeof form.data,
        ) => Record<string, unknown>;
        const sent = transform({
            ...form.data,
            patient_id: "4",
            dentist_id: "7",
            starts_at_local: "2026-12-19T08:00",
        });
        expect(Object.keys(sent)).not.toContain("patient_id");
        expect(Object.keys(sent)).not.toContain("source");
        expect(Object.keys(sent)).not.toContain("status");
        expect(sent.starts_at_local).toBe("2026-12-19 08:00");
    });

    it("locks dentist, service and time after check-in", () => {
        const container = mount();
        click(buttons(item(container, "AP-000003"), "Edit")[0]);
        const edit = container.querySelector("form") as HTMLFormElement;
        const disabled = [
            ...edit.querySelectorAll<HTMLElement>("select, input"),
        ]
            .filter((el) => (el as HTMLInputElement).disabled)
            .map((el) => el.getAttribute("type") ?? el.tagName.toLowerCase());

        expect(disabled).toEqual(
            expect.arrayContaining(["select", "datetime-local", "number"]),
        );
    });

    it("searches, resets and pages through the list", () => {
        const container = mount();
        const search = container.querySelectorAll("form")[0] as HTMLFormElement;
        act(() =>
            search.dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
            ),
        );
        click(buttons(container, "Reset")[0]);
        click(buttons(container, "Next")[0]);

        expect(router.get).toHaveBeenCalledTimes(3);
        expect(router.get.mock.calls[2][1]).toMatchObject({ page: 2 });
        expect(buttons(container, "Previous")[0].disabled).toBe(true);
    });

    it("shows an empty state", () => {
        const container = mount({
            appointments: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 25,
            } as never,
        });

        expect(container.textContent).toContain("No appointments found.");
    });

    it("links each appointment to its history only when given the history address", () => {
        const without = mount();
        expect(without.querySelectorAll("a")).toHaveLength(0);
        document.body.innerHTML = "";

        const container = mount({
            eventsUrl: "/clinics/1/branches/5/appointment-events",
        } as never);
        const links = [...container.querySelectorAll("a")];

        expect(links).toHaveLength(rows.length);
        expect(links[1].getAttribute("href")).toBe(
            "/clinics/1/branches/5/appointment-events?appointment_id=2",
        );
        expect(links[0].textContent).toBe("History");
    });

    it("asks for an optional note only when cancelling or marking a no-show with the reason permission", () => {
        const prompt = vi.spyOn(window, "prompt").mockReturnValue(" Called ");
        const container = mount();
        click(buttons(item(container, "AP-000002"), "Mark no-show")[0]);
        click(buttons(item(container, "AP-000002"), "Check in")[0]);

        expect(prompt).toHaveBeenCalledTimes(1);
        expect(router.patch.mock.calls[0][1]).toEqual({ note: "Called" });
        expect(router.patch.mock.calls[1][1]).toEqual({});

        prompt.mockClear();
        document.body.innerHTML = "";
        const plain = mount({ abilities: { ...all, reason: false } });
        click(buttons(item(plain, "AP-000002"), "Cancel appointment")[0]);
        expect(prompt).not.toHaveBeenCalled();
    });
});
