// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import LaboratoryCaseHistory from "@/pages/clinic/laboratory-cases/history";

const inertia = vi.hoisted(() => ({ router: { get: vi.fn() } }));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children, href }: { children: unknown; href: string }) => <a href={href}>{children as never}</a>,
    router: inertia.router,
}));
const lang = vi.hoisted(() => ({
    messages: {} as Record<string, string>,
    direction: "ltr",
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        direction: lang.direction,
        t: (key: string) => lang.messages[key] ?? key,
    }),
}));

const event = { id: 2, previous_status: "ordered", new_status: "cancelled", actor: "Demo User", occurred_at: "2030-01-02 00:30", note: "Patient moved" };
const all = { status: "all", actor: "", from: "", to: "", dir: "desc" };
const page = (data: unknown[], over = {}) => ({ data, current_page: 1, last_page: 1, ...over });
let container: HTMLDivElement;
let root: ReturnType<typeof createRoot>;

function show(over: Record<string, unknown> = {}) {
    const props = {
        branch: { id: 1, name: "Main", time_zone: "Asia/Kabul" },
        case: { id: 3, case_no: "LC-1" },
        casesUrl: "/cases",
        base: "/cases/3/history",
        filters: all,
        events: page([event]),
        actors: [{ id: 5, name: "Demo User" }],
        ...over,
    };
    act(() => root.render(<LaboratoryCaseHistory {...(props as never as Parameters<typeof LaboratoryCaseHistory>[0])} />));
}
const button = (label: string) => [...container.querySelectorAll("button")].find((entry) => entry.textContent === label);

beforeEach(() => {
    container = document.createElement("div");
    document.body.append(container);
    root = createRoot(container);
});
afterEach(() => {
    act(() => root.unmount());
    container.remove();
    lang.messages = {};
    lang.direction = "ltr";
    vi.clearAllMocks();
});

describe("laboratory case history", () => {
    it("shows each change with no way to edit it", () => {
        show();
        expect(container.querySelector("ol")!.textContent).toContain("Ordered → Cancelled");
        expect(container.textContent).toContain("Patient moved");
        expect(container.querySelector("textarea")).toBeNull();
        expect([...container.querySelectorAll("button")].map((entry) => entry.textContent)).toEqual(["Newest first"]);
    });

    it("sorts and pages through the server", () => {
        show({ events: page([event], { last_page: 2 }) });
        act(() => button("Newest first")!.click());
        expect(inertia.router.get).toHaveBeenLastCalledWith("/cases/3/history", { ...all, dir: "asc" }, expect.anything());
        act(() => button("Next")!.click());
        expect(inertia.router.get).toHaveBeenLastCalledWith("/cases/3/history", { ...all, page: 2 }, expect.anything());
    });

    it("tells an empty history from a filtered one", () => {
        show({ events: page([]) });
        expect(container.textContent).toContain("No history recorded for this case yet.");
        show({ events: page([]), filters: { ...all, status: "sent" } });
        expect(container.textContent).toContain("No matching events.");
        expect(button("Clear filters")).toBeDefined();
    });

    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        show();
        expect(container.querySelector("[dir=rtl]")).not.toBeNull();
        for (const label of ["Case history", "Cancelled", "Newest first", "Everyone", "From date", "To date"]) {
            expect(lang.messages[label], `${locale} ${label}`).toBeTruthy();
            expect(container.textContent).toContain(lang.messages[label]);
        }
    });
});
