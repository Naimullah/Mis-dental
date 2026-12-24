// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import InventoryCategories from "@/pages/clinic/inventory-categories/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), visit: vi.fn() },
    post: vi.fn(),
    put: vi.fn(),
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: inertia.router,
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: {} as Record<string, string>,
        processing: false,
        setData: vi.fn(),
        clearErrors: vi.fn(),
        reset: vi.fn(),
        post: inertia.post,
        put: inertia.put,
    }),
}));

const lang = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "ltr" }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ direction: lang.direction, t: (key: string) => lang.messages[key] ?? key }),
}));

const roots: (() => void)[] = [];

function mount(props: Record<string, unknown> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = InventoryCategories as unknown as (props: Record<string, unknown>) => React.ReactElement;
    act(() => root.render(<Page
        clinic={{ id: 50, name: "Clinic" }}
        locales={[{ code: "en", native_name: "English" }, { code: "fa-AF", native_name: "دری" }]}
        categories={{ data: [], current_page: 1, last_page: 1, from: null, to: null, total: 0, per_page: 25, prev_page_url: null, next_page_url: null }}
        filters={{ q: "", status: "all", sort: "name", dir: "asc" }}
        abilities={{ view: true, create: true, update: true }}
        {...props}
    />));
    return div;
}

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
});

describe("inventory categories page", () => {
    it("shows the displayed name and a field per language in the form", () => {
        const category = { id: 1, code: "A", name: "Gloves", display_name: "دستکش", translations: { "fa-AF": "دستکش" }, is_active: true, deleted_at: null };
        const div = mount({ categories: { data: [category], current_page: 1, last_page: 1, from: 1, to: 1, total: 1, per_page: 25, prev_page_url: null, next_page_url: null } });
        expect(div.querySelector("tbody")?.textContent).toContain("دستکش");
        act(() => [...div.querySelectorAll("button")].find((button) => button.textContent === "Add inventory category")?.click());
        expect(div.querySelector('input[lang="en"]')?.getAttribute("dir")).toBe("ltr");
        expect(div.querySelector('input[lang="fa-AF"]')?.getAttribute("dir")).toBe("rtl");
    });

    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["Inventory categories"]);
        expect(div.textContent).toContain(lang.messages["No inventory categories found."]);
        const source = readFileSync("resources/js/pages/clinic/inventory-categories/index.tsx", "utf8");
        const keys = [...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g)].map((match) => match[2]);
        for (const key of [...keys, "Code", "Name", "Status", "Search", "Add inventory category"])
            expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
    });
});
