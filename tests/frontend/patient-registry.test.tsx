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
    useTrans: () => ({ t: (key: string) => lang.messages[key] ?? key }),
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
            can: { review: true, documents: true, document: true, addresses: true, address: true },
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
                    notes: null,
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
