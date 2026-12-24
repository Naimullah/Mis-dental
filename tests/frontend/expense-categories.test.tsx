// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import ExpenseCategories from "@/pages/clinic/expense-categories/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), patch: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    form: { errors: {} as Record<string, string>, processing: false },
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => (
        <a href={href}>{children}</a>
    ),
    router: inertia.router,
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: inertia.form.errors,
        processing: inertia.form.processing,
        setData: vi.fn(),
        post: inertia.post,
        put: inertia.put,
    }),
}));
const lang = vi.hoisted(() => ({
    messages: {} as Record<string, string>,
    direction: "ltr",
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        direction: lang.direction,
        t: (k: string, values?: Record<string, string | number>) =>
            Object.entries(values ?? {}).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                lang.messages[k] ?? k,
            ),
    }),
}));

const url = "/clinic/50/expense-categories";
const roots: (() => void)[] = [];
const paged = (data: unknown[]) => ({
    data,
    current_page: 1,
    last_page: 2,
    per_page: 25,
    from: 1,
    to: data.length,
    total: data.length,
    prev_page_url: null,
    next_page_url: `${url}?page=2`,
    links: [],
});
const rows = [
    {
        id: 1,
        code: "RENT",
        name: "Rent",
        display_name: "کرایه",
        translations: { "fa-AF": "کرایه" },
        is_active: true,
    },
    {
        id: 2,
        code: "OLD",
        name: "Old",
        display_name: "Old",
        translations: {},
        is_active: false,
    },
];

function mount(over: Record<string, unknown> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = ExpenseCategories as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", status: "all", sort: "name", dir: "asc" }}
                categories={paged(rows)}
                abilities={{ view: true, create: true, update: true }}
                locales={[
                    { code: "en", native_name: "English" },
                    { code: "fa-AF", native_name: "دری" },
                ]}
                {...over}
            />,
        ),
    );

    return div;
}
const buttons = (text: string) =>
    [...document.body.querySelectorAll("button")].filter(
        (b) => b.textContent === text,
    );
const click = (element: Element) =>
    act(() => {
        element.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    });
const submit = (form: Element) =>
    act(() => {
        form.dispatchEvent(
            new Event("submit", { bubbles: true, cancelable: true }),
        );
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.form.errors = {};
    inertia.form.processing = false;
});

describe("expense categories page", () => {
    it.each(["fa-AF", "ps-AF"])(
        "renders %s right to left with every label translated",
        (locale) => {
            lang.messages = JSON.parse(
                readFileSync(`lang/${locale}.json`, "utf8"),
            );
            lang.direction = "rtl";
            const div = mount();
            expect(
                div.querySelector(".module-index")?.getAttribute("dir"),
            ).toBe("rtl");
            expect(div.textContent).toContain(
                lang.messages["Expense categories"],
            );
            expect(div.querySelector("bdi[dir=ltr]")?.textContent).toBe("RENT");
            const source = readFileSync(
                "resources/js/pages/clinic/expense-categories/index.tsx",
                "utf8",
            );
            const keys = [
                ...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g),
            ].map((m) => m[2]);
            for (const key of [
                ...keys,
                "Code",
                "Name",
                "Status",
                "Activate",
                "Deactivate",
                "Add category",
                "Edit category",
            ])
                expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
        },
    );

    it("creates and edits within the clinic, keeping the code read-only", () => {
        mount();
        click(buttons("Add category")[0]);
        submit(document.querySelector("[role=dialog] form")!);
        expect(inertia.post).toHaveBeenCalledWith(url, expect.anything());
        click(buttons("Cancel")[0]);
        click(buttons("Edit")[0]);
        expect(
            document.querySelector<HTMLInputElement>("[role=dialog] input")!
                .readOnly,
        ).toBe(true);
        submit(document.querySelector("[role=dialog] form")!);
        expect(inertia.put).toHaveBeenCalledWith(`${url}/1`, expect.anything());
    });

    it("shows the displayed name and one field per language in its direction", () => {
        inertia.form.errors = { "translations.fa-AF": "Too long." };
        const div = mount();
        expect(div.querySelector("tbody")!.textContent).toContain("کرایه");
        click(buttons("Edit")[0]);
        const field = (code: string) =>
            document.querySelector<HTMLInputElement>(
                `[role=dialog] input[lang="${code}"]`,
            )!;
        expect([field("fa-AF").value, field("fa-AF").dir]).toEqual([
            "کرایه",
            "rtl",
        ]);
        expect([field("en").value, field("en").dir]).toEqual(["", "ltr"]);
        expect(document.querySelector("[role=dialog]")!.textContent).toContain(
            "Too long.",
        );
    });

    it("asks before a status change, searches, pages and shows loading and refusals", () => {
        const div = mount();
        vi.stubGlobal("confirm", () => false);
        click(buttons("Deactivate")[0]);
        expect(inertia.router.patch).not.toHaveBeenCalled();
        vi.stubGlobal("confirm", () => true);
        click(buttons("Activate")[0]);
        const [target, data, options] = inertia.router.patch.mock.calls[0];
        expect([target, data]).toEqual([
            `${url}/2/status`,
            { is_active: true },
        ]);
        act(() => options.onError({ is_active: "Refused." }));
        expect(div.textContent).toContain("Refused.");

        expect(div.querySelector(`a[href="${url}?page=2"]`)).toBeTruthy();
        const input = div.querySelector<HTMLInputElement>("input[name=q]")!;
        input.value = "ren";
        submit(input.form!);
        const [, query, visit] = inertia.router.get.mock.calls[0];
        expect(query.q).toBe("ren");
        act(() => visit.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(
            "Loading…",
        );
    });

    it("gives a viewer no change action and shows empty, errors and saving", () => {
        let div = mount({
            abilities: { view: true, create: false, update: false },
        });
        for (const label of ["Add category", "Edit", "Deactivate", "Activate"])
            expect(buttons(label)).toHaveLength(0);
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "cannot change them",
        );

        document.body.innerHTML = "";
        inertia.form.errors = {
            code: "This clinic already has that category code.",
        };
        inertia.form.processing = true;
        div = mount({ categories: paged([]) });
        expect(div.textContent).toContain("No expense categories found.");
        click(buttons("Add category")[0]);
        expect(document.querySelector("[role=dialog]")!.textContent).toContain(
            "already has that category code",
        );
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });
});
