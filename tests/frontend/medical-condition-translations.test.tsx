// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import { TranslationFields } from "@/components/medical-conditions/translation-fields";

const router = vi.hoisted(() => ({ put: vi.fn() }));

vi.mock("@inertiajs/react", () => ({ router }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({ t: (message: string) => message }),
}));

const locales = [
    {
        code: "en",
        english_name: "English",
        native_name: "English",
        text_direction: "LTR",
    },
    {
        code: "fa-AF",
        english_name: "Dari",
        native_name: "دری",
        text_direction: "RTL",
    },
];
const url = "/platform/master-data/medical-conditions/7/translations";
const all = { view: true, create: true, update: true };

async function mount(
    abilities = all,
    locked = false,
    reply: Promise<Response> | Response = new Response(
        JSON.stringify({
            data: [
                {
                    locale_code: "en",
                    display_name: "Asthma",
                    description: null,
                },
            ],
        }),
        { status: 200 },
    ),
) {
    vi.stubGlobal(
        "fetch",
        vi.fn(() => Promise.resolve(reply)),
    );
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    await act(async () => {
        root.render(
            <TranslationFields
                url={url}
                locales={locales}
                abilities={abilities}
                locked={locked}
            />,
        );
    });
    await act(async () => {});

    return { container, root };
}

afterEach(() => {
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
    router.put.mockReset();
});

describe("Medical condition translation fields", () => {
    it("shows the access-denied note and loads nothing without view access", async () => {
        const { container } = await mount({
            view: false,
            create: true,
            update: true,
        });

        expect(container.textContent).toContain(
            "You do not have access to translations.",
        );
        expect(fetch).not.toHaveBeenCalled();
    });

    it("lists every language, sets right-to-left on Dari and saves one language", async () => {
        const { container } = await mount();
        const inputs = [...container.querySelectorAll("input")];

        expect(inputs).toHaveLength(2);
        expect(inputs[0].value).toBe("Asthma");
        expect(inputs[1].getAttribute("dir")).toBe("rtl");
        expect(inputs[1].getAttribute("lang")).toBe("fa-AF");
        expect(container.textContent).toContain(
            "English is used when a translation is missing.",
        );

        const save = () =>
            [...container.querySelectorAll("button")].filter(
                (button) => button.textContent === "Save translation",
            );
        expect(save().every((button) => button.disabled)).toBe(true);

        const setter = Object.getOwnPropertyDescriptor(
            HTMLInputElement.prototype,
            "value",
        )!.set!;
        await act(async () => {
            setter.call(inputs[1], "دمه");
            inputs[1].dispatchEvent(new Event("input", { bubbles: true }));
        });
        await act(async () => save()[1].click());

        expect(router.put).toHaveBeenCalledWith(
            `${url}/fa-AF`,
            { display_name: "دمه", description: "" },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it("disables editing while the condition is active and shows the reason", async () => {
        const { container } = await mount(all, true);

        expect(container.textContent).toContain(
            "Deactivate this condition before changing its translations.",
        );
        expect(
            [...container.querySelectorAll("input")].every(
                (input) => input.disabled,
            ),
        ).toBe(true);
        expect(container.textContent).not.toContain("Save translation");
    });

    it("hides save for languages the user may not create", async () => {
        const { container } = await mount({
            view: true,
            create: false,
            update: true,
        });
        const text = [...container.querySelectorAll("button")].map(
            (button) => button.textContent,
        );

        expect(
            text.filter((label) => label === "Save translation"),
        ).toHaveLength(1);
    });

    it("shows an error with a retry when loading fails", async () => {
        const { container } = await mount(
            all,
            false,
            new Response("{}", { status: 500 }),
        );

        expect(container.textContent).toContain(
            "Translations could not be loaded.",
        );
        expect(container.textContent).toContain("Try again");
    });
});
