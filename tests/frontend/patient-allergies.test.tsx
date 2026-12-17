// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import PatientAllergies from "@/components/patients/patient-allergies";
import type { PatientAllergyPage } from "@/components/patients/patient-allergies";

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
const form = vi.hoisted(() => ({
    data: { substance_name: "", reaction: "", severity: "unknown" },
    errors: {} as Record<string, string>,
    processing: false,
    setData: vi.fn(),
    clearErrors: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
}));

vi.mock("@inertiajs/react", () => ({ router, useForm: () => form }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

const page: PatientAllergyPage = {
    data: [
        {
            id: 1,
            substance_name: "Penicillin",
            reaction: "Rash",
            severity: "severe",
            status: "active",
            reviewed_at: "2026-12-01",
        },
        {
            id: 2,
            substance_name: "پنسلین",
            reaction: "خارش",
            severity: "mild",
            status: "inactive",
            reviewed_at: null,
        },
        {
            id: 3,
            substance_name: "Latex",
            reaction: "Itch",
            severity: "unknown",
            status: "entered_in_error",
            reviewed_at: null,
        },
    ],
    prev_page_url: null,
    next_page_url: "/next",
};

function mount(
    props: Partial<React.ComponentProps<typeof PatientAllergies>> = {},
) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <PatientAllergies
                path="/p/7"
                allergies={page}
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
    vi.restoreAllMocks();
    router.get.mockReset();
    router.patch.mockReset();
    form.post.mockReset();
});

describe("Patient allergies panel", () => {
    it("shows an access-denied state without the list", () => {
        const container = mount({ allergies: undefined, canCreate: false });

        expect(container.textContent).toContain("Access denied");
        expect(container.querySelector("form")).toBeNull();
        expect(buttons(container, "Add allergy")).toHaveLength(0);
    });

    it("renders an empty state", () => {
        const container = mount({
            allergies: { data: [], prev_page_url: null, next_page_url: null },
        });

        expect(container.textContent).toContain("No allergies recorded.");
    });

    it("lists rows with auto-direction clinical text, severity, status and review date", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(text).toContain("Penicillin");
        expect(text).toContain("پنسلین");
        expect(text).toContain("Severe · Active · Reviewed: 2026-12-01");
        expect(text).toContain("Not reviewed");
        expect(container.querySelectorAll('b[dir="auto"]')).toHaveLength(3);
        expect(
            container.querySelector('input[name="pa_q"]')?.getAttribute("dir"),
        ).toBe("auto");
    });

    it("offers only the moves each status allows and nothing for entered in error", () => {
        const container = mount();
        const rows = [...container.querySelectorAll("li")];
        const labels = (row: Element) =>
            [...row.querySelectorAll("button")].map(
                (button) => button.textContent,
            );

        expect(labels(rows[0])).toEqual([
            "Edit",
            "Mark reviewed",
            "Deactivate",
            "Mark entered in error",
        ]);
        expect(labels(rows[1])).toEqual([
            "Edit",
            "Activate",
            "Mark entered in error",
        ]);
        expect(labels(rows[2])).toEqual([]);
    });

    it("calls a named action, and confirms before marking entered in error", () => {
        const container = mount();
        act(() => buttons(container, "Mark reviewed")[0].click());
        expect(router.patch).toHaveBeenCalledWith(
            "/p/7/allergies/1/review",
            {},
            expect.objectContaining({ preserveScroll: true }),
        );

        const confirm = vi
            .fn()
            .mockReturnValueOnce(false)
            .mockReturnValueOnce(true);
        vi.stubGlobal("confirm", confirm);
        window.confirm = confirm;
        act(() => buttons(container, "Mark entered in error")[0].click());
        expect(router.patch).toHaveBeenCalledTimes(1);
        act(() => buttons(container, "Mark entered in error")[0].click());
        expect(confirm).toHaveBeenCalledTimes(2);
        expect(router.patch).toHaveBeenLastCalledWith(
            "/p/7/allergies/1/mark-entered-in-error",
            {},
            expect.anything(),
        );
    });

    it("hides write controls without permission and pages with the server links", () => {
        const container = mount({ canCreate: false, canUpdate: false });

        expect(buttons(container, "Add allergy")).toHaveLength(0);
        expect(buttons(container, "Edit")).toHaveLength(0);
        act(() => buttons(container, "Next")[0].click());
        expect(router.get).toHaveBeenCalledWith("/next", {}, expect.anything());
        expect(buttons(container, "Previous")).toHaveLength(0);
    });

    it("opens the create form with the three fields and posts to the allergies path", () => {
        const container = mount();
        act(() => buttons(container, "Add allergy")[0].click());

        expect(container.querySelectorAll("select")).toHaveLength(5);
        expect(container.textContent).toContain(
            "Enter Unknown if the reaction is not known.",
        );
        act(() =>
            container
                .querySelector<HTMLFormElement>("form:last-of-type")!
                .dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.post).toHaveBeenCalledWith(
            "/p/7/allergies",
            expect.anything(),
        );
    });
});
