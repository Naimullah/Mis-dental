// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import ClinicRooms from "@/pages/clinic/rooms/index";
import type { Room } from "@/pages/clinic/rooms/index";

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
const form = vi.hoisted(() => ({
    data: { code: "", name: "", room_type: "CONSULTATION", is_active: true },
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

const rooms: Room[] = [
    {
        id: 1,
        code: "ROOM-01",
        name: "Demo consultation room",
        room_type: "CONSULTATION",
        is_active: true,
        deleted_at: null,
    },
    {
        id: 2,
        code: "ROOM-04",
        name: "اتاق ذخیره",
        room_type: "OTHER",
        is_active: false,
        deleted_at: null,
    },
    {
        id: 3,
        code: "OLD-1",
        name: "Old room",
        room_type: "TREATMENT",
        is_active: false,
        deleted_at: "2026-01-01T00:00:00Z",
    },
];

const all = { create: true, update: true, archive: true, restore: true };

function mount(props: Partial<React.ComponentProps<typeof ClinicRooms>> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <ClinicRooms
                branch={{ id: 5, name: "Main branch" }}
                rooms={
                    {
                        data: rooms,
                        current_page: 1,
                        last_page: 2,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                roomTypes={["CONSULTATION", "TREATMENT", "OTHER"]}
                base="/clinics/1/branches/5/rooms"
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

describe("Clinic rooms page", () => {
    it("lists rooms with code, type and state, in the page direction with auto-direction names", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(container.querySelector("main")?.getAttribute("dir")).toBe(
            "rtl",
        );
        expect(text).toContain("Main branch");
        const rows = [...document.querySelectorAll("main tbody tr")];
        expect(rows.map((row) =>
            [...row.querySelectorAll("td")].slice(1, 4).map((cell) => cell.textContent),
        )).toEqual([
            ["ROOM-01", "CONSULTATION", "Active"],
            ["ROOM-04", "OTHER", "Inactive"],
            ["OLD-1", "TREATMENT", "Archived"],
        ]);
        expect(container.querySelector('bdi[dir="ltr"]')?.textContent).toBe(
            "ROOM-01",
        );
        expect(text).toContain("Page 1 of 2");
    });

    it("shows an empty state", () => {
        const container = mount({
            rooms: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 25,
            } as never,
        });

        expect(container.textContent).toContain("No rooms found.");
    });

    it("offers only the actions each room allows: archive only inactive, restore only archived", () => {
        const container = mount();

        expect(buttons(container, "Edit")).toHaveLength(2);
        expect(buttons(container, "Archive")).toHaveLength(1);
        expect(buttons(container, "Restore")).toHaveLength(1);
        expect(buttons(container, "Add room")).toHaveLength(1);
    });

    it("hides every action the user lacks", () => {
        const container = mount({
            abilities: {
                create: false,
                update: false,
                archive: false,
                restore: false,
            },
        });

        for (const label of ["Edit", "Archive", "Restore", "Add room"])
            expect(buttons(container, label)).toHaveLength(0);
        expect(container.textContent).toContain("Demo consultation room");
    });

    it("searches with filters, resets and pages through the server", () => {
        const container = mount();
        const input = container.querySelector(
            'input[name="q"]',
        ) as HTMLInputElement;
        input.value = "ROOM";
        act(() =>
            container
                .querySelector("form.flex")
                ?.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(router.get).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/rooms",
            expect.objectContaining({
                q: "ROOM",
                status: "all",
                sort: "code",
                dir: "asc",
            }),
            expect.anything(),
        );

        act(() => buttons(container, "Next")[0].click());
        expect(router.get).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/rooms",
            expect.objectContaining({ page: 2 }),
            expect.anything(),
        );
        expect(buttons(container, "Previous")[0].disabled).toBe(true);

        act(() => buttons(container, "Reset")[0].click());
        expect(router.get).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/rooms",
            {},
            expect.anything(),
        );
    });

    it("creates with a code field, and edits with a read-only code that is never sent", () => {
        const container = mount();
        act(() => buttons(container, "Add room")[0].click());
        const code = container.querySelector(
            'input[maxlength="40"]',
        ) as HTMLInputElement;
        expect(code.readOnly).toBe(false);
        act(() =>
            container
                .querySelector("form.space-y-3")
                ?.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.post).toHaveBeenCalledWith(
            "/clinics/1/branches/5/rooms",
            expect.anything(),
        );

        act(() => buttons(container, "Cancel")[0].click());
        act(() => buttons(container, "Edit")[0].click());
        expect(
            (
                container.querySelector(
                    'input[maxlength="40"]',
                ) as HTMLInputElement
            ).readOnly,
        ).toBe(true);
        expect(container.textContent).toContain(
            "The room code cannot be changed.",
        );
        act(() =>
            container
                .querySelector("form.space-y-3")
                ?.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.put).toHaveBeenCalledWith(
            "/clinics/1/branches/5/rooms/1",
            expect.anything(),
        );
        const transform = form.transform.mock.calls[0][0] as (
            d: Record<string, unknown>,
        ) => Record<string, unknown>;
        expect(
            Object.keys(
                transform({
                    code: "X",
                    name: "n",
                    room_type: "OTHER",
                    is_active: true,
                }),
            ),
        ).toEqual(["name", "room_type", "is_active"]);
    });

    it("archives only after confirmation and restores directly", () => {
        const container = mount();
        const confirm = vi
            .spyOn(globalThis.window, "confirm" as never)
            .mockReturnValue(false);
        act(() => buttons(container, "Archive")[0].click());
        expect(router.patch).not.toHaveBeenCalled();

        confirm.mockReturnValue(true);
        act(() => buttons(container, "Archive")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/rooms/2/archive",
            {},
            expect.anything(),
        );

        act(() => buttons(container, "Restore")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/clinics/1/branches/5/rooms/3/restore",
            {},
            expect.anything(),
        );
    });

    it("shows server errors from a refused action", () => {
        const container = mount();
        vi.spyOn(globalThis.window, "confirm" as never).mockReturnValue(true);
        router.patch.mockImplementation((_url, _data, options) =>
            options.onError({ room: "This room may still be in use." }),
        );
        act(() => buttons(container, "Archive")[0].click());

        expect(container.textContent).toContain(
            "This room may still be in use.",
        );
    });
});
