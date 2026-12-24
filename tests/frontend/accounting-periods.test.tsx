// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import AccountingPeriods from "@/pages/clinic/accounting-periods/index";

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

const roots: (() => void)[] = [];

function mount() {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = AccountingPeriods as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                filters={{ q: "", status: "all", sort: "starts_on", dir: "desc" }}
                periods={{ data: [], current_page: 1, last_page: 1, from: null, to: null, total: 0, per_page: 25, prev_page_url: null, next_page_url: null }}
                legalEntities={[{ id: 1, legal_name: "Clinic Ltd" }]}
                abilities={{ view: true, create: true, update: true }}
            />,
        ),
    );
    return div;
}

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    lang.messages = {};
    lang.direction = "ltr";
});

describe("accounting periods page", () => {
    it.each(["fa-AF", "ps-AF"])("renders %s right to left with translated labels", (locale) => {
        lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8"));
        lang.direction = "rtl";
        const div = mount();
        expect(div.querySelector(".module-index")?.getAttribute("dir")).toBe("rtl");
        expect(div.textContent).toContain(lang.messages["Accounting periods"]);
        expect(div.textContent).toContain(lang.messages["No accounting periods found."]);
        const source = readFileSync("resources/js/pages/clinic/accounting-periods/index.tsx", "utf8");
        const keys = [...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g)].map((match) => match[2]);
        for (const key of [...keys, "Legal entity", "Starts on", "Ends on", "Status", "Search", "Add accounting period"])
            expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
    });
});
