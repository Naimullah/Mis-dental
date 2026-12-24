// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import StockLocations from "@/pages/clinic/stock-locations/index";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: (props: Record<string, unknown>) => <a href={String(props.href)}>{String(props.children ?? "")}</a>,
    router: { get: vi.fn(), patch: vi.fn(), post: vi.fn(), delete: vi.fn() },
    useForm: (data: Record<string, unknown>) => ({ data, errors: {}, processing: false, setData: vi.fn(), clearErrors: vi.fn(), post: vi.fn(), put: vi.fn() }),
}));

const locale = vi.hoisted(() => ({ messages: {} as Record<string, string>, direction: "ltr" }));
vi.mock("@/lib/i18n", () => ({ useTrans: () => ({ direction: locale.direction, t: (key: string) => locale.messages[key] ?? key }) }));

const roots: (() => void)[] = [];
function mount(errors?: { status?: string }) {
    const element = document.createElement("div"); document.body.append(element);
    const root = createRoot(element); roots.push(() => act(() => root.unmount()));
    act(() => root.render(<StockLocations errors={errors} clinic={{ id: 1, name: "Clinic" }} branch={{ id: 2, name: "Branch" }}
        filters={{ q: "", status: "all", sort: "name", dir: "asc" }} abilities={{ create: true, update: true }}
        locations={{ data: [], current_page: 1, last_page: 1, from: null, to: null, total: 0, per_page: 25, prev_page_url: null, next_page_url: null, links: [] }} />));
    return element;
}
afterEach(() => { roots.splice(0).forEach((unmount) => unmount()); document.body.innerHTML = ""; vi.clearAllMocks(); locale.messages = {}; locale.direction = "ltr"; });

describe("stock locations RTL screen", () => {
    it("explains why a location with a reorder policy cannot be archived", () => {
        const status = "Archive the reorder policies first.";
        expect(mount({ status }).querySelector('[role="alert"]')?.textContent).toBe(status);
    });
    it.each(["fa-AF", "ps-AF"])("renders %s with right to left direction and translated labels", (language) => {
        locale.messages = JSON.parse(readFileSync(`lang/${language}.json`, "utf8")); locale.direction = "rtl";
        const element = mount();
        expect(element.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(element.textContent).toContain(locale.messages["Stock locations"]);
        expect(element.textContent).toContain(locale.messages["No stock locations yet."]);
        const source = readFileSync("resources/js/pages/clinic/stock-locations/index.tsx", "utf8");
        const keys = [...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g)].map((match) => match[2]);
        for (const key of [...keys, "Code", "Name", "Status", "Search", "Add stock location", "Location type"])
            expect(locale.messages[key], `${language}: ${key}`).toBeTruthy();
    });
});
