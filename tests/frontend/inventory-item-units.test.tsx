// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import InventoryItemUnits from "@/pages/clinic/inventory-item-units/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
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

const url = "/clinic/50/inventory-item-units";
const roots: (() => void)[] = [];
const row = (over = {}) => ({
    id: 1,
    item_id: 3,
    sku: "GLOVE",
    item_name: "Gloves",
    unit_code: "box",
    unit_name: "Box",
    base_unit_name: "Piece",
    base_units_per_unit: "100.0000",
    barcode: "0042",
    archived: false,
    ...over,
});
const rows = [row(), row({ id: 2, barcode: null, archived: true })];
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
    const Page = InventoryItemUnits as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{
                    q: "",
                    item: "",
                    unit: "",
                    archived: "no",
                    sort: "name",
                    dir: "asc",
                }}
                abilities={{ view: true, create: true, update: true }}
                rows={paged(rows)}
                items={[
                    {
                        id: 3,
                        sku: "GLOVE",
                        name: "Gloves",
                        base_unit_code: "pcs",
                        base_unit_name: "Piece",
                    },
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

describe("inventory item units page", () => {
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
            expect(div.textContent).toContain(lang.messages["Item units"]);
            expect(
                [...div.querySelectorAll("bdi[dir=ltr]")].map(
                    (element) => element.textContent,
                ),
            ).toEqual(["GLOVE", "100", "0042", "GLOVE", "100"]);
            const source = readFileSync(
                "resources/js/pages/clinic/inventory-item-units/index.tsx",
                "utf8",
            );
            const keys = [
                ...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g),
            ].map((m) => m[2]);
            const more = [
                "SKU",
                "Item",
                "Unit",
                "Base units in one",
                "Barcode",
                "Add item unit",
                "Edit item unit",
                "Restore",
                "Archive",
                "None",
                "Units",
            ];
            for (const key of [...keys, ...more])
                expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
        },
    );

    it("creates, and edits without sending the item and unit", () => {
        mount();
        click(buttons("Add item unit")[0]);
        submit(dialog().querySelector("form")!);
        expect(inertia.post).toHaveBeenCalledWith(url, expect.anything());
        click(buttons("Cancel")[0]);
        expect(buttons("Edit")).toHaveLength(1);
        click(buttons("Edit")[0]);
        expect(dialog().querySelector("select")).toBeNull();
        expect(
            dialog().querySelector<HTMLInputElement>(
                "input[name=base_units_per_unit]",
            )!.value,
        ).toBe("100");
        submit(dialog().querySelector("form")!);
        const strip = inertia.transform.mock.calls.at(-1)![0];
        expect(
            strip({ item_id: "3", unit_code: "box", barcode: "0042" }),
        ).toEqual({ barcode: "0042" });
        expect(inertia.put).toHaveBeenCalledWith(`${url}/1`, expect.anything());
    });

    it("asks before archive and restore, filters, pages and shows loading and refusals", () => {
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
        const [target, data, options] = inertia.router.post.mock.calls[0];
        expect([target, data]).toEqual([`${url}/2/restore`, {}]);
        act(() => options.onError({ unit: "Refused." }));
        expect(div.textContent).toContain("Refused.");
        expect(div.querySelector(`a[href="${url}?page=2"]`)).toBeTruthy();
        const select = div.querySelector<HTMLSelectElement>(
            'select[aria-label="Item"]',
        )!;
        act(() => {
            select.value = "3";
            select.dispatchEvent(new Event("change", { bubbles: true }));
        });
        const [, query, visit] = inertia.router.get.mock.calls[0];
        expect(query.item).toBe("3");
        act(() => visit.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(
            "Loading…",
        );
    });

    it("gives a viewer no change action and shows empty, errors and saving", () => {
        let div = mount({
            abilities: { view: true, create: false, update: false },
        });
        for (const label of ["Add item unit", "Edit", "Archive", "Restore"])
            expect(buttons(label)).toHaveLength(0);
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "cannot change them",
        );

        unmountAll();
        inertia.form.errors = { barcode: "That barcode is taken." };
        inertia.form.processing = true;
        div = mount({ rows: paged([]) });
        expect(div.textContent).toContain("No item units found.");
        click(buttons("Add item unit")[0]);
        expect(dialog().textContent).toContain("That barcode is taken.");
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });
});
