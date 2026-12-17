// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import DentistSchedules from "@/pages/clinic/dentist-schedules/index";
import type { Schedule } from "@/pages/clinic/dentist-schedules/index";

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
const form = vi.hoisted(() => ({
    data: {
        dentist_id: "",
        weekday: "1",
        starts_at_local: "08:00",
        ends_at_local: "12:00",
        slot_minutes: "30",
        effective_from: "",
        effective_to: "",
        room_id: "",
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
    dentist_first_name: "Zahra",
    dentist_last_name: "Ahmadi",
    effective_from: "2026-01-01",
    effective_to: null,
    slot_minutes: 30,
    room_id: null,
    room_code: null,
    deleted_at: null,
    dentist_id: 7,
};
const schedules: Schedule[] = [
    {
        ...base,
        id: 1,
        weekday: 6,
        starts_at_local: "08:00",
        ends_at_local: "12:00",
        status: "active",
        room_id: 3,
        room_code: "ROOM-01",
    },
    {
        ...base,
        id: 2,
        weekday: 4,
        starts_at_local: "09:00",
        ends_at_local: "11:00",
        status: "inactive",
        effective_to: "2026-12-31",
    },
    {
        ...base,
        id: 3,
        weekday: 2,
        starts_at_local: "13:00",
        ends_at_local: "16:00",
        status: "inactive",
        deleted_at: "2026-01-01T00:00:00Z",
    },
];
const all = { create: true, update: true, archive: true, restore: true };
const none = { create: false, update: false, archive: false, restore: false };

function mount(
    props: Partial<React.ComponentProps<typeof DentistSchedules>> = {},
) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <DentistSchedules
                branch={{ id: 5, name: "Main branch" }}
                schedules={
                    {
                        data: schedules,
                        current_page: 1,
                        last_page: 2,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                options={{
                    dentists: [{ id: 7, name: "Zahra Ahmadi" }],
                    rooms: [{ id: 3, code: "ROOM-01", name: "Demo room" }],
                }}
                base="/clinics/1/branches/5/dentist-schedules"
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
const submit = (container: HTMLElement, selector: string) =>
    act(() =>
        container
            .querySelector(selector)
            ?.dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
            ),
    );

window.confirm = () => true;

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

describe("Dentist schedules page", () => {
    it("lists periods in the page direction with times and codes left to right", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(container.querySelector("main")?.getAttribute("dir")).toBe(
            "rtl",
        );
        expect(text).toContain("Main branch");
        expect(text).toContain("Zahra Ahmadi");
        expect(text).toContain("Saturday · 08:00–12:00 · Slots of 30 minutes");
        expect(text).toContain("until 2026-12-31");
        expect(text).toContain("No end date");
        expect(text).toContain("ROOM-01 · Active");
        expect(text).toContain("Inactive");
        expect(text).toContain("Archived");
        const ltr = [...container.querySelectorAll('bdi[dir="ltr"]')].map(
            (n) => n.textContent,
        );
        expect(ltr).toContain("08:00–12:00");
        expect(ltr).toContain("ROOM-01");
        expect(text).toContain("Page 1 of 2");
    });

    it("starts the weekday list on Saturday in a right-to-left page", () => {
        const container = mount();
        const select = container.querySelector(
            'select[name="weekday"]',
        ) as HTMLSelectElement;

        expect([...select.options].map((o) => o.textContent)).toEqual([
            "All weekdays",
            "Saturday",
            "Sunday",
            "Monday",
            "Tuesday",
            "Wednesday",
            "Thursday",
            "Friday",
        ]);
    });

    it("shows an empty state", () => {
        const container = mount({
            schedules: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 25,
            } as never,
        });

        expect(container.textContent).toContain("No dentist schedules found.");
    });

    it("offers one named button per allowed action", () => {
        const container = mount();

        expect(buttons(container, "Edit")).toHaveLength(2);
        expect(buttons(container, "Activate")).toHaveLength(1);
        expect(buttons(container, "Deactivate")).toHaveLength(1);
        expect(buttons(container, "Archive")).toHaveLength(1);
        expect(buttons(container, "Restore")).toHaveLength(1);
        expect(buttons(container, "Add schedule")).toHaveLength(1);
    });

    it("hides every action the user lacks and says the page is read-only", () => {
        const container = mount({ abilities: none });

        for (const label of [
            "Edit",
            "Activate",
            "Deactivate",
            "Archive",
            "Restore",
            "Add schedule",
        ])
            expect(buttons(container, label)).toHaveLength(0);
        expect(container.textContent).toContain(
            "You can view schedules but not change them.",
        );
        expect(container.textContent).toContain("Zahra Ahmadi");
    });

    it("searches with filters, resets and pages through the server", () => {
        const container = mount();
        (container.querySelector('input[name="q"]') as HTMLInputElement).value =
            "Zahra";
        submit(container, "form.flex");
        expect(router.get).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/dentist-schedules",
            expect.objectContaining({
                q: "Zahra",
                status: "all",
                sort: "weekday",
                dir: "asc",
            }),
            expect.anything(),
        );

        act(() => buttons(container, "Next")[0].click());
        expect(router.get).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/dentist-schedules",
            expect.objectContaining({ page: 2 }),
            expect.anything(),
        );
        expect(buttons(container, "Previous")[0].disabled).toBe(true);

        act(() => buttons(container, "Reset")[0].click());
        expect(router.get).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/dentist-schedules",
            {},
            expect.anything(),
        );
    });

    it("creates with dentist and weekday, and edits without them", () => {
        const container = mount();
        act(() => buttons(container, "Add schedule")[0].click());
        expect(container.textContent).toContain("Select a dentist");
        submit(container, "form.space-y-3");
        expect(form.post).toHaveBeenCalledWith(
            "/clinics/1/branches/5/dentist-schedules",
            expect.anything(),
        );
        const create = form.transform.mock.calls[0][0] as (
            d: Record<string, unknown>,
        ) => Record<string, unknown>;
        expect(
            create({ dentist_id: "7", effective_to: "", room_id: "" }),
        ).toMatchObject({ effective_to: null, room_id: null });

        act(() => buttons(container, "Cancel")[0].click());
        act(() => buttons(container, "Edit")[0].click());
        expect(container.textContent).toContain("Edit schedule");
        expect(container.textContent).not.toContain("Select a dentist");
        submit(container, "form.space-y-3");
        expect(form.put).toHaveBeenCalledWith(
            "/clinics/1/branches/5/dentist-schedules/1",
            expect.anything(),
        );
        const edit = form.transform.mock.calls.at(-1)?.[0] as (
            d: Record<string, unknown>,
        ) => Record<string, unknown>;
        const sent = edit({
            dentist_id: "7",
            weekday: "6",
            starts_at_local: "08:00",
            effective_to: "",
            room_id: "3",
        });
        expect(Object.keys(sent)).toEqual([
            "starts_at_local",
            "effective_to",
            "room_id",
        ]);
        expect(sent.room_id).toBe("3");
    });

    it("shows validation errors next to their fields", () => {
        form.errors = {
            starts_at_local:
                "The period must lie inside one working shift of the branch.",
            schedule:
                "This period overlaps another active period of the dentist.",
        };
        const container = mount();
        act(() => buttons(container, "Add schedule")[0].click());

        expect(container.textContent).toContain(
            "The period must lie inside one working shift of the branch.",
        );
        expect(container.textContent).toContain(
            "This period overlaps another active period of the dentist.",
        );
        form.errors = {};
    });

    it("sends each action to its own route, archiving only after confirmation", () => {
        const container = mount();
        const confirm = vi
            .spyOn(globalThis.window, "confirm" as never)
            .mockReturnValue(false);
        act(() => buttons(container, "Archive")[0].click());
        expect(router.patch).not.toHaveBeenCalled();
        confirm.mockReturnValue(true);
        act(() => buttons(container, "Archive")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/dentist-schedules/2/archive",
            {},
            expect.anything(),
        );
        act(() => buttons(container, "Activate")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/dentist-schedules/2/activate",
            {},
            expect.anything(),
        );
        act(() => buttons(container, "Deactivate")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/dentist-schedules/1/deactivate",
            {},
            expect.anything(),
        );
        act(() => buttons(container, "Restore")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/dentist-schedules/3/restore",
            {},
            expect.anything(),
        );
    });

    it("shows server errors and an access-denied message from a refused action", () => {
        const container = mount();
        router.patch.mockImplementation((_url, _data, options) =>
            options.onError({
                schedule:
                    "This period overlaps another active period of the dentist.",
            }),
        );
        act(() => buttons(container, "Activate")[0].click());
        expect(container.textContent).toContain(
            "This period overlaps another active period of the dentist.",
        );

        router.patch.mockImplementation((_url, _data, options) => {
            expect(options.onHttpException({ status: 403 })).toBe(false);
        });
        act(() => buttons(container, "Deactivate")[0].click());
        expect(container.textContent).toContain(
            "You do not have access to this action.",
        );
    });
});
