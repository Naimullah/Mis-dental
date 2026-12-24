// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
import FinancialAccounts from "@/pages/clinic/financial-accounts/index";
import type { Account } from "@/pages/clinic/financial-accounts/index";

const router = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }));
const form = vi.hoisted(() => ({
    data: {
        scope: "branch",
        code: "",
        account_name: "",
        account_type: "cash",
        currency_code: "AFN",
        account_identifier: "",
        is_default: false,
        allow_negative: false,
        is_active: true,
    },
    errors: {} as Record<string, string>,
    processing: false,
    setData: vi.fn(),
    clearErrors: vi.fn(),
    transform: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
}));

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router,
    useForm: () => form,
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        t: (message: string, values?: Record<string, string | number>) =>
            Object.entries(values ?? {}).reduce(
                (text, [key, value]) => text.replace(`:${key}`, String(value)),
                message,
            ),
        direction: "rtl",
    }),
}));

const base = "/clinics/1/branches/5/financial-accounts";
const row = (over: Partial<Account>): Account => ({
    id: 1,
    branch_id: 5,
    code: "CASH-1",
    account_name: "Front desk cash",
    account_type: "cash",
    currency_code: "AFN",
    is_default: true,
    allow_negative: false,
    is_active: true,
    deleted_at: null,
    ...over,
});
const accounts: Account[] = [
    row({}),
    row({
        id: 2,
        branch_id: null,
        code: "BANK-USD",
        account_name: "حساب بانک",
        account_type: "bank",
        currency_code: "USD",
        is_default: false,
        is_active: false,
    }),
    row({
        id: 3,
        code: "OLD-1",
        account_name: "Old box",
        is_default: false,
        is_active: false,
        deleted_at: "2026-01-01T00:00:00Z",
    }),
];
const all = { create: true, update: true, archive: true, restore: true, reveal: true };
const roots: (() => void)[] = [];

function mount(props: Partial<React.ComponentProps<typeof FinancialAccounts>> = {}) {
    const container = document.createElement("div");
    document.body.append(container);
    const root = createRoot(container);
    roots.push(() => act(() => root.unmount()));
    act(() =>
        root.render(
            <FinancialAccounts
                branch={{ id: 5, name: "Main branch" }}
                accounts={
                    { data: accounts, current_page: 1, last_page: 2, per_page: 25 } as never
                }
                filters={{}}
                accountTypes={["cash", "bank", "mobile_wallet", "card_settlement", "other"]}
                currencies={["AFN", "USD"]}
                canOpen
                base={base}
                abilities={all}
                {...props}
            />,
        ),
    );

    return container;
}

const buttons = (container: HTMLElement, text: string) =>
    [...container.querySelectorAll("button")].filter((b) => b.textContent === text);
const click = (element: Element) =>
    act(() => {
        element.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    });
const submit = (element: Element) =>
    act(() => {
        element.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
    });

afterEach(() => {
    roots.splice(0).forEach((unmount) => unmount());
    document.body.innerHTML = "";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
    form.errors = {};
});

describe("financial accounts page", () => {
    it("lists accounts right to left with owner, status and row actions", () => {
        const container = mount();
        expect(container.querySelector("main")?.getAttribute("dir")).toBe("rtl");
        const rows = [...container.querySelectorAll("tbody tr")].map((r) => r.textContent ?? "");
        expect(rows).toHaveLength(3);
        expect(rows[0]).toContain("This branch");
        expect(rows[0]).toContain("Default account");
        expect(rows[1]).toContain("Whole legal entity");
        expect(rows[1]).toContain("Inactive");
        expect(rows[2]).toContain("Archived");
        // Only an inactive account can be archived; only an archived one restored or left unrevealed.
        expect(buttons(container, "Archive")).toHaveLength(1);
        expect(buttons(container, "Restore")).toHaveLength(1);
        expect(buttons(container, "Edit")).toHaveLength(2);
        expect(buttons(container, "Reveal")).toHaveLength(2);
    });

    it("shows nothing the user may not do, and explains when no account can be opened", () => {
        const container = mount({
            abilities: {
                create: false,
                update: false,
                archive: false,
                restore: false,
                reveal: false,
            },
            canOpen: false,
        });
        for (const label of ["Add account", "Edit", "Archive", "Restore", "Reveal"]) {
            expect(buttons(container, label)).toHaveLength(0);
        }
        expect(container.textContent).not.toContain("Account identifier");
        expect(container.textContent).not.toContain("registered legal entity");

        const blocked = mount({ canOpen: false });
        expect(buttons(blocked, "Add account")).toHaveLength(0);
        expect(blocked.textContent).toContain(
            "This branch has no registered legal entity for new accounts.",
        );
    });

    it("shows the empty state", () => {
        const container = mount({
            accounts: { data: [], current_page: 1, last_page: 1, per_page: 25 } as never,
        });
        expect(container.textContent).toContain("No financial accounts found.");
    });

    it("creates an account with the chosen owner and shows server errors", () => {
        form.errors = { code: "This account code is already used in this clinic." };
        const container = mount();
        click(buttons(container, "Add account")[0]);
        expect(form.setData).toHaveBeenCalledWith(
            expect.objectContaining({ scope: "branch", account_identifier: "", code: "" }),
        );
        expect(container.querySelector("form")!.querySelector('select[name="scope"]')).not.toBeNull();
        expect(container.textContent).toContain("already used in this clinic");
        submit(container.querySelector("form")!);
        expect(form.post).toHaveBeenCalledWith(base, expect.anything());
    });

    it("edits without sending the fixed fields and never fills in the identifier", () => {
        const container = mount();
        click(buttons(container, "Edit")[1]);
        expect(form.setData).toHaveBeenCalledWith(
            expect.objectContaining({ scope: "entity", account_identifier: "" }),
        );
        expect(container.querySelector("form")!.querySelector('select[name="scope"]')).toBeNull();
        expect(container.querySelector("form")!.querySelector<HTMLSelectElement>('select[name="account_type"]')?.disabled)
            .toBe(true);
        expect(container.textContent).toContain("Leave empty to keep the current identifier.");

        submit(container.querySelector("form")!);
        expect(form.put).toHaveBeenCalledWith(`${base}/2`, expect.anything());
        const transform = form.transform.mock.calls[0][0] as (d: typeof form.data) => object;
        expect(Object.keys(transform(form.data)).sort()).toEqual([
            "account_identifier",
            "account_name",
            "allow_negative",
            "is_active",
            "is_default",
        ]);
    });

    it("reveals only on a click, with a signed POST, and reports a refusal", async () => {
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce({
                ok: true,
                status: 200,
                json: async () => ({ masked: "•••• 4321" }),
            })
            .mockResolvedValueOnce({ ok: false, status: 403, json: async () => ({}) });
        vi.stubGlobal("fetch", fetcher);
        document.cookie = "XSRF-TOKEN=abc%3D";
        const container = mount();
        expect(fetcher).not.toHaveBeenCalled();

        await act(async () => {
            buttons(container, "Reveal")[0].click();
        });
        expect(fetcher.mock.calls[0][0]).toBe(`${base}/1/reveal`);
        expect(fetcher.mock.calls[0][1].method).toBe("POST");
        expect(fetcher.mock.calls[0][1].headers["X-XSRF-TOKEN"]).toBe("abc=");
        expect(container.textContent).toContain("•••• 4321");

        await act(async () => {
            buttons(container, "Reveal")[0].click();
        });
        expect(container.textContent).toContain("You do not have access to this information.");
    });

    it("confirms before archiving, restores, and shows the refusal", () => {
        const confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
        vi.stubGlobal("confirm", confirm);
        const container = mount();
        click(buttons(container, "Archive")[0]);
        expect(router.patch).not.toHaveBeenCalled();
        click(buttons(container, "Archive")[0]);
        expect(router.patch.mock.calls[0][0]).toBe(`${base}/2/archive`);

        act(() => router.patch.mock.calls[0][2].onError({ account: "This account may still be in use." }));
        expect(container.textContent).toContain("This account may still be in use.");
        click(buttons(container, "Restore")[0]);
        expect(router.patch.mock.calls[1][0]).toBe(`${base}/3/restore`);
    });

    it("sends search, filters, sorting and paging to the server", () => {
        const container = mount({ filters: { q: "cash", account_type: "cash", per_page: 10 } });
        const search = [...container.querySelectorAll("form")].at(-1)!;
        submit(search);
        expect(router.get).toHaveBeenCalledWith(
            base,
            expect.objectContaining({
                q: "cash",
                account_type: "cash",
                status: "all",
                scope: "all",
                sort: "code",
                dir: "asc",
            }),
            expect.anything(),
        );
        expect(router.get.mock.calls[0][1]).not.toHaveProperty("currency_code");

        click(buttons(container, "Next")[0]);
        expect(router.get.mock.calls[1][1]).toMatchObject({ q: "cash", page: 2 });
        act(() => router.get.mock.calls[1][2].onStart());
        expect(container.textContent).toContain("Loading...");
    });

    it("has Dari and Pashto text for every label and server message of this screen", () => {
        const sources = [
            "resources/js/pages/clinic/financial-accounts/index.tsx",
            "app/Services/Finance/FinancialAccountService.php",
            "app/Http/Requests/Finance/FinancialAccountRequest.php",
        ].map((path) => readFileSync(path, "utf8"));
        const keys = new Set<string>(["Cash", "Bank", "Mobile wallet", "Card settlement", "Other"]);
        for (const source of sources) {
            for (const match of source.matchAll(/(?<![\w.])(?:t|__)\(\s*(["'])((?:(?!\1).)+)\1/g)) {
                keys.add(match[2]);
            }
        }
        expect(keys.size).toBeGreaterThan(40);
        for (const language of ["fa-AF", "ps-AF"]) {
            const strings = JSON.parse(readFileSync(`lang/${language}.json`, "utf8")) as Record<
                string,
                string
            >;
            expect([...keys].filter((key) => !strings[key]), language).toEqual([]);
        }
    });
});
