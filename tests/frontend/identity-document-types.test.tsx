// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

import { DocumentTypeFormDialog } from "@/components/identity-document-types/document-type-form-dialog";
import IdentityDocumentTypes from "@/pages/platform/master-data/identity-document-types/index";

const inertia = vi.hoisted(() => ({
    transform: vi.fn(),
    router: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn() },
    form: { errors: {} as Record<string, string>, processing: false },
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => (
        <a href={href}>{children}</a>
    ),
    router: inertia.router,
    setLayoutProps: vi.fn(),
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: inertia.form.errors,
        processing: inertia.form.processing,
        setData: vi.fn(),
        transform: inertia.transform,
        post: vi.fn(),
        put: vi.fn(),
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

const base = "/platform/master-data/identity-document-types";
const row = (over = {}) => ({
    id: 1,
    country_code: "AF",
    code: "TAZKIRA",
    name: "Tazkira",
    optional_format_regex: "\\d{4}",
    is_active: true,
    documents_count: 3,
    ...over,
});
const paged = (data: unknown[], over = {}) => ({
    data,
    current_page: 1,
    last_page: 2,
    per_page: 25,
    from: 1,
    to: data.length,
    total: data.length,
    prev_page_url: null,
    next_page_url: `${base}?page=2`,
    links: [],
    ...over,
});
const filters = {
    country: "AF",
    status: "all",
    q: "",
    sort: "code",
    dir: "asc",
    per_page: 25,
};
const all = { view: true, create: true, update: true };
const roots: (() => void)[] = [];

function mount(over: Record<string, unknown> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = IdentityDocumentTypes as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                documentTypes={paged([
                    row(),
                    row({
                        id: 2,
                        code: "OLD_ID",
                        name: "Old",
                        is_active: false,
                        documents_count: null,
                        optional_format_regex: null,
                    }),
                ])}
                translationData={null}
                filters={filters}
                countries={[
                    {
                        iso2: "AF",
                        english_name: "Afghanistan",
                        is_active: true,
                    },
                ]}
                patternMaxLength={200}
                exportsAvailable={{ xlsx: true, pdf: true }}
                abilities={all}
                {...over}
            />,
        ),
    );

    return div;
}

const buttons = (text: string) =>
    [...document.body.querySelectorAll("button")].filter((b) => b.textContent === text);
const click = (element: Element) =>
    act(() => {
        element.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.form.errors = {};
    inertia.form.processing = false;
});

describe("identity document types page", () => {
    it.each([
        ["fa-AF", "rtl"],
        ["ps-AF", "rtl"],
    ])("renders %s right to left with codes and patterns left to right", (locale, direction) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = direction;
        const div = mount();

        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["Identity document types"]);
        expect(div.textContent).toContain(lang.messages["Usage unknown"]);
        expect(div.textContent).toContain(
            lang.messages[":count patient documents use this type"].replace(":count", "3"),
        );
        expect(div.querySelector("td[dir=ltr]")?.textContent).toBe("TAZKIRA");
        expect(div.querySelector("span.font-mono[dir=ltr]")?.textContent).toBe("\\d{4}");
        // The table and the narrow-screen list each carry one per row.
        expect(buttons(lang.messages["Edit"])).toHaveLength(4);
    });

    it("shows English on the same page left to right", () => {
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("ltr");
        expect(div.textContent).toContain("3 patient documents use this type");
        expect(div.textContent).toContain("Usage unknown");
    });

    it("shows the choose-a-country and empty states", () => {
        expect(
            mount({ documentTypes: null, filters: { ...filters, country: "" } }).textContent,
        ).toContain("Choose a country to see its identity document types.");
        document.body.innerHTML = "";
        expect(
            mount({
                documentTypes: paged([], {
                    total: 0,
                    last_page: 1,
                    next_page_url: null,
                }),
            }).textContent,
        ).toContain("No document types found.");
    });

    it("hides every change action and says so for a viewer, but keeps export", () => {
        const div = mount({
            abilities: { view: true, create: false, update: false },
        });

        for (const label of ["Add document type", "Edit", "Deactivate", "Activate"]) {
            expect(buttons(label)).toHaveLength(0);
        }
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "You can view these document types but cannot change them.",
        );
        expect(div.textContent).toContain("Export Excel");

        document.body.innerHTML = "";
        mount({ abilities: { view: true, create: true, update: false } });
        expect(buttons("Add document type")).toHaveLength(1);
        expect(buttons("Edit")).toHaveLength(0);
    });

    it("shows loading while a search or filter is requested", () => {
        const div = mount();
        const select = [...div.querySelectorAll("button[role=combobox]")].find(
            (b) => b.getAttribute("aria-label") === "Status",
        )!;
        expect(select).toBeTruthy();
        expect(div.querySelector("[role=status]")).toBeNull();

        // Simulate the request the page makes for a changed filter.
        const sort = [...div.querySelectorAll("th button")][0];
        click(sort);
        const [, , options] = inertia.router.get.mock.calls[0];
        act(() => options.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe("Loading…");
        expect(div.querySelector(".module-index")?.getAttribute("aria-busy")).toBe("true");
        act(() => options.onFinish());
        expect(div.querySelector("[role=status]")).toBeNull();
    });

    it("confirms a status change with the usage warning and shows a server refusal", () => {
        mount();
        click(buttons("Deactivate")[0]);
        const dialog = document.body.querySelector("[role=dialog]")!;
        expect(dialog.textContent).toContain("3 patient documents use this type");
        expect(dialog.textContent).toContain(
            "Existing patient documents keep this type; new documents can no longer choose it.",
        );

        click(buttons("Confirm")[0]);
        expect(inertia.router.patch).toHaveBeenCalledWith(
            `${base}/1/status`,
            { is_active: false },
            expect.anything(),
        );
        const options = inertia.router.patch.mock.calls[0][2];
        act(() => options.onStart());
        expect(buttons("Saving…")[0].disabled).toBe(true);
        act(() =>
            options.onError({
                is_active: "The country of this document type is inactive.",
            }),
        );
        act(() => options.onFinish());
        expect(document.body.querySelector("[role=alert]")?.textContent).toBe(
            "The country of this document type is inactive.",
        );
        expect(buttons("Confirm")[0].disabled).toBe(false);
    });

    it("shows field errors and the saving state in the form, and states that no document is required", () => {
        inertia.form.errors = {
            code: "Document type code already exists.",
            optional_format_regex: "The format pattern is invalid.",
        };
        inertia.form.processing = true;
        mount();
        click(buttons("Add document type")[0]);

        const dialog = document.body.querySelector("[role=dialog]")!;
        expect(dialog.textContent).toContain("Document type code already exists.");
        expect(dialog.textContent).toContain("The format pattern is invalid.");
        expect(dialog.textContent).toContain(
            "No identity document is ever required to register a patient.",
        );
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });

    const translationData = {
        abilities: all,
        locales: ["en", "fa-AF", "ps-AF"].map((code) => ({
            code,
            english_name: code,
            native_name: code,
            text_direction: code === "en" ? "LTR" : "RTL",
        })),
        translations: { 1: { en: { display_name: "Old", help_text: "Note" } } },
        removed: { 1: { "ps-AF": { display_name: "Retained", help_text: null } } },
        localized: { 1: { display_name: "Old", help_text: "Note" } },
    };

    it.each(["en", "fa-AF", "ps-AF"])(
        "renders the embedded name and help fields for %s",
        (code) => {
            lang.direction = code === "en" ? "ltr" : "rtl";
            if (code !== "en")
                lang.messages = JSON.parse(readFileSync(`lang/${code}.json`, "utf8"));
            mount({ translationData });
            click(buttons(lang.messages["Edit"] ?? "Edit")[0]);
            const form = document.querySelector("form[dir]")!;
            expect(form.getAttribute("dir")).toBe(lang.direction);
            for (const locale of translationData.locales) {
                for (const field of ["name", "help"]) {
                    const input = form.querySelector<HTMLInputElement>(
                        `#document-translation-${locale.code}-${field}`,
                    )!;
                    expect(input.lang).toBe(locale.code);
                    expect(input.dir).toBe(locale.text_direction.toLowerCase());
                    expect(input.maxLength).toBe(field === "name" ? 160 : 4000);
                }
            }
            expect(form.textContent).toContain(lang.messages["Help text"] ?? "Help text");
        },
    );

    it("submits only changed languages with explicit actions and displays server errors", () => {
        inertia.form.errors = { "translations.0.display_name": "Name required" };
        mount({ translationData });
        click(buttons("Edit")[0]);
        const input = document.querySelector<HTMLInputElement>("#document-translation-fa-AF-name")!;
        act(() => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(
                input,
                "دری",
            );
            input.dispatchEvent(new Event("input", { bubbles: true }));
        });
        expect(input.closest("section")?.textContent).toContain("Name required");
        click(buttons("Remove")[0]);
        click(buttons("Undo")[0]);
        click(buttons("Restore")[0]);
        act(() => {
            input.form!.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
        });
        const transform = inertia.transform.mock.calls.at(-1)![0];
        expect(transform({ name: "Original", optional_format_regex: "" }).translations).toEqual([
            { locale_code: "fa-AF", action: "create", display_name: "دری", help_text: null },
            {
                locale_code: "ps-AF",
                action: "restore",
                expected_name: "Retained",
                expected_help: null,
            },
        ]);
    });

    it("keeps the original name and help for conflict checks after refreshed props", () => {
        const div = document.createElement("div");
        document.body.append(div);
        const root = createRoot(div);
        roots.push(() => act(() => root.unmount()));
        const render = (name: string) =>
            act(() =>
                root.render(
                    <DocumentTypeFormDialog
                        country="AF"
                        patternMaxLength={200}
                        documentType={row()}
                        open={true}
                        onOpenChange={vi.fn()}
                        translationData={{
                            ...translationData,
                            translations: { 1: { en: { display_name: name, help_text: "Note" } } },
                        }}
                    />,
                ),
            );
        render("Old");
        click(buttons("Remove")[0]);
        render("Concurrent edit");
        const form = document.querySelector("[role=dialog] form")!;
        act(() => {
            form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
        });
        const transform = inertia.transform.mock.calls.at(-1)![0];
        expect(transform({ name: "Original", optional_format_regex: "" }).translations).toEqual([
            { locale_code: "en", action: "remove", expected_name: "Old", expected_help: "Note" },
        ]);
    });

    it("displays the empty and saving states inside create", () => {
        inertia.form.processing = true;
        mount({ translationData });
        click(buttons("Add document type")[0]);
        const dialog = document.querySelector("[role=dialog]")!;
        expect(dialog.textContent).toContain("No translations found.");
        expect(dialog.querySelector("fieldset[aria-busy=true]")).toBeTruthy();
    });

    it("denies access to translation fields when only parent access is granted", () => {
        mount({ translationData: { abilities: { view: false, create: false, update: false } } });
        click(buttons("Edit")[0]);
        expect(document.querySelector("[role=alert]")?.textContent).toContain(
            "permission to view document translations",
        );
        expect(document.querySelector("#document-translation-en-name")).toBeNull();
    });

    it("allows a viewer to read translations without edit controls", () => {
        const view = { view: true, create: false, update: false };
        mount({ abilities: view, translationData: { ...translationData, abilities: view } });
        click(buttons("Translations")[0]);
        expect(
            document.querySelector<HTMLInputElement>("#document-translation-en-name")?.readOnly,
        ).toBe(true);
        expect(buttons("Remove")).toHaveLength(0);
        expect(buttons("Save")).toHaveLength(0);
    });

    it("has Dari and Pashto text for every label on the page and in its dialog", () => {
        const sources = [
            "resources/js/pages/platform/master-data/identity-document-types/index.tsx",
            "resources/js/components/identity-document-types/document-type-form-dialog.tsx",
            "resources/js/components/identity-document-types/translation-fields.tsx",
        ]
            .map((file) => readFileSync(file, "utf8"))
            .join("\n");
        const keys = [...sources.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g)].map((m) =>
            m[2].replace(/\\\\/g, "\\"),
        );
        expect(keys.length).toBeGreaterThan(30);

        for (const locale of ["fa-AF", "ps-AF"]) {
            const messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8")) as Record<
                string,
                string
            >;
            for (const key of keys) {
                expect(messages[key], `${locale}: ${key}`).toBeTruthy();
            }
        }
    });
});
