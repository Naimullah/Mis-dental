// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import InventoryItems from "@/pages/clinic/inventory-items/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), patch: vi.fn(), post: vi.fn(), delete: vi.fn() },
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

const url = "/clinic/50/inventory-items";
const roots: (() => void)[] = [];
const row = (over = {}) => ({
    id: 1,
    sku: "GLOVE",
    name: "Gloves",
    category_id: 3,
    category_name: "Consumables",
    base_unit_code: "box",
    unit_name: "Box",
    lot_tracking: true,
    expiry_tracking: true,
    is_active: true,
    archived: false,
    ...over,
});
const rows = [row(), row({ id: 2, sku: "OLD", archived: true })];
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
    const Page = InventoryItems as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{
                    q: "",
                    category: "",
                    unit: "",
                    lot: "",
                    status: "all",
                    sort: "name",
                    dir: "asc",
                }}
                abilities={{ view: true, create: true, update: true }}
                items={paged(rows)}
                categories={[
                    { id: 3, name: "Consumables", is_active: true },
                    { id: 4, name: "Retired", is_active: false },
                ]}
                units={[{ code: "box", name: "Box" }]}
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

describe("inventory items page", () => {
    it.each(["fa-AF", "ps-AF"])(
        "renders %s right to left with SKUs left to right and every label translated",
        (locale) => {
            lang.messages = JSON.parse(
                readFileSync(`lang/${locale}.json`, "utf8"),
            );
            lang.direction = "rtl";
            const div = mount();
            expect(
                div.querySelector(".module-index")?.getAttribute("dir"),
            ).toBe("rtl");
            expect(div.textContent).toContain(lang.messages["Inventory items"]);
            expect(div.querySelector("bdi[dir=ltr]")?.textContent).toBe(
                "GLOVE",
            );
            const source = readFileSync(
                "resources/js/pages/clinic/inventory-items/index.tsx",
                "utf8",
            );
            const keys = [
                ...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g),
            ].map((m) => m[2]);
            const more = [
                "SKU",
                "Name",
                "Category",
                "Base unit",
                "Status",
                "Active",
                "Inactive",
                "Archived",
                "Lot and expiry",
                "Lot",
                "None",
                "Activate",
                "Deactivate",
                "Restore",
                "Archive",
                "Add item",
                "Edit item",
            ];
            for (const key of [...keys, ...more])
                expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
        },
    );

    it("creates, and edits without sending the read-only SKU", () => {
        mount();
        click(buttons("Add item")[0]);
        expect(dialog().textContent).not.toContain("Retired");
        expect(
            dialog().querySelector<HTMLInputElement>(
                "input[name=expiry_tracking]",
            )!.disabled,
        ).toBe(true);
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
        expect(strip({ sku: "GLOVE", name: "n" })).toEqual({ name: "n" });
        expect(inertia.put).toHaveBeenCalledWith(`${url}/1`, expect.anything());
    });

    it("asks before status, archive and restore, filters, pages and shows loading and refusals", () => {
        const div = mount();
        vi.stubGlobal("confirm", () => false);
        click(buttons("Archive")[0]);
        expect(inertia.router.delete).not.toHaveBeenCalled();
        vi.stubGlobal("confirm", () => true);
        click(buttons("Archive")[0]);
        expect(inertia.router.delete).toHaveBeenCalledWith(
            `${url}/1`,
            expect.anything(),
        );
        click(buttons("Restore")[0]);
        expect(inertia.router.post).toHaveBeenCalledWith(
            `${url}/2/restore`,
            {},
            expect.anything(),
        );
        click(buttons("Deactivate")[0]);
        const [target, data, options] = inertia.router.patch.mock.calls[0];
        expect([target, data]).toEqual([
            `${url}/1/status`,
            { is_active: false },
        ]);
        act(() => options.onError({ item: "Refused." }));
        expect(div.textContent).toContain("Refused.");
        expect(div.querySelector(`a[href="${url}?page=2"]`)).toBeTruthy();
        const select = div.querySelector<HTMLSelectElement>(
            'select[aria-label="Lot tracking"]',
        )!;
        act(() => {
            select.value = "yes";
            select.dispatchEvent(new Event("change", { bubbles: true }));
        });
        const [, query, visit] = inertia.router.get.mock.calls[0];
        expect(query.lot).toBe("yes");
        act(() => visit.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(
            "Loading…",
        );
    });

    it("gives a viewer no change action and shows empty, errors and saving", () => {
        let div = mount({
            abilities: { view: true, create: false, update: false },
        });
        for (const label of [
            "Add item",
            "Edit",
            "Archive",
            "Restore",
            "Deactivate",
        ])
            expect(buttons(label)).toHaveLength(0);
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "cannot change them",
        );

        unmountAll();
        inertia.form.errors = {
            sku: "This clinic already has an item with that SKU.",
        };
        inertia.form.processing = true;
        div = mount({ items: paged([]) });
        expect(div.textContent).toContain("No inventory items found.");
        click(buttons("Add item")[0]);
        expect(dialog().textContent).toContain("already has an item");
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });

    it("links each item to its units for a reader who may see them", () => {
        const div = mount({
            viewUnits: true,
            abilities: { view: true, create: false, update: false },
        });
        expect(
            div.querySelector(
                `a[href="/clinic/50/inventory-item-units?item=1"]`,
            )?.textContent,
        ).toBe("Units");
        expect(buttons("Edit")).toHaveLength(0);
    });
    it("keeps the original name while showing translated names, descriptions and field directions", () => {
        lang.direction = "rtl";
        const translations = [
            { locale_code: "fa-AF", display_name: "دستکش", description: "Sample", state: "active" },
        ];
        const div = mount({
            items: paged([row({ display_name: "دستکش", description: "Sample", translations })]),
            translationAbilities: { view: true, create: false, update: true },
            languages: [
                { code: "en", native_name: "English", text_direction: "LTR" },
                { code: "fa-AF", native_name: "دری", text_direction: "RTL" },
                { code: "ps-AF", native_name: "پښتو", text_direction: "RTL" },
            ],
        });
        expect(div.textContent).toContain("دستکش");
        expect(div.textContent).toContain("Sample");
        click(buttons("Edit")[0]);
        const fields = dialog().querySelectorAll("fieldset");
        expect(fields).toHaveLength(3);
        expect(fields[0].disabled).toBe(true);
        expect(fields[1].disabled).toBe(false);
        expect(fields[0].querySelector("input")!.dir).toBe("ltr");
        expect(fields[1].querySelector("input")!.value).toBe("دستکش");
        expect(fields[1].querySelector("textarea")!.value).toBe("Sample");
        expect(fields[2].querySelector("textarea")!.dir).toBe("rtl");
        submit(dialog().querySelector("form")!);
        const send = inertia.transform.mock.calls.at(-1)![0];
        expect(
            send({
                sku: "GLOVE",
                name: "Gloves",
                translations: [
                    { locale_code: "en", display_name: "", description: "" },
                    { ...translations[0], description: "Changed" },
                ],
            }),
        ).toEqual({
            name: "Gloves",
            translations: [{ ...translations[0], description: "Changed" }],
        });
    });

    it("shows a translation access message or an empty language list", () => {
        mount();
        click(buttons("Edit")[0]);
        expect(dialog().textContent).toContain("You do not have access to item translations.");
        expect(dialog().querySelector("fieldset")).toBeNull();
        unmountAll();
        mount({ translationAbilities: { view: true, create: true, update: true } });
        click(buttons("Add item")[0]);
        expect(dialog().textContent).toContain("No languages are enabled for this clinic.");
    });
});
