// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { expect, it, vi } from "vitest";
import Edit from "@/pages/clinic/rooms/edit";

const visit = vi.hoisted(() => vi.fn());
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: { visit },
    useForm: (data: unknown) => ({ data }),
}));

it.each([
    ["en", "ltr", "Translations"],
    ["fa-AF", "rtl", "ترجمه‌ها"],
    ["ps-AF", "rtl", "ژباړې"],
])("renders the %s editor and enforces read-only controls", (language, direction, title) => {
    const container = document.createElement("div");
    const root = createRoot(container);
    const props = {
        language,
        base: "/rooms/1",
        displayName: "Room",
        canEdit: false,
        room: { code: "A", name: "Room", room_type: "OTHER", is_active: true },
        roomLocales: ["en"],
        roomTranslations: [{ locale_code: "en", display_name: "Room", deleted_at: null }],
    };
    act(() => root.render(<Edit {...props} abilities={["view"]} />));
    expect(container.querySelector("main")?.dir).toBe(direction);
    expect(container.querySelector("h2")?.textContent).toBe(title);
    expect(container.querySelector("button")).toBeNull();
    act(() => root.render(<Edit {...props} abilities={["view", "archive"]} />));
    act(() => container.querySelector("button")?.click());
    expect(visit).toHaveBeenCalledWith(
        "/rooms/1/translations/archive",
        expect.objectContaining({
            method: "patch",
            data: { locale_code: "en" },
        }),
    );
    act(() => root.unmount());
});
