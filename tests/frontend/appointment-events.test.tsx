// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import AppointmentEvents from "@/pages/clinic/appointment-events/index";
import type { AppointmentEvent } from "@/pages/clinic/appointment-events/index";

const router = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => (
        <a href={href}>{children}</a>
    ),
    router,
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

const rows: AppointmentEvent[] = [
    {
        id: 3,
        appointment_id: 1,
        appointment_no: "AP-000001",
        patient_no: "PT-000001",
        patient_name: "Demo Patient",
        previous_status: "confirmed",
        new_status: "cancelled",
        actor_name: "Sara Admin",
        occurred_at: "2026-12-18 05:00:00",
        occurred_at_local: "2026-12-18 09:30",
        note: "Called to cancel",
    },
    {
        id: 1,
        appointment_id: 1,
        appointment_no: "AP-000001",
        patient_no: "PT-000001",
        patient_name: "Demo Patient",
        previous_status: null,
        new_status: "confirmed",
        actor_name: "Sara Admin",
        occurred_at: "2026-12-18 04:00:00",
        occurred_at_local: "2026-12-18 08:30",
    },
];

function mount(
    props: Partial<React.ComponentProps<typeof AppointmentEvents>> = {},
) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <AppointmentEvents
                branch={{ id: 5, name: "Main branch", time_zone: "Asia/Kabul" }}
                events={
                    {
                        data: rows,
                        current_page: 1,
                        last_page: 2,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                actors={[{ id: 9, name: "Sara Admin" }]}
                base="/clinics/1/branches/5/appointment-events"
                appointmentsUrl="/clinics/1/branches/5/appointments"
                abilities={{ note: true }}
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

afterEach(() => {
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    router.get.mockReset();
});

describe("Appointment history page", () => {
    it("shows the history right to left with times and numbers left to right", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(container.querySelector("main")?.getAttribute("dir")).toBe(
            "rtl",
        );
        expect(text).toContain("Main branch · Asia/Kabul");
        expect(text).toContain("Demo Patient");
        expect(text).toContain("Confirmed → Cancelled");
        expect(text).toContain("Booked as Confirmed");
        expect(text).toContain("Recorded by Sara Admin");
        expect(text).toContain("Note: Called to cancel");
        expect(text).toContain("Page 1 of 2");
        const ltr = [...container.querySelectorAll('bdi[dir="ltr"]')].map(
            (n) => n.textContent,
        );
        expect(ltr).toContain("2026-12-18 09:30");
        expect(ltr).toContain("AP-000001");
        expect(container.querySelector("a")?.getAttribute("href")).toBe(
            "/clinics/1/branches/5/appointments",
        );
    });

    it("is read-only: no action or edit controls exist", () => {
        const container = mount();
        const labels = [...container.querySelectorAll("button")].map(
            (b) => b.textContent,
        );

        expect(container.textContent).toContain(
            "This history is read-only and cannot be changed.",
        );
        for (const word of ["Edit", "Delete", "Archive", "Cancel", "Save"]) {
            expect(labels).not.toContain(word);
        }
        expect(container.querySelector("textarea")).toBeNull();
    });

    it("hides the note without permission", () => {
        const container = mount({ abilities: { note: false } });

        expect(container.textContent).not.toContain("Called to cancel");
    });

    it("searches, filters by status and actor, resets and pages", () => {
        const container = mount();
        const form = container.querySelector("form") as HTMLFormElement;
        const status = form.querySelector(
            'select[name="status"]',
        ) as HTMLSelectElement;

        expect([...status.options].map((o) => o.textContent)).toContain(
            "No-show",
        );
        expect(
            [
                ...(
                    form.querySelector(
                        'select[name="actor_id"]',
                    ) as HTMLSelectElement
                ).options,
            ].map((o) => o.textContent),
        ).toContain("Sara Admin");
        act(() =>
            form.dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
            ),
        );
        act(() => buttons(container, "Reset")[0].click());
        act(() => buttons(container, "Next")[0].click());

        expect(router.get).toHaveBeenCalledTimes(3);
        expect(router.get.mock.calls[2][1]).toMatchObject({ page: 2 });
        expect(buttons(container, "Previous")[0].disabled).toBe(true);
    });

    it("keeps the appointment filter and offers to show everything", () => {
        const container = mount({ filters: { appointment_id: 1 } });

        expect(container.textContent).toContain(
            "Showing the history of one appointment.",
        );
        expect(
            container.querySelector('input[name="appointment_id"]'),
        ).not.toBeNull();
        act(() => buttons(container, "Show all")[0].click());
        expect(router.get).toHaveBeenCalledWith(
            "/clinics/1/branches/5/appointment-events",
            {},
            expect.anything(),
        );
    });

    it("shows an empty state and a denied message from a 403", () => {
        const container = mount({
            events: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 25,
            } as never,
        });

        expect(container.textContent).toContain("No history found.");
        act(() => buttons(container, "Reset")[0].click());
        const options = router.get.mock.calls[0][2] as {
            onHttpException: (response: { status: number }) => unknown;
        };
        act(() => {
            options.onHttpException({ status: 403 });
        });
        expect(container.textContent).toContain(
            "You do not have access to this history.",
        );
    });
});
