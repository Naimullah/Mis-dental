// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import PublicHolidays from "@/pages/platform/master-data/public-holidays/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn() },
    patch: vi.fn(),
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
    setLayoutProps: vi.fn(),
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: inertia.form.errors,
        processing: inertia.form.processing,
        setData: vi.fn(),
        clearErrors: vi.fn(),
        patch: inertia.patch,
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

const base = "/platform/master-data/public-holidays";
const row = (over = {}) => ({
    id: 1,
    administrative_area_id: null,
    administrative_area: null,
    holiday_date: "2027-03-21",
    name: "Nowruz",
    status: "draft",
    ...over,
});
const rows = [
    row(),
    row({ id: 2, name: "Independence Day", status: "confirmed" }),
    row({
        id: 3,
        name: "Old day",
        status: "cancelled",
        administrative_area_id: 9,
        administrative_area: { id: 9, canonical_name: "Kabul" },
    }),
];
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
    sort: "holiday_date",
    dir: "asc",
    per_page: 25,
};
const all = { create: true, update: true, confirm: true, cancel: true };
const none = { create: false, update: false, confirm: false, cancel: false };
const roots: (() => void)[] = [];

function mount(over: Record<string, unknown> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = PublicHolidays as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                holidays={paged(rows)}
                filters={filters}
                countries={[{ iso2: "AF", english_name: "Afghanistan" }]}
                areas={[]}
                exportsAvailable={{ xlsx: true, pdf: true }}
                abilities={all}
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
const dialog = () => document.body.querySelector("[role=dialog]")!;

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
    inertia.form.errors = {};
    inertia.form.processing = false;
});

describe("public holidays page", () => {
    it.each(["fa-AF", "ps-AF"])(
        "renders %s right to left with dates left to right",
        (locale) => {
            lang.messages = JSON.parse(
                readFileSync(`lang/${locale}.json`, "utf8"),
            );
            lang.direction = "rtl";
            const div = mount();

            expect(
                div.querySelector(".module-index")?.getAttribute("dir"),
            ).toBe("rtl");
            expect(div.textContent).toContain(lang.messages["Public holidays"]);
            expect(div.textContent).toContain(lang.messages["Draft"]);
            expect(div.querySelector("bdi[dir=ltr]")?.textContent).toBe(
                "2027-03-21",
            );
            click(buttons(lang.messages["Add public holiday"])[0]);
            expect(dialog().querySelector("form")?.getAttribute("dir")).toBe(
                "rtl",
            );
        },
    );

    it("offers each row only its own state action and no edit on a cancelled holiday", () => {
        mount();
        expect(buttons("Confirm")).toHaveLength(1);
        expect(buttons("Cancel holiday")).toHaveLength(1);
        expect(buttons("Reopen")).toHaveLength(1);
        expect(buttons("Edit").map((b) => b.disabled)).toEqual([
            false,
            false,
            true,
        ]);
    });

    it("names the area of a holiday, and Nationwide without one", () => {
        const div = mount();
        expect(div.textContent).toContain("Kabul");
        expect(div.textContent).toContain("Nationwide");
    });

    it("shows the choose-a-country and empty states", () => {
        expect(
            mount({ holidays: null, filters: { ...filters, country: "" } })
                .textContent,
        ).toContain("Choose a country to see its public holidays.");
        document.body.innerHTML = "";
        expect(
            mount({
                holidays: paged([], { last_page: 1, next_page_url: null }),
            }).textContent,
        ).toContain("No public holidays found.");
    });

    it("shows a viewer the list and exports but no change action", () => {
        const div = mount({ abilities: none });
        for (const label of [
            "Add public holiday",
            "Edit",
            "Confirm",
            "Cancel holiday",
            "Reopen",
        ]) {
            expect(buttons(label)).toHaveLength(0);
        }
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "cannot change them",
        );
        expect(div.textContent).toContain("Export Excel");
    });

    it("searches, pages and shows loading while the request runs", () => {
        const div = mount();
        expect(div.querySelector(`a[href="${base}?page=2"]`)).toBeTruthy();
        expect(buttons("Previous")[0].disabled).toBe(true);

        const input = div.querySelector<HTMLInputElement>("input[name=q]")!;
        input.value = "now";
        act(() => {
            input.form!.dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
            );
        });
        const [, query, options] = inertia.router.get.mock.calls[0];
        expect(query.q).toBe("now");
        act(() => options.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(
            "Loading…",
        );
        expect(
            div.querySelector(".module-index")?.getAttribute("aria-busy"),
        ).toBe("true");
        act(() => options.onFinish());
        expect(div.querySelector("[role=status]")).toBeNull();
    });

    it.each([
        ["Confirm", 1, "confirm", "This date becomes an official holiday."],
        [
            "Cancel holiday",
            2,
            "cancel",
            "This date will no longer be an official holiday.",
        ],
        [
            "Reopen",
            3,
            "reopen",
            "The holiday returns to draft and must be confirmed again.",
        ],
    ])(
        "runs %s as its own named action after a confirmation",
        (label, id, action, text) => {
            mount();
            click(buttons(label)[0]);
            expect(dialog().textContent).toContain(text);
            const run = [...dialog().querySelectorAll("button")].find(
                (b) => b.textContent === label,
            )!;
            click(run);
            expect(inertia.patch).toHaveBeenCalledWith(
                `${base}/${id}/${action}`,
                expect.anything(),
            );
        },
    );

    it("shows a refused state change and the saving state", () => {
        inertia.form.errors = {
            status: "A Cancelled holiday cannot become Confirmed.",
        };
        inertia.form.processing = true;
        mount();
        click(buttons("Reopen")[0]);
        expect(dialog().textContent).toContain("cannot become Confirmed");
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });

    it("shows field errors and saving in the form, which has no status choice", () => {
        inertia.form.errors = {
            name: "A holiday with this name already exists on this date for the same area.",
            holiday_date: "The date is invalid.",
        };
        inertia.form.processing = true;
        mount();
        click(buttons("Add public holiday")[0]);
        expect(dialog().textContent).toContain("already exists");
        expect(dialog().textContent).toContain("The date is invalid.");
        expect(dialog().textContent).toContain("Status: Draft");
        expect(dialog().querySelectorAll("select")).toHaveLength(1);
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });

    it("creates with a post and edits with a put", () => {
        mount({ holidays: paged([row()]) });
        const submit = () =>
            act(() => {
                dialog()
                    .querySelector("form")!
                    .dispatchEvent(
                        new Event("submit", {
                            bubbles: true,
                            cancelable: true,
                        }),
                    );
            });
        click(buttons("Add public holiday")[0]);
        submit();
        expect(inertia.post).toHaveBeenCalledWith(base, expect.anything());
        click(
            [...dialog().querySelectorAll("button")].find(
                (b) => b.textContent === "Cancel",
            )!,
        );
        click(buttons("Edit")[0]);
        submit();
        expect(inertia.put).toHaveBeenCalledWith(
            `${base}/1`,
            expect.anything(),
        );
    });

    it("has Dari and Pashto text for every label", () => {
        const source = readFileSync(
            "resources/js/pages/platform/master-data/public-holidays/index.tsx",
            "utf8",
        );
        const keys = [...source.matchAll(/(["'])((?:\\.|(?!\1).)*)\1/g)]
            .map((m) => m[2])
            .filter((key) =>
                /^[A-Z].*( |…)|^(Name|Status|Search|Edit|Save|Cancel|Close|Confirm|Reopen|Draft|Confirmed|Cancelled|Actions|Previous|Next|Nationwide|All|Country)$/.test(
                    key,
                ),
            );
        expect(keys.length).toBeGreaterThan(30);

        for (const locale of ["fa-AF", "ps-AF"]) {
            const messages = JSON.parse(
                readFileSync(`lang/${locale}.json`, "utf8"),
            ) as Record<string, string>;
            for (const key of keys) {
                expect(messages[key], `${locale}: ${key}`).toBeTruthy();
            }
        }
    });
});
