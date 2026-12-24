// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import CountryLanguages from "@/pages/platform/master-data/country-languages/index";

const router = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@inertiajs/react", () => ({ Head: () => null, router }));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string> }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        direction: "rtl",
        t: (k: string, values?: Record<string, string | number>) =>
            Object.entries(values ?? {}).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                lang.messages[k] ?? k,
            ),
    }),
}));

const base = "/platform/master-data/country-languages";
const link = (over = {}) => ({
    country_code: "AF",
    country_name: "Afghanistan",
    country_active: true,
    locale_code: "ps-AF",
    locale_name: "Pashto (Afghanistan)",
    text_direction: "RTL" as const,
    locale_active: true,
    is_default: true,
    ...over,
});
const all = { view: true, create: true, update: true };
const roots: (() => void)[] = [];

function mount(over: Partial<React.ComponentProps<typeof CountryLanguages>> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    act(() =>
        root.render(
            <CountryLanguages
                links={
                    {
                        data: [link(), link({ locale_code: "fa-AF", locale_name: "Dari (Afghanistan)", is_default: false }), link({ country_code: "DE", country_name: "Germany", country_active: false, locale_code: "en", locale_name: "English", is_default: false, locale_active: false })],
                        current_page: 1,
                        last_page: 3,
                        per_page: 25,
                    } as never
                }
                filters={{ q: "af", sort: "country" }}
                countries={[{ iso2: "AF", english_name: "Afghanistan" }, { iso2: "DE", english_name: "Germany" }]}
                locales={[
                    { code: "en", english_name: "English", is_active: false },
                    { code: "fa-AF", english_name: "Dari (Afghanistan)", is_active: true },
                    { code: "ps-AF", english_name: "Pashto (Afghanistan)", is_active: true },
                ]}
                abilities={all}
                writeBase="/platform/master-data/countries"
                base={base}
                {...over}
            />,
        ),
    );

    return div;
}

const buttons = (div: HTMLElement, text: string) =>
    [...div.querySelectorAll("button")].filter((b) => b.textContent === text);
const click = (element: Element) =>
    act(() => {
        element.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    });
const submit = (element: Element) =>
    act(() => {
        element.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
    });
const choose = (element: HTMLSelectElement | HTMLInputElement, value: string) =>
    act(() => {
        const prototype = element instanceof HTMLSelectElement ? HTMLSelectElement.prototype : HTMLInputElement.prototype;
        Object.getOwnPropertyDescriptor(prototype, "value")!.set!.call(element, value);
        element.dispatchEvent(new Event(element instanceof HTMLSelectElement ? "change" : "input", { bubbles: true }));
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    lang.messages = {};
});

describe("country languages page", () => {
    it.each(["fa-AF", "ps-AF"])("renders the %s page right to left with one button per action", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        const div = mount();
        expect(div.querySelector("main")?.dir).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["Country languages"]);
        expect(div.querySelectorAll("tbody tr")).toHaveLength(3);
        const rows = [...div.querySelectorAll("tbody tr")];
        expect(rows[0].textContent).toContain(lang.messages["Clear default"]);
        expect(rows[1].textContent).toContain(lang.messages["Set default"]);
        expect(rows[1].textContent).not.toContain(lang.messages["Clear default"]);
        // A disabled language cannot be made the default, a country that is inactive is marked.
        expect(rows[2].textContent).not.toContain(lang.messages["Set default"]);
        expect(rows[2].textContent).toContain(lang.messages["Inactive country"]);
        expect(rows[2].textContent).toContain(lang.messages["Disabled"]);
        expect(div.querySelector("bdi[dir=ltr]")?.textContent).toBe("AF");
    });

    it("shows the empty state, hides forms and actions without permission and offers no add form to a viewer", () => {
        const empty = mount({ links: { data: [], current_page: 1, last_page: 1, per_page: 25 } as never });
        expect(empty.textContent).toContain("No country languages found.");

        const viewer = mount({ abilities: { view: true, create: false, update: false } });
        expect(viewer.querySelector("select[name=country]")).toBeNull();
        for (const label of ["Add language", "Set default", "Clear default", "Remove"]) {
            expect(buttons(viewer, label)).toHaveLength(0);
        }
        expect(viewer.querySelector("thead")!.textContent).not.toContain("Actions");
    });

    it("adds a language only when a country and a language are chosen and shows the server's messages", () => {
        const div = mount();
        const add = buttons(div, "Add language")[0];
        expect(add.disabled).toBe(true);
        choose(div.querySelector<HTMLSelectElement>("select[name=country]")!, "AF");
        choose(div.querySelector<HTMLSelectElement>("select[name=locale_code]")!, "fa-AF");
        expect(buttons(div, "Add language")[0].disabled).toBe(false);
        expect(div.querySelector("select[name=locale_code]")!.textContent).not.toContain("English");
        click(div.querySelector("input[name=is_default]")!);
        submit(div.querySelector("select[name=country]")!.closest("form")!);
        expect(router.post).toHaveBeenCalledWith("/platform/master-data/countries/AF/locales", { locale_code: "fa-AF", is_default: true }, expect.anything());

        const options = router.post.mock.calls[0][2];
        act(() => options.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe("Loading...");
        act(() => {
            options.onFinish();
            options.onError({ locale_code: "This language is already linked to the country.", request: "Unexpected country language fields were submitted." });
        });
        expect(div.querySelector("select[name=locale_code]")!.closest("label")!.textContent).toContain("already linked");
        expect(div.querySelector("[role=alert]")?.textContent).toBe("Unexpected country language fields were submitted.");
        act(() => options.onSuccess());
        expect(div.querySelector<HTMLSelectElement>("select[name=locale_code]")!.value).toBe("");
    });

    it("sets and clears the default and removes only after confirmation", () => {
        const confirm = vi.fn(() => false);
        vi.stubGlobal("confirm", confirm);
        const div = mount();
        click(buttons(div, "Clear default")[0]);
        expect(router.patch).toHaveBeenCalledWith("/platform/master-data/countries/AF/locales/ps-AF/default", { is_default: false }, expect.anything());
        click(buttons(div, "Set default")[0]);
        expect(router.patch).toHaveBeenLastCalledWith("/platform/master-data/countries/AF/locales/fa-AF/default", { is_default: true }, expect.anything());

        click(buttons(div, "Remove")[0]);
        expect(router.delete).not.toHaveBeenCalled();
        confirm.mockReturnValue(true);
        click(buttons(div, "Remove")[0]);
        expect(router.delete).toHaveBeenCalledWith("/platform/master-data/countries/AF/locales/ps-AF", expect.anything());
        act(() => router.delete.mock.calls[0][1].onError({ request: "Language ps-AF is not linked." }));
        expect(div.querySelector("[role=alert]")?.textContent).toBe("Language ps-AF is not linked.");
    });

    it("searches, filters, resets and pages with the current filters", () => {
        const div = mount();
        submit(div.querySelector("form[role=search]")!);
        expect(router.get.mock.calls[0][0]).toBe(base);
        expect(router.get.mock.calls[0][1]).toMatchObject({ q: "af", default: "all", sort: "country", dir: "asc", per_page: "25" });
        click(buttons(div, "Reset")[0]);
        expect(router.get.mock.calls[1][1]).toEqual({});
        click(buttons(div, "Next")[0]);
        expect(router.get.mock.calls[2][1]).toMatchObject({ q: "af", sort: "country", page: 2 });
        expect(buttons(div, "Previous")[0].disabled).toBe(true);
        expect(div.textContent).toContain("Page 1 of 3");
    });

    it("has Dari and Pashto strings for every label it uses", () => {
        const source = readFileSync("resources/js/pages/platform/master-data/country-languages/index.tsx", "utf8");
        const keys = [...source.matchAll(/\bt\(\s*"([^"]+)"/g)].map((match) => match[1]);
        expect(keys.length).toBeGreaterThan(25);
        for (const locale of ["fa-AF", "ps-AF"]) {
            const strings = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8")) as Record<string, string>;
            expect(keys.filter((key) => !strings[key])).toEqual([]);
        }
    });
});
