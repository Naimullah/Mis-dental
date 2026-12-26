// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import MeasurementUnits from "@/pages/platform/master-data/measurement-units/index";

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

const url = "/platform/master-data/measurement-units";
const roots: (() => void)[] = [];
const rows = [
    {
        code: "ml",
        name: "Millilitre",
        display_name: "میلی‌لیتر",
        translations: {
            "fa-AF": { display_name: "میلی‌لیتر", short_label: "مل" },
        },
        dimension: "volume",
        precision: 3,
        archived: false,
    },
    {
        code: "old",
        name: "Old",
        display_name: "Old",
        translations: {},
        dimension: "count",
        precision: 0,
        archived: true,
    },
];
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
    const Page = MeasurementUnits as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                filters={{
                    q: "",
                    dimension: "",
                    status: "all",
                    sort: "name",
                    dir: "asc",
                    per_page: 25,
                }}
                abilities={{ view: true, create: true, update: true }}
                units={paged(rows)}
                locales={[
                    { code: "en", native_name: "English" },
                    { code: "fa-AF", native_name: "دری" },
                ]}
                dimensions={["count", "mass", "volume", "length"]}
                {...over}
            />,
        ),
    );

    return div;
}
const unmountAll = () => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
};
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
    unmountAll();
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.form.errors = {};
    inertia.form.processing = false;
});

describe("measurement units page", () => {
    it.each(["fa-AF", "ps-AF"])(
        "renders %s right to left with codes left to right and every label translated",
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
                lang.messages["Measurement units"],
            );
            expect(div.querySelector("bdi[dir=ltr]")?.textContent).toBe("ml");
            const source = readFileSync(
                "resources/js/pages/platform/master-data/measurement-units/index.tsx",
                "utf8",
            );
            const keys = [
                ...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g),
            ].map((m) => m[2]);
            const more = [
                "Count",
                "Mass",
                "Volume",
                "Length",
                "Code",
                "Name",
                "Dimension",
                "Decimal places",
                "Active",
                "Archived",
                "Archive",
                "Restore",
                "Add unit",
                "Edit unit",
            ];
            for (const key of [...keys, ...more])
                expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
        },
    );

    it("shows the translated name and fills the fields of each language", () => {
        const div = mount();
        expect(div.querySelector("tbody")?.textContent).toContain("میلی‌لیتر");
        click(buttons("Edit")[0]);
        const field = (name: string) =>
            dialog().querySelector<HTMLInputElement>(`input[name="${name}"]`)!;
        expect(field("fa-AF.short_label").value).toBe("مل");
        expect(field("fa-AF.display_name").getAttribute("dir")).toBe("rtl");
        expect(field("en.display_name").value).toBe("");
        expect(field("en.display_name").getAttribute("dir")).toBe("ltr");
    });

    it("creates, and edits without sending the read-only code", () => {
        mount();
        click(buttons("Add unit")[0]);
        submit(dialog().querySelector("form")!);
        expect(inertia.post).toHaveBeenCalledWith(url, expect.anything());
        click(buttons("Cancel")[0]);
        expect(buttons("Edit")).toHaveLength(1);
        click(buttons("Edit")[0]);
        expect(
            dialog().querySelector<HTMLInputElement>("input")!.readOnly,
        ).toBe(true);
        submit(dialog().querySelector("form")!);
        const strip = inertia.transform.mock.calls.at(-1)![0];
        expect(strip({ code: "ml", name: "n" })).toEqual({ name: "n" });
        expect(inertia.put).toHaveBeenCalledWith(
            `${url}/ml`,
            expect.anything(),
        );
    });

    it("asks before archiving or restoring, filters, pages and shows loading", () => {
        const div = mount();
        vi.stubGlobal("confirm", () => false);
        click(buttons("Archive")[0]);
        expect(inertia.router.patch).not.toHaveBeenCalled();
        vi.stubGlobal("confirm", () => true);
        click(buttons("Restore")[0]);
        expect(inertia.router.patch).toHaveBeenCalledWith(
            `${url}/old/status`,
            { archived: false },
            expect.anything(),
        );
        expect(div.querySelector(`a[href="${url}?page=2"]`)).toBeTruthy();
        const select = div.querySelector<HTMLSelectElement>(
            'select[aria-label="Dimension"]',
        )!;
        act(() => {
            select.value = "mass";
            select.dispatchEvent(new Event("change", { bubbles: true }));
        });
        const [, query, visit] = inertia.router.get.mock.calls[0];
        expect(query.dimension).toBe("mass");
        act(() => visit.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(
            "Loading…",
        );
    });

    it("gives a viewer no change action and shows empty, errors and saving", () => {
        let div = mount({
            abilities: { view: true, create: false, update: false },
        });
        for (const label of ["Add unit", "Edit", "Archive", "Restore"])
            expect(buttons(label)).toHaveLength(0);
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "cannot change them",
        );

        unmountAll();
        inertia.form.errors = { code: "This unit code is already in use." };
        inertia.form.processing = true;
        div = mount({ units: paged([]) });
        expect(div.textContent).toContain("No measurement units found.");
        click(buttons("Add unit")[0]);
        expect(dialog().textContent).toContain("already in use");
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });
});
