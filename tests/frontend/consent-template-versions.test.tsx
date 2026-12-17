// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import ConsentTemplateVersions from "@/pages/clinic/consent-templates/versions";
import type { Version } from "@/pages/clinic/consent-templates/versions";

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
const form = vi.hoisted(() => ({
    data: {
        locale_code: "",
        version_code: "",
        effective_from: "",
        content: "",
    },
    errors: {} as Record<string, string>,
    processing: false,
    setData: vi.fn(),
    clearErrors: vi.fn(),
    reset: vi.fn(),
    post: vi.fn(),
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
    useTrans: () => ({
        t: (message: string, values?: Record<string, string | number>) =>
            Object.entries(values ?? {}).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
        direction: "rtl",
    }),
}));

const hash = "a1b2c3d4e5f6".padEnd(64, "0");
const rows: Version[] = [
    {
        id: 1,
        locale_code: "en",
        version_code: "V1",
        text_hash: hash,
        effective_from: "2026-01-01",
        effective_to: null,
        status: "current",
    },
    {
        id: 2,
        locale_code: "fa-AF",
        version_code: "V2",
        text_hash: hash,
        effective_from: "2999-01-01",
        effective_to: null,
        status: "scheduled",
    },
    {
        id: 3,
        locale_code: "en",
        version_code: "V0",
        text_hash: hash,
        effective_from: "2025-01-01",
        effective_to: "2025-12-31",
        status: "ended",
    },
    {
        id: 4,
        locale_code: "en",
        version_code: "VX",
        text_hash: hash,
        effective_from: "2999-06-01",
        effective_to: "2999-06-01",
        status: "withdrawn",
    },
];

function mount(
    props: Partial<React.ComponentProps<typeof ConsentTemplateVersions>> = {},
) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    act(() =>
        root.render(
            <ConsentTemplateVersions
                template={{
                    id: 7,
                    consent_code: "GENERAL_TREATMENT",
                    consent_type: "GENERAL",
                    archived: false,
                }}
                versions={{
                    data: rows,
                    current_page: 1,
                    last_page: 2,
                    from: 1,
                    to: 4,
                    total: 6,
                    per_page: 25,
                    prev_page_url: null,
                    next_page_url: "/n",
                }}
                filters={{}}
                locales={[
                    {
                        code: "en",
                        english_name: "English",
                        native_name: null,
                        text_direction: "LTR",
                    },
                    {
                        code: "fa-AF",
                        english_name: "Dari",
                        native_name: "دری",
                        text_direction: "RTL",
                    },
                ]}
                base="/clinic/41/consent-templates/7/versions"
                backUrl="/clinic/41/consent-templates"
                today="2026-12-16"
                abilities={{ create: true, update: true }}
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
        form.reset,
        form.setData,
    ])
        fn.mockReset();
});

describe("Consent template versions page", () => {
    it("shows the template header, back link, rows, statuses and a shortened hash only", () => {
        const container = mount();
        const text = container.textContent ?? "";

        expect(container.querySelector("main")?.getAttribute("dir")).toBe(
            "rtl",
        );
        expect(text).toContain("GENERAL_TREATMENT · GENERAL");
        expect(
            container.querySelector('a[href="/clinic/41/consent-templates"]')
                ?.textContent,
        ).toBe("Back to consent templates");
        expect(text).toContain("Current · Start date: 2026-01-01");
        expect(text).toContain("Scheduled · Start date: 2999-01-01");
        expect(text).toContain(
            "Ended · Start date: 2025-01-01 · End date: 2025-12-31",
        );
        expect(text).toContain("Withdrawn");
        expect(text).toContain("Dari · fa-AF");
        expect(text).toContain("a1b2c3d4e5f6…");
        expect(text).not.toContain(hash);
        expect(container.querySelectorAll('b[dir="ltr"]')).toHaveLength(4);
        expect(text).toContain("Page 1 of 2");
    });

    it("shows an empty state and an archived notice without a publish button", () => {
        const container = mount({
            versions: {
                data: [],
                current_page: 1,
                last_page: 1,
                from: null,
                to: null,
                total: 0,
                per_page: 25,
                prev_page_url: null,
                next_page_url: null,
            },
            template: {
                id: 7,
                consent_code: "X",
                consent_type: "GENERAL",
                archived: true,
            },
            abilities: { create: false, update: false },
        });

        expect(container.textContent).toContain("No versions published.");
        expect(container.textContent).toContain(
            "An archived template cannot take new versions.",
        );
        expect(buttons(container, "Publish version")).toHaveLength(0);
    });

    it("offers End only on open versions and Withdraw only on scheduled ones", () => {
        const container = mount();
        const items = [...container.querySelectorAll("li")];
        const labels = (item: Element) =>
            [...item.querySelectorAll("button")].map(
                (button) => button.textContent,
            );

        expect(labels(items[0])).toEqual(["End version"]);
        expect(labels(items[1])).toEqual(["End version", "Withdraw"]);
        expect(labels(items[2])).toEqual([]);
        expect(labels(items[3])).toEqual([]);
    });

    it("ends with a date that cannot be in the past, and withdraws after confirmation", () => {
        const container = mount();
        act(() => buttons(container, "End version")[0].click());
        const date =
            container.querySelector<HTMLInputElement>('input[type="date"]')!;
        expect(date.getAttribute("min")).toBe("2026-12-16");
        const setter = Object.getOwnPropertyDescriptor(
            HTMLInputElement.prototype,
            "value",
        )!.set!;
        act(() => {
            setter.call(date, "2027-01-31");
            date.dispatchEvent(new Event("input", { bubbles: true }));
        });
        act(() =>
            container
                .querySelector<HTMLFormElement>("li form")!
                .dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(router.patch).toHaveBeenCalledWith(
            "/clinic/41/consent-templates/7/versions/1/end",
            { effective_to: "2027-01-31" },
            expect.objectContaining({ preserveScroll: true }),
        );

        const confirm = vi
            .fn()
            .mockReturnValueOnce(false)
            .mockReturnValueOnce(true);
        window.confirm = confirm;
        act(() => buttons(container, "Withdraw")[0].click());
        expect(router.patch).toHaveBeenCalledTimes(1);
        act(() => buttons(container, "Withdraw")[0].click());
        expect(router.patch).toHaveBeenLastCalledWith(
            "/clinic/41/consent-templates/7/versions/2/end",
            { effective_to: "2999-01-01" },
            expect.anything(),
        );
    });

    it("hides write controls without permission and pages through the server", () => {
        const container = mount({
            abilities: { create: false, update: false },
        });

        expect(buttons(container, "Publish version")).toHaveLength(0);
        expect(buttons(container, "End version")).toHaveLength(0);
        act(() => buttons(container, "Next")[0].click());
        expect(router.get).toHaveBeenCalledWith(
            "/clinic/41/consent-templates/7/versions",
            { page: 2 },
            expect.anything(),
        );
        expect(buttons(container, "Previous")[0].disabled).toBe(true);
    });

    it("publishes with a language, code, date and text, and clears the form on cancel", () => {
        const container = mount();
        act(() => buttons(container, "Publish version")[0].click());
        const textarea = container.querySelector("textarea")!;
        expect(textarea.getAttribute("dir")).toBe("auto");
        expect(container.textContent).toContain(
            "The text cannot be changed after publishing.",
        );
        expect(container.querySelector('input[type="date"]')).not.toBeNull();

        act(() =>
            container
                .querySelector<HTMLFormElement>("form:first-of-type")!
                .dispatchEvent(
                    new Event("submit", { bubbles: true, cancelable: true }),
                ),
        );
        expect(form.post).toHaveBeenCalledWith(
            "/clinic/41/consent-templates/7/versions",
            expect.objectContaining({ preserveScroll: true }),
        );

        act(() => buttons(container, "Cancel")[0].click());
        expect(form.reset).toHaveBeenCalled();
        expect(container.querySelector("textarea")).toBeNull();
    });

    it("searches with only the filled filters", () => {
        const container = mount({ filters: { q: "V1", locale: "en" } });
        const search =
            container.querySelector<HTMLInputElement>('input[name="q"]')!;
        expect(search.defaultValue).toBe("V1");
        expect(
            container.querySelector<HTMLSelectElement>('select[name="locale"]')!
                .value,
        ).toBe("en");
        const forms = container.querySelectorAll("form");
        act(() =>
            forms[forms.length - 1].dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
            ),
        );
        expect(router.get).toHaveBeenCalledWith(
            "/clinic/41/consent-templates/7/versions",
            expect.objectContaining({
                q: "V1",
                locale: "en",
                sort: "effective_from",
                dir: "desc",
            }),
            expect.anything(),
        );
    });
});
