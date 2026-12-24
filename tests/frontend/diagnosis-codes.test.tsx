// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import DiagnosisCodes from "@/pages/diagnosis-codes/index";
import type { DiagnosisCode } from "@/pages/diagnosis-codes/index";

const router = vi.hoisted(() => ({
    get: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
}));
const form = vi.hoisted(() => ({
    data: { code: "", english_name: "", is_active: false } as Record<
        string,
        unknown
    >,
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

const row = (id: number, more: Partial<DiagnosisCode> = {}): DiagnosisCode => ({
    id,
    code: `CODE_${id}`,
    english_name: `Name ${id}`,
    is_active: false,
    deleted_at: null,
    reviewed: false,
    protected: false,
    ...more,
});
const rows: DiagnosisCode[] = [
    row(1, {
        code: "DENTAL_DENTAL_CARIES",
        english_name: "Dental caries",
        protected: true,
    }),
    row(2, { reviewed: true }),
    row(3, { reviewed: true, is_active: true, protected: true }),
    row(4, { deleted_at: "2026-12-01 00:00:00" }),
];
const all = { create: true, update: true, delete: true, restore: true };

function mount(
    props: Partial<React.ComponentProps<typeof DiagnosisCodes>> = {},
) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <DiagnosisCodes
                codes={
                    {
                        data: rows,
                        current_page: 2,
                        last_page: 3,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                base="/platform/master-data/diagnosis-codes"
                abilities={all}
                {...props}
            />,
        ),
    );

    return container;
}

const click = (button: HTMLElement | undefined) =>
    act(() =>
        button?.dispatchEvent(new MouseEvent("click", { bubbles: true })),
    );
const item = (container: HTMLElement, text: string) =>
    [...container.querySelectorAll("tbody tr")].find((row) =>
        row.textContent?.includes(text),
    ) as HTMLElement;
const names = (li: HTMLElement) =>
    [...li.querySelectorAll("button")].map((b) => b.textContent);
const button = (container: HTMLElement, label: string) =>
    [...container.querySelectorAll("button")].find(
        (b) => b.textContent === label,
    );

window.confirm = () => true;

afterEach(() => {
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    for (const mock of [
        ...Object.values(router),
        form.setData,
        form.post,
        form.put,
        form.transform,
    ]) {
        mock.mockReset();
    }
    form.errors = {};
});

describe("Diagnosis codes page", () => {
    it("lists codes right to left with codes and names left to right", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(container.querySelector("main")?.getAttribute("dir")).toBe(
            "rtl",
        );
        expect(text).toContain("Diagnosis codes");
        expect(text).toContain("Pending clinical review");
        expect(text).toContain("Protected code");
        expect(text).toContain("Page 2 of 3");
        expect(text).toContain("only after its label has been reviewed");
        const ltr = [...container.querySelectorAll('bdi[dir="ltr"]')].map(
            (n) => n.textContent,
        );
        expect(ltr).toContain("DENTAL_DENTAL_CARIES");
        expect(ltr).toContain("Dental caries");
    });

    it("offers only the actions each state allows", () => {
        const container = mount();

        // Unreviewed and protected: cannot be activated or archived.
        expect(names(item(container, "DENTAL_DENTAL_CARIES"))).toEqual([
            "Edit",
        ]);
        expect(names(item(container, "CODE_2"))).toEqual([
            "Edit",
            "Activate",
            "Archive",
        ]);
        expect(names(item(container, "CODE_3"))).toEqual([
            "Edit",
            "Deactivate",
        ]);
        expect(names(item(container, "CODE_4"))).toEqual(["Restore"]);

        click(button(item(container, "CODE_2"), "Activate"));
        click(button(item(container, "CODE_3"), "Deactivate"));
        click(button(item(container, "CODE_2"), "Archive"));
        click(button(item(container, "CODE_4"), "Restore"));
        expect(router.put.mock.calls.map((c) => [c[0], c[1]])).toEqual([
            [
                "/platform/master-data/diagnosis-codes/2",
                { english_name: "Name 2", is_active: true },
            ],
            [
                "/platform/master-data/diagnosis-codes/3",
                { english_name: "Name 3", is_active: false },
            ],
        ]);
        expect(router.delete.mock.calls[0][0]).toBe(
            "/platform/master-data/diagnosis-codes/2",
        );
        expect(router.patch.mock.calls[0][0]).toBe(
            "/platform/master-data/diagnosis-codes/4/restore",
        );
    });

    it("does not archive when the confirmation is declined", () => {
        window.confirm = () => false;
        const container = mount();
        click(button(item(container, "CODE_2"), "Archive"));
        window.confirm = () => true;

        expect(router.delete).not.toHaveBeenCalled();
    });

    it("hides what the user may not do and says it is read only", () => {
        const view = mount({
            abilities: {
                create: false,
                update: false,
                delete: false,
                restore: false,
            },
        });

        expect(view.textContent).toContain(
            "You can view diagnosis codes but not change them.",
        );
        expect(button(view, "Add diagnosis code")).toBeUndefined();
        expect(view.querySelectorAll("tbody tr button")).toHaveLength(0);

        const restoreOnly = mount({
            abilities: {
                create: false,
                update: false,
                delete: false,
                restore: true,
            },
        });
        expect(names(item(restoreOnly, "CODE_4"))).toEqual(["Restore"]);
    });

    it("creates with a typed code, and edits with the code read-only and never sent", () => {
        const container = mount();

        click(button(container, "Add diagnosis code"));
        expect(container.textContent).toContain("It cannot be changed later.");
        expect(
            container.querySelectorAll('input[maxlength="40"]'),
        ).toHaveLength(1);
        act(() =>
            container
                .querySelector("form[aria-busy]")
                ?.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.post).toHaveBeenCalledWith(
            "/platform/master-data/diagnosis-codes",
            expect.anything(),
        );

        click(button(item(container, "CODE_2"), "Edit"));
        expect(
            container.querySelectorAll('input[maxlength="40"]'),
        ).toHaveLength(0);
        expect(container.textContent).toContain("Edit diagnosis code");
        form.data = {
            code: "CODE_2",
            english_name: "Name 2",
            is_active: false,
        };
        act(() =>
            container
                .querySelector("form[aria-busy]")
                ?.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.put).toHaveBeenCalledWith(
            "/platform/master-data/diagnosis-codes/2",
            expect.anything(),
        );
        const sent = (
            form.transform.mock.calls.at(-1)?.[0] as (d: unknown) => unknown
        )(form.data);
        expect(sent).toEqual({ english_name: "Name 2", is_active: false });
    });

    it("shows server validation errors next to the fields", () => {
        form.errors = {
            code: "This code is already reserved.",
            english_name: "This code and label require clinical review.",
            is_active: "Choose whether the code is active.",
        };
        const container = mount();
        click(button(container, "Add diagnosis code"));

        expect(container.textContent).toContain(
            "This code is already reserved.",
        );
        expect(container.textContent).toContain(
            "This code and label require clinical review.",
        );
        expect(container.textContent).toContain(
            "Choose whether the code is active.",
        );
    });

    it("searches, resets and pages through the server with the current filters", () => {
        const container = mount({ filters: { status: "inactive" } });

        act(() =>
            container
                .querySelector("form:not([aria-busy])")
                ?.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(router.get.mock.calls[0][0]).toBe(
            "/platform/master-data/diagnosis-codes",
        );
        expect(router.get.mock.calls[0][1]).toMatchObject({
            status: "inactive",
            sort: "code",
            dir: "asc",
            per_page: "25",
        });

        click(button(container, "Next"));
        click(button(container, "Previous"));
        click(button(container, "Reset"));
        expect(router.get.mock.calls.slice(1).map((c) => c[1])).toEqual([
            { status: "inactive", page: 3 },
            { status: "inactive", page: 1 },
            {},
        ]);
    });

    it("shows the empty state, an access-denied message and the loading state", () => {
        const empty = mount({
            codes: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 25,
            } as never,
        });
        expect(empty.textContent).toContain("No diagnosis codes found.");
        expect(button(empty, "Previous")?.hasAttribute("disabled")).toBe(true);
        expect(button(empty, "Next")?.hasAttribute("disabled")).toBe(true);

        const container = mount();
        click(button(container, "Reset"));
        const options = router.get.mock.calls[0][2];
        act(() => options.onStart());
        expect(container.querySelector('[role="status"]')?.textContent).toBe(
            "Loading...",
        );
        expect(container.querySelector("main")?.getAttribute("aria-busy")).toBe(
            "true",
        );
        act(() => {
            expect(options.onHttpException({ status: 403 })).toBe(false);
            options.onFinish();
        });
        expect(container.textContent).toContain(
            "You do not have access to this page.",
        );
        expect(container.querySelector('[role="status"]')).toBeNull();
    });
});
