// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import Specialties from "@/pages/platform/master-data/specialties/index";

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

const url = "/platform/master-data/specialties";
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
    { id: 1, code: "ORTHODONTICS", name: "Orthodontics", is_active: true },
    { id: 2, code: "OLD", name: "Old", is_active: false },
];

function mount(over: Record<string, unknown> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = Specialties as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                filters={{
                    q: "",
                    status: "all",
                    sort: "name",
                    dir: "asc",
                    per_page: 25,
                }}
                specialties={paged(rows)}
                abilities={{ view: true, create: true, update: true }}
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

describe("specialties page", () => {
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
            expect(div.textContent).toContain(lang.messages["Specialties"]);
            expect(div.querySelector("bdi[dir=ltr]")?.textContent).toBe(
                "ORTHODONTICS",
            );

            const source = readFileSync(
                "resources/js/pages/platform/master-data/specialties/index.tsx",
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
                "Active",
                "Inactive",
                "Activate",
                "Deactivate",
                "Add specialty",
                "Edit specialty",
            ]) {
                expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
            }
        },
    );

    it("creates and edits, keeping the code read-only on edit", () => {
        mount();
        click(buttons("Add specialty")[0]);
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

    it("asks before changing the status and shows a refusal", () => {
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
        act(() => options.onStart());
        expect(buttons("Activate")[0].disabled).toBe(true);
        act(() => options.onError({ is_active: "Refused." }));
        act(() => options.onFinish());
        expect(div.textContent).toContain("Refused.");
    });

    it("searches, sorts, pages and shows loading", () => {
        const div = mount();
        expect(div.querySelector(`a[href="${url}?page=2"]`)).toBeTruthy();
        const input = div.querySelector<HTMLInputElement>("input[name=q]")!;
        input.value = "ortho";
        submit(input.form!);
        const [, query, options] = inertia.router.get.mock.calls[0];
        expect(query.q).toBe("ortho");
        act(() => options.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(
            "Loading…",
        );
        click(div.querySelector("th button")!);
        expect(inertia.router.get.mock.calls[1][1]).toMatchObject({
            sort: "code",
            dir: "asc",
        });
    });

    it("gives a viewer no change action and shows empty, errors and saving", () => {
        let div = mount({
            abilities: { view: true, create: false, update: false },
        });
        for (const label of ["Add specialty", "Edit", "Deactivate", "Activate"])
            expect(buttons(label)).toHaveLength(0);
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "cannot change them",
        );

        document.body.innerHTML = "";
        inertia.form.errors = { code: "Specialty code already exists." };
        inertia.form.processing = true;
        div = mount({ specialties: paged([]) });
        expect(div.textContent).toContain("No specialties found.");
        click(buttons("Add specialty")[0]);
        expect(document.querySelector("[role=dialog]")!.textContent).toContain(
            "Specialty code already exists.",
        );
        expect(buttons("Saving…")[0].disabled).toBe(true);
    });
});
