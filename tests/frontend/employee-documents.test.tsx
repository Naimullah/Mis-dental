// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import EmployeeDocuments from "@/pages/platform/tenants/clinics/employees/documents";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
    post: vi.fn(),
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
        reset: vi.fn(),
        post: inertia.post,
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

const url = "/platform/tenants/clinics/50/employees/1/documents";
const row = (over = {}) => ({
    id: 7,
    document_type: "contract",
    mime_type: "application/pdf",
    uploaded_by: "Owner",
    created_at: "2030-01-02T03:04:05+00:00",
    archived: false,
    ...over,
});
const roots: (() => void)[] = [];

function mount(over: Record<string, unknown> = {}) {
    const div = document.createElement("div");
    document.body.append(div);
    const root = createRoot(div);
    roots.push(() => act(() => root.unmount()));
    const Page = EmployeeDocuments as unknown as (
        props: Record<string, unknown>,
    ) => React.ReactElement;
    act(() =>
        root.render(
            <Page
                clinic={{ id: 50, name: "Clinic" }}
                employee={{
                    id: 1,
                    employee_no: "E-1",
                    first_name: "Zahra",
                    last_name: "Ahmadi",
                }}
                employeesUrl="/platform/tenants/clinics/50/employees"
                documentsUrl={url}
                filters={{ type: "", state: "active", direction: "desc" }}
                documents={{
                    data: [row()],
                    current_page: 1,
                    last_page: 2,
                    prev_page_url: null,
                    next_page_url: `${url}?page=2`,
                }}
                types={[
                    { value: "contract", label: "Employment contract" },
                    { value: "other", label: "Other" },
                ]}
                maxKilobytes={2048}
                canManage={true}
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

describe("employee documents page", () => {
    it.each(["fa-AF", "ps-AF"])(
        "renders %s right to left with every label translated",
        (locale) => {
            lang.messages = JSON.parse(
                readFileSync(`lang/${locale}.json`, "utf8"),
            );
            lang.direction = "rtl";
            const div = mount();
            expect(div.querySelector("section")?.getAttribute("dir")).toBe(
                "rtl",
            );
            expect(div.textContent).toContain(
                lang.messages["Employee documents"],
            );
            expect(buttons(lang.messages["Upload document"])).toHaveLength(1);

            const source = readFileSync(
                "resources/js/pages/platform/tenants/clinics/employees/documents.tsx",
                "utf8",
            );
            const keys = [
                ...source.matchAll(/\bt\(\s*(["'])((?:\\.|(?!\1).)*)\1/g),
            ].map((m) => m[2]);
            expect(keys.length).toBeGreaterThan(20);
            for (const key of keys)
                expect(lang.messages[key], `${locale}: ${key}`).toBeTruthy();
        },
    );

    it("uploads, retypes, downloads and archives only after confirmation", () => {
        const div = mount();
        act(() => {
            div.querySelector("form")!.dispatchEvent(
                new Event("submit", { bubbles: true, cancelable: true }),
            );
        });
        expect(inertia.post).toHaveBeenCalledWith(
            url,
            expect.objectContaining({ forceFormData: true }),
        );
        expect(div.textContent).toContain("PDF, JPG or PNG, up to 2 MB.");
        expect(div.querySelector(`a[href="${url}/7/download"]`)).toBeTruthy();
        expect(div.querySelector(`a[href="${url}?page=2"]`)).toBeTruthy();

        const select = div.querySelector<HTMLSelectElement>(
            'select[aria-label="Document type"]',
        )!;
        act(() => {
            select.value = "other";
            select.dispatchEvent(new Event("change", { bubbles: true }));
        });
        expect(inertia.router.patch).toHaveBeenCalledWith(
            `${url}/7`,
            { document_type: "other" },
            expect.anything(),
        );

        vi.stubGlobal("confirm", () => false);
        click(buttons("Archive")[0]);
        expect(inertia.router.delete).not.toHaveBeenCalled();
        vi.stubGlobal("confirm", () => true);
        click(buttons("Archive")[0]);
        expect(inertia.router.delete).toHaveBeenCalledWith(
            `${url}/7`,
            expect.anything(),
        );
    });

    it("offers only restore on an archived document and shows refusals", () => {
        const div = mount({
            documents: {
                data: [row({ archived: true })],
                current_page: 1,
                last_page: 1,
                prev_page_url: null,
                next_page_url: null,
            },
        });
        expect(div.querySelector(`a[href$="/download"]`)).toBeNull();
        click(buttons("Restore")[0]);
        const [target, , options] = inertia.router.post.mock.calls[0];
        expect(target).toBe(`${url}/7/restore`);
        act(() => options.onStart());
        expect(buttons("Restore")[0].disabled).toBe(true);
        act(() =>
            options.onError({ status: "A closed clinic cannot be changed." }),
        );
        act(() => options.onFinish());
        expect(div.textContent).toContain("A closed clinic cannot be changed.");
    });

    it("gives a viewer the list and download only, and shows empty, loading and upload errors", () => {
        let div = mount({ canManage: false });
        expect(div.querySelector("form")).toBeNull();
        expect(buttons("Archive")).toHaveLength(0);
        expect(div.querySelector("[role=note]")?.textContent).toContain(
            "cannot change them",
        );
        expect(div.querySelector(`a[href="${url}/7/download"]`)).toBeTruthy();

        const filter = div.querySelector("select")!;
        act(() => {
            filter.value = "other";
            filter.dispatchEvent(new Event("change", { bubbles: true }));
        });
        const [, query, options] = inertia.router.get.mock.calls[0];
        expect(query.type).toBe("other");
        act(() => options.onStart());
        expect(div.querySelector("[role=status]")?.textContent).toBe(
            "Loading…",
        );

        document.body.innerHTML = "";
        inertia.form.errors = { file: "The file is too large." };
        inertia.form.processing = true;
        div = mount({
            documents: {
                data: [],
                current_page: 1,
                last_page: 1,
                prev_page_url: null,
                next_page_url: null,
            },
        });
        expect(div.textContent).toContain("No documents found.");
        expect(div.textContent).toContain("The file is too large.");
        expect(buttons("Uploading…")[0].disabled).toBe(true);
    });
});
