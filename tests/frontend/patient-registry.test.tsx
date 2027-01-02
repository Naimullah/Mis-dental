// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { expect, it, vi } from "vitest";
import PatientRegistry, { Verification } from "@/components/patients/patient-registry";
import History from "@/components/patients/medical-history";
import PatientAllergies from "@/components/patients/patient-allergies";

const router = vi.hoisted(() => ({ post: vi.fn(), patch: vi.fn() }));
const lang = vi.hoisted(() => ({ messages: {} as Record<string, string> }));
vi.mock("@inertiajs/react", () => ({
    router,
    Link: "a",
    useForm: (data: unknown) => ({ data, errors: {} }),
}));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        t: (key: string) => lang.messages[key] ?? key,
        direction: Object.keys(lang.messages).length ? "rtl" : "ltr",
    }),
}));

it.each(["en", "fa-AF", "ps-AF"])(
    "renders %s changes, protects sensitive inputs and supports restricted views",
    async (locale) => {
        lang.messages =
            locale === "en" ? {} : JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
        const t = (key: string) => (locale === "en" ? key : lang.messages[key]);
        const div = document.createElement("div");
        div.dir = locale === "en" ? "ltr" : "rtl";
        document.body.appendChild(div);
        const root = createRoot(div);
        const path = "/patients/2";
        const registry = {
            can: { review: true, documents: true, document: true, updateDocument: true, addresses: true, address: true },
            types: [{ id: 1, country_code: "AF", name: "Test" }],
            documents: [
                {
                    id: 3,
                    issuing_country_code: "AF",
                    name: "Test",
                    masked: "••••4321",
                    issued_on: "2026-01-01",
                    expires_on: null,
                    verified_at: null,
                    is_primary: false,
                },
            ],
            reviews: [
                {
                    id: 7,
                    other_id: 1,
                    patient_no: "PT-000001",
                    result: null,
                    reviewed_at: null,
                },
            ],
        };
        await act(async () =>
            root.render(
                <>
                    <PatientRegistry registry={registry} mutable base="/patients" path={path} />
                    <Verification url={path + "/contact-methods/1"} verified={false} canVerify />
                    <History
                        path={path}
                        mutable={false}
                        history={{
                            canCreate: false,
                            canUpdate: false,
                            options: [{ id: 1, name: "Example", active: true }],
                            rows: [
                                {
                                    id: 1,
                                    condition_id: 1,
                                    status: "active",
                                    onset_on: "2025-01-01",
                                    resolved_on: null,
                                    notes: null,
                                    history: [
                                        {
                                            from_status: "resolved",
                                            to_status: "active",
                                            previous_resolved_on: "2025-01-05",
                                            resolved_on: null,
                                            occurred_at: "2025-01-09",
                                            notes_changed: false,
                                        },
                                    ],
                                },
                            ],
                        }}
                    />
                    <PatientAllergies
                        path={path}
                        canCreate={false}
                        canUpdate={false}
                        filters={{}}
                        allergies={{
                            data: [
                                {
                                    id: 1,
                                    substance_name: "Example",
                                    reaction: "Example",
                                    severity: "mild",
                                    status: "active",
                                    reviewed_at: "2026-01-02",
                                    needs_review: true,
                                },
                            ],
                            prev_page_url: null,
                            next_page_url: null,
                        }}
                    />
                </>,
            ),
        );
        for (const label of [
            "Details need review",
            "Condition history",
            "Duplicate reviews",
            "Verification code",
            "Address history",
            "Identity documents",
        ]) {
            expect(div.textContent).toContain(t(label));
        }
        const reviews = div.querySelector<HTMLElement>('[aria-labelledby="patient-reviews-title"]')!;
        expect(reviews.dir).toBe(div.dir);
        expect(reviews.querySelector("form")).toBeNull();
        for (const key of ["Pending first", "Search by patient number", "All results", "Inconclusive"]) {
            expect(reviews.textContent).toContain(t(key));
        }
        const documents = div.querySelector<HTMLElement>('[aria-labelledby="patient-documents-title"]')!;
        expect(documents.dir).toBe(div.dir);
        for (const key of ["Search by document type or country code", "Primary first", "All statuses", "Newest first", "Oldest first"]) {
            expect(documents.textContent).toContain(t(key));
        }
        expect(documents.querySelector('input[name=document_number]')?.getAttribute("dir")).toBe("ltr");
        expect(div.textContent).toContain("2025-01-05");
        expect(div.textContent).toContain("••••4321");
        expect(div.querySelector("input[name=document_number]")?.getAttribute("type")).toBe(
            "password",
        );
        const code = div.querySelector<HTMLInputElement>("input[name=verification_code]")!;
        code.value = "123456";
        await act(async () => code.form!.requestSubmit());
        expect(router.post).toHaveBeenCalledWith(
            path + "/contact-methods/1/verify",
            { verification_code: "123456" },
            expect.anything(),
        );
        expect(code.value).toBe("");
        await act(async () =>
            root.render(
                <PatientRegistry
                    registry={{ ...registry, can: {} }}
                    mutable={false}
                    base="/patients"
                    path={path}
                />,
            ),
        );
        expect(div.querySelector("form")).toBeNull();
        expect(div.textContent).not.toContain("4321");
        await act(async () => root.unmount());
        div.remove();
    },
);

it("pages, filters and sorts masked records locally without searching numbers", async () => {
    lang.messages = {};
    const div = document.createElement("div");
    document.body.appendChild(div);
    const root = createRoot(div);
    const documents = Array.from({ length: 6 }, (_, id) => ({
        id,
        name: id === 5 ? "Passport" : "License",
        issuing_country_code: id === 5 ? "AF" : "DE",
        issued_on: "2025-01-0" + (id + 1),
        masked: "••••123" + id,
        verified_at: id === 0 ? "2025-01-01" : null,
        expires_on: null,
        is_primary: id === 0,
    }));
    const render = (can: Record<string, boolean>) =>
        root.render(
            <PatientRegistry
                registry={{ can, documents }}
                mutable
                path="/patients/3"
                base="/patients"
            />,
        );
    await act(async () => render({ documents: true }));
    expect(div.querySelector("form")).toBeNull();
    expect(div.querySelectorAll("article")).toHaveLength(5);
    await act(async () => div.querySelectorAll<HTMLButtonElement>("nav button")[1].click());
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(div.textContent).toContain("Passport");
    const search = div.querySelector<HTMLInputElement>("input[type=search]")!;
    async function find(value: string) {
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value")!.set!.call(search, value);
            search.dispatchEvent(new Event("input", { bubbles: true }));
        });
    }
    await find("1235");
    expect(div.textContent).toContain("No documents found.");
    await find("pass");
    expect(div.querySelectorAll("article")).toHaveLength(1);
    await find("af");
    expect(div.textContent).toContain("Passport");
    await find("");
    const [status, order] = div.querySelectorAll("select");
    async function choose(select: HTMLSelectElement, value: string) {
        await act(async () => {
            select.value = value;
            select.dispatchEvent(new Event("change", { bubbles: true }));
        });
    }
    await choose(order, "newest");
    expect(div.querySelector("article")?.textContent).toContain("Passport");
    await choose(status, "verified");
    expect(div.querySelectorAll("article")).toHaveLength(1);
    expect(div.textContent).toContain("••••1230");
    await choose(status, "unverified");
    await act(async () => render({ documents: true, updateDocument: true }));
    expect(div.querySelector("input[name=issued_on]")).toBeNull();
    const number = div.querySelector<HTMLInputElement>("input[name=document_number]")!;
    number.value = "TEST0001";
    await act(async () => number.form!.requestSubmit());
    expect(number.value).toBe("");
    expect(router.patch).toHaveBeenCalledWith(
        "/patients/3/identity-documents/5/verify",
        { document_number: "TEST0001" },
        expect.anything(),
    );
    expect(div.textContent).toContain("Loading…");
    const callbacks = router.patch.mock.calls.at(-1)![2];
    await act(async () => {
        callbacks.onError({ document_number: "Check document" });
        callbacks.onFinish();
    });
    expect(div.querySelector('[role="alert"]')?.textContent).toBe("Check document");
    await act(async () => root.unmount());
    div.remove();
});
