// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import DocumentNumberingPolicies from "@/pages/clinic/document-numbering-policies/index";
import type { Policy } from "@/pages/clinic/document-numbering-policies/index";

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
const form = vi.hoisted(() => ({
    data: {
        scope: "branch",
        document_type: "invoice",
        prefix: "",
        include_year: true,
        number_width: "6",
        reset_period: "yearly",
    } as Record<string, unknown>,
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

const policy = (id: number, more: Partial<Policy> = {}): Policy => ({
    id,
    branch_id: null,
    scope: "clinic",
    document_type: "invoice",
    prefix: "INV",
    include_year: true,
    number_width: 6,
    reset_period: "yearly",
    is_active: false,
    example: "INV-2026-000001",
    deleted_at: null,
    ...more,
});
const rows: Policy[] = [
    policy(1),
    policy(2, {
        scope: "branch",
        branch_id: 5,
        document_type: "receipt",
        prefix: "KB-RCT",
        example: "KB-RCT-2026-000001",
        is_active: true,
    }),
    policy(3, {
        document_type: "quotation",
        prefix: "QUO",
        deleted_at: "2026-12-01 00:00:00",
    }),
];
const all = { create: true, update: true, archive: true, restore: true };

function mount(
    props: Partial<React.ComponentProps<typeof DocumentNumberingPolicies>> = {},
) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <DocumentNumberingPolicies
                branch={{ id: 5, name: "Main branch" }}
                policies={
                    {
                        data: rows,
                        current_page: 1,
                        last_page: 2,
                        per_page: 25,
                    } as never
                }
                filters={{}}
                types={["invoice", "receipt", "credit_note"]}
                resetPeriods={["never", "yearly"]}
                base="/clinics/1/branches/5/document-numbering-policies"
                abilities={all}
                clinicWide={all}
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
const item = (container: HTMLElement, text: string) =>
    [...container.querySelectorAll("tbody tr")].find((row) =>
        row.textContent?.includes(text),
    ) as HTMLElement;
const names = (li: HTMLElement) =>
    [...li.querySelectorAll("button")].map((b) => b.textContent);

window.confirm = () => true;

afterEach(() => {
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    for (const mock of [
        router.get,
        router.patch,
        form.setData,
        form.post,
        form.put,
        form.transform,
    ]) {
        mock.mockReset();
    }
    form.errors = {};
});

describe("Document numbering policies page", () => {
    it("lists policies right to left with numbers and prefixes left to right", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(container.querySelector("main")?.getAttribute("dir")).toBe(
            "rtl",
        );
        expect(text).toContain("Document numbering");
        expect(text).toContain("Main branch");
        expect(text).toContain("Invoice");
        expect(text).toContain("Whole clinic");
        expect(text).toContain("This branch");
        expect(text).toContain("Restarts every year");
        expect(text).toContain("Page 1 of 2");
        expect(text).toContain("never renumbers documents");
        const ltr = [...container.querySelectorAll('bdi[dir="ltr"]')].map(
            (n) => n.textContent,
        );
        expect(ltr).toContain("INV-2026-000001");
        expect(ltr).toContain("KB-RCT-2026-000001");
    });

    it("offers each state change as its own button for the right states", () => {
        const container = mount();

        expect(names(item(container, "INV-2026-000001"))).toEqual([
            "Edit",
            "Activate",
            "Archive",
        ]);
        expect(names(item(container, "KB-RCT-2026-000001"))).toEqual([
            "Edit",
            "Deactivate",
        ]);
        expect(names(item(container, "Quotation"))).toEqual(["Restore"]);

        click(buttons(item(container, "INV-2026-000001"), "Activate")[0]);
        click(buttons(item(container, "Quotation"), "Restore")[0]);
        click(buttons(item(container, "INV-2026-000001"), "Archive")[0]);
        expect(router.patch.mock.calls.map((c) => c[0])).toEqual([
            "/clinics/1/branches/5/document-numbering-policies/1/activate",
            "/clinics/1/branches/5/document-numbering-policies/3/restore",
            "/clinics/1/branches/5/document-numbering-policies/1/archive",
        ]);
    });

    it("hides what the user may not do, including clinic-wide changes without the main-branch right", () => {
        const view = mount({
            abilities: {
                create: false,
                update: false,
                archive: false,
                restore: false,
            },
        });
        expect(view.textContent).toContain(
            "You can view numbering policies but not change them.",
        );
        expect(buttons(view, "Add policy")).toHaveLength(0);
        expect(view.querySelectorAll("tbody tr button")).toHaveLength(0);
        document.body.innerHTML = "";

        const branchOnly = mount({
            clinicWide: {
                create: false,
                update: false,
                archive: false,
                restore: false,
            },
        });
        expect(names(item(branchOnly, "INV-2026-000001"))).toEqual([]);
        expect(names(item(branchOnly, "Quotation"))).toEqual([]);
        expect(names(item(branchOnly, "KB-RCT-2026-000001"))).toEqual([
            "Edit",
            "Deactivate",
        ]);
        click(buttons(branchOnly, "Add policy")[0]);
        const scope = [...branchOnly.querySelectorAll("select")].find((s) =>
            [...s.options].some((o) => o.textContent === "This branch"),
        ) as HTMLSelectElement;
        expect([...scope.options].map((o) => o.value)).not.toContain("clinic");
    });

    it("creates with scope and type and edits without them, showing a live example", () => {
        form.data = {
            ...form.data,
            prefix: "CN",
            include_year: false,
            number_width: "5",
            reset_period: "never",
        };
        const container = mount();
        click(buttons(container, "Add policy")[0]);

        expect(
            container.querySelector('[data-testid="preview"]')?.textContent,
        ).toBe("CN-00001");
        act(() =>
            container
                .querySelector("form")
                ?.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.post).toHaveBeenCalledWith(
            "/clinics/1/branches/5/document-numbering-policies",
            expect.anything(),
        );

        click(buttons(item(container, "INV-2026-000001"), "Edit")[0]);
        act(() =>
            container
                .querySelector("form")
                ?.dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.put).toHaveBeenCalledWith(
            "/clinics/1/branches/5/document-numbering-policies/1",
            expect.anything(),
        );
        const transform = form.transform.mock.calls.at(-1)?.[0] as (
            data: Record<string, unknown>,
        ) => Record<string, unknown>;
        expect(Object.keys(transform(form.data)).sort()).toEqual([
            "include_year",
            "number_width",
            "prefix",
            "reset_period",
        ]);
        form.data = { ...form.data, prefix: "INV", include_year: true };
    });

    it("shows validation messages from the server", () => {
        form.errors = {
            prefix: "Enter a prefix of 1 to 20 capital letters.",
            include_year: "A yearly reset needs the year in the number.",
        };
        const container = mount();
        click(buttons(container, "Add policy")[0]);

        expect(container.textContent).toContain(
            "Enter a prefix of 1 to 20 capital letters.",
        );
        expect(container.textContent).toContain(
            "A yearly reset needs the year in the number.",
        );
    });

    it("searches, resets and pages, and shows the archived hint", () => {
        const container = mount({ filters: { status: "archived" } });
        const search = container.querySelectorAll("form")[0] as HTMLFormElement;

        expect(
            [...search.querySelectorAll("select")].flatMap((s) =>
                [...s.options].map((o) => o.textContent),
            ),
        ).toEqual(
            expect.arrayContaining(["Archived", "Receipt", "Last changed"]),
        );
        expect(container.textContent).toContain(
            "Restoring a policy returns it inactive.",
        );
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

    it("shows empty, loading and denied states", () => {
        const container = mount({
            policies: {
                data: [],
                current_page: 1,
                last_page: 1,
                per_page: 25,
            } as never,
        });

        expect(container.textContent).toContain("No numbering policies found.");
        click(buttons(container, "Reset")[0]);
        const options = router.get.mock.calls[0][2] as {
            onStart: () => void;
            onFinish: () => void;
            onHttpException: (response: { status: number }) => unknown;
        };
        act(() => options.onStart());
        expect(container.querySelector('[role="status"]')?.textContent).toBe(
            "Loading...",
        );
        expect(container.querySelector("main")?.getAttribute("aria-busy")).toBe(
            "true",
        );
        act(() => options.onFinish());
        act(() => {
            options.onHttpException({ status: 403 });
        });
        expect(container.textContent).toContain(
            "You do not have access to this page.",
        );
    });
});
