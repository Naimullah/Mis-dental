// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import DocumentTemplates from "@/pages/clinic/document-templates/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), patch: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
    transform: vi.fn(),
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
        transform: inertia.transform,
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

const url = "/clinic/50/document-templates";
const roots: (() => void)[] = [];
const row = (over = {}) => ({
    id: 1,
    code: "patient-receipt",
    branch_id: null,
    document_type: "receipt",
    locale_code: "fa-AF",
    title: "Patient receipt",
    paper_size: "A4",
    header_text: null,
    footer_text: null,
    show_logo: false,
    version_no: 2,
    numbering_system_code: null,
    is_active: true,
    can_update: true,
    ...over,
});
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

function mount(over: Record<string, unknown> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = DocumentTemplates as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic", default_locale_code: "en" }}
                filters={{
                    q: "",
                    type: "",
                    locale: "",
                    branch: "",
                    status: "all",
                    sort: "title",
                    dir: "asc",
                }}
                abilities={{ view: true, create: true, update: true }}
                templates={paged([row()])}
                branches={[{ id: 7, name: "Main", can_create: true }]}
                locales={[
                    {
                        code: "en",
                        english_name: "English",
                        native_name: "English",
                    },
                    { code: "fa-AF", english_name: "Dari", native_name: "دری" },
                ]}
                types={[
                    { value: "receipt", label: "Receipt" },
                    { value: "invoice", label: "Invoice" },
                ]}
                paperSizes={["A4", "THERMAL_80"]}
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
const dialog = () => document.querySelector("[role=dialog]")!;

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

describe("document templates page", () => {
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
                lang.messages["Document templates"],
            );
            expect(div.textContent).toContain(lang.messages["Whole clinic"]);
            const source = readFileSync(
                "resources/js/pages/clinic/document-templates/index.tsx",
                "utf8",
            );
            const keys = [
                ...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g),
            ].map((m) => m[2]);
            const more = [
                "Title",
                "Document type",
                "Language",
                "Branch",
                "Version",
                "Status",
                "Header text",
                "Footer text",
                "Add template",
                "Edit template",
                "View template",
                "Activate",
                "Deactivate",
                "Edit",
                "View",
            ];
            for (const key of [...keys, ...more])
                expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
        },
    );

    it("creates and edits, fixing the code and branch and writing text in its language direction", () => {
        mount();
        click(buttons("Add template")[0]);
        submit(dialog().querySelector("form")!);
        expect(inertia.post).toHaveBeenCalledWith(url, expect.anything());
        click(buttons("Cancel")[0]);
        click(buttons("Edit")[0]);
        expect(
            dialog().querySelector<HTMLInputElement>("input")!.readOnly,
        ).toBe(true);
        expect(dialog().querySelector("textarea")!.getAttribute("dir")).toBe(
            "rtl",
        );
        submit(dialog().querySelector("form")!);
        const strip = inertia.transform.mock.calls[0][0];
        expect(strip({ code: "a", branch_id: "7", title: "b" })).toEqual({
            title: "b",
        });
        expect(inertia.put).toHaveBeenCalledWith(`${url}/1`, expect.anything());
    });

    it("asks before a status change, searches, filters, pages and shows loading", () => {
        const div = mount();
        vi.stubGlobal("confirm", () => false);
        click(buttons("Deactivate")[0]);
        expect(inertia.router.patch).not.toHaveBeenCalled();
        vi.stubGlobal("confirm", () => true);
        click(buttons("Deactivate")[0]);
        expect(inertia.router.patch).toHaveBeenCalledWith(
            `${url}/1/status`,
            { is_active: false },
            expect.anything(),
        );
        expect(div.querySelector(`a[href="${url}?page=2"]`)).toBeTruthy();

        const type = div.querySelector<HTMLSelectElement>(
            'select[aria-label="Document type"]',
        )!;
        act(() => {
            type.value = "invoice";
            type.dispatchEvent(new Event("change", { bubbles: true }));
        });
        const [, query, visit] = inertia.router.get.mock.calls[0];
        expect(query.type).toBe("invoice");
        act(() => visit.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(
            "Loading…",
        );
    });

    it("shows a viewer the content without change actions, and empty, error and saving states", () => {
        let div = mount({
            abilities: { view: true, create: false, update: false },
            templates: paged([row({ can_update: false })]),
        });
        for (const label of ["Add template", "Edit", "Deactivate"])
            expect(buttons(label)).toHaveLength(0);
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "cannot change them",
        );
        click(buttons("View")[0]);
        expect(dialog().querySelector("textarea")!.readOnly).toBe(true);
        expect(buttons("Save")).toHaveLength(0);

        roots.splice(0).forEach((unmount) => unmount());
        document.body.innerHTML = "";
        inertia.form.errors = {
            locale_code: "Choose a language enabled for this clinic.",
        };
        inertia.form.processing = true;
        div = mount({ templates: paged([]) });
        expect(div.textContent).toContain("No templates found.");
        click(buttons("Add template")[0]);
        expect(dialog().textContent).toContain("Choose a language enabled");
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });
});
