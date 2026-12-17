// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import PatientMedications from "@/pages/clinic/patients/medications";
import type { Medication } from "@/pages/clinic/patients/medications";

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
const form = vi.hoisted(() => ({
    data: {
        medication_name: "",
        dose_text: "",
        frequency_text: "",
        started_on: "",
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
    Link: ({
        children,
        href,
    }: {
        children?: React.ReactNode;
        href: string;
    }) => <a href={href}>{children}</a>,
    router,
    useForm: () => form,
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ t: (message: string) => message, direction: "ltr" }),
}));

const rows: Medication[] = [
    {
        id: 1,
        medication_name: "Test medication",
        dose_text: "5 MG",
        frequency_text: "Twice daily",
        started_on: "2026-01-05",
        ended_on: null,
        status: "active",
    },
    {
        id: 2,
        medication_name: "دارو",
        dose_text: "نیم قرص",
        frequency_text: "روزانه",
        started_on: "2026-01-10",
        ended_on: "2026-02-10",
        status: "stopped",
    },
    {
        id: 3,
        medication_name: "Wrong entry",
        dose_text: "x",
        frequency_text: "y",
        started_on: "2026-01-11",
        ended_on: null,
        status: "entered_in_error",
    },
];

function mount(
    props: Partial<React.ComponentProps<typeof PatientMedications>> = {},
) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <PatientMedications
                patient={{
                    id: 7,
                    patient_no: "PT-000001",
                    name: "Demo Patient",
                }}
                path="/p/7"
                medications={{
                    data: rows,
                    prev_page_url: null,
                    next_page_url: "/next",
                }}
                filters={{}}
                canCreate
                canUpdate
                {...props}
            />,
        ),
    );

    return container;
}

const buttons = (container: HTMLElement, label: string) =>
    [...container.querySelectorAll("button")].filter(
        (button) => button.textContent === label,
    );

afterEach(() => {
    document.body.innerHTML = "";
    for (const fn of [
        router.get,
        router.patch,
        form.post,
        form.put,
        form.transform,
    ])
        fn.mockReset();
});

describe("Patient medications workflow page", () => {
    it("shows the patient header, a back link and an empty state", () => {
        const container = mount({
            medications: { data: [], prev_page_url: null, next_page_url: null },
        });

        expect(container.textContent).toContain("PT-000001 · Demo Patient");
        expect(container.querySelector('a[href="/p/7"]')?.textContent).toBe(
            "Back to patient profile",
        );
        expect(container.textContent).toContain("No medications recorded.");
    });

    it("lists rows with auto-direction clinical wording, status and dates", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(text).toContain("Dose: 5 MG");
        expect(text).toContain("Frequency: Twice daily");
        expect(text).toContain("Active · Started: 2026-01-05");
        expect(text).toContain(
            "Stopped · Started: 2026-01-10 · Ended: 2026-02-10",
        );
        expect(text).toContain("دارو");
        expect(container.querySelectorAll('b[dir="auto"]')).toHaveLength(3);
        expect(
            container.querySelector('input[name="pm_q"]')?.getAttribute("dir"),
        ).toBe("auto");
    });

    it("offers one named button per allowed action and none for entered in error", () => {
        const container = mount();
        const rowsEl = [...container.querySelectorAll("li")];
        const labels = (row: Element) =>
            [...row.querySelectorAll("button")].map(
                (button) => button.textContent,
            );

        expect(labels(rowsEl[0])).toEqual([
            "Edit",
            "Stop",
            "Mark entered in error",
        ]);
        expect(labels(rowsEl[1])).toEqual([
            "Edit",
            "Resume",
            "Mark entered in error",
        ]);
        expect(labels(rowsEl[2])).toEqual([]);
    });

    it("stops with an end date, resumes, and confirms before marking entered in error", () => {
        const container = mount();
        act(() => buttons(container, "Stop")[0].click());
        const date =
            container.querySelector<HTMLInputElement>('input[type="date"]')!;
        expect(date.getAttribute("min")).toBe("2026-01-05");
        const setter = Object.getOwnPropertyDescriptor(
            HTMLInputElement.prototype,
            "value",
        )!.set!;
        act(() => {
            setter.call(date, "2026-03-01");
            date.dispatchEvent(new Event("input", { bubbles: true }));
        });
        act(() => buttons(container, "Stop medication")[0].click());
        expect(router.patch).toHaveBeenCalledWith(
            "/p/7/medications/1/stop",
            { ended_on: "2026-03-01" },
            expect.objectContaining({ preserveScroll: true }),
        );

        act(() => buttons(container, "Resume")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/p/7/medications/2/resume",
            {},
            expect.anything(),
        );

        const confirm = vi
            .fn()
            .mockReturnValueOnce(false)
            .mockReturnValueOnce(true);
        window.confirm = confirm;
        act(() => buttons(container, "Mark entered in error")[0].click());
        expect(router.patch).toHaveBeenCalledTimes(2);
        act(() => buttons(container, "Mark entered in error")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/p/7/medications/1/mark-entered-in-error",
            {},
            expect.anything(),
        );
    });

    it("hides write controls without permission and pages with the server links", () => {
        const container = mount({ canCreate: false, canUpdate: false });

        expect(buttons(container, "Record medication")).toHaveLength(0);
        expect(buttons(container, "Edit")).toHaveLength(0);
        act(() => buttons(container, "Next")[0].click());
        expect(router.get).toHaveBeenCalledWith("/next", {}, expect.anything());
        expect(buttons(container, "Previous")).toHaveLength(0);
    });

    it("creates with the four fields and edits without sending the name", () => {
        const container = mount();
        act(() => buttons(container, "Record medication")[0].click());
        expect(container.textContent).not.toContain(
            "The medication name cannot be changed.",
        );
        act(() =>
            container
                .querySelector<HTMLFormElement>("form:last-of-type")!
                .dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.post).toHaveBeenCalledWith(
            "/p/7/medications",
            expect.anything(),
        );

        act(() => buttons(container, "Edit")[0].click());
        expect(container.textContent).toContain(
            "The medication name cannot be changed.",
        );
        expect(
            container.querySelector<HTMLInputElement>("input[readonly]"),
        ).not.toBeNull();
        act(() =>
            container
                .querySelector<HTMLFormElement>("form:last-of-type")!
                .dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.put).toHaveBeenCalledWith(
            "/p/7/medications/1",
            expect.anything(),
        );
        const send = form.transform.mock.calls[0][0] as (
            data: Record<string, string>,
        ) => Record<string, string>;
        expect(
            Object.keys(
                send({
                    medication_name: "n",
                    dose_text: "d",
                    frequency_text: "f",
                    started_on: "s",
                }),
            ),
        ).toEqual(["dose_text", "frequency_text", "started_on"]);
    });
});
