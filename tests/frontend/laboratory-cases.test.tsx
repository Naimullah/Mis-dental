// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

import LaboratoryCases, { caseActions } from "@/pages/clinic/laboratory-cases/index";

const inertia = vi.hoisted(() => ({
    router: { get: vi.fn(), patch: vi.fn() },
}));
vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: inertia.router,
    useForm: (data: Record<string, unknown>) => ({
        data,
        errors: {},
        processing: false,
        setData: vi.fn(),
        transform: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
        patch: vi.fn(),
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

const row = (over = {}) => ({
    id: 3,
    case_no: "LC-1",
    patient_id: 1,
    patient_no: "PT-000001",
    patient_name: "Demo Patient",
    patient_closed: false,
    dentist_id: 2,
    laboratory_id: 7,
    plan_item_id: null,
    work_type: "Zirconia crown",
    material_specification: "Zirconia",
    shade_code: "A2",
    authored_locale_code: "en",
    status: "ordered",
    sent_at: null,
    received_at: null,
    expected_back_at: null,
    remake_of: null,
    ...over,
});
const all = { create: true, update: true, notes: true, planItems: true };

let root: ReturnType<typeof createRoot> | undefined;
const render = (rows = [row()], abilities = all, status = "all", teeth: { id: number; code: string; name: string; dentition: string }[] = []) => {
    const host = document.body.appendChild(document.createElement("div"));
    root = createRoot(host);
    act(() =>
        root!.render(
            <LaboratoryCases
                branch={{ id: 9, name: "Main", time_zone: "Asia/Kabul" }}
                base="/clinics/5/branches/9/laboratory-cases"
                filters={{ q: "", status, laboratory: "", dentist: "", sort: "created_at", dir: "desc" }}
                cases={{ data: rows, current_page: 1, last_page: 1 } as never}
                dentists={[{ id: 2, name: "Demo Dentist", selectable: true }]}
                laboratories={[{ id: 7, name: "Smile Lab", selectable: true }]}
                locales={[{ code: "en", name: "English" }]}
                teeth={teeth}
                abilities={abilities}
            />,
        ),
    );
    return host;
};
const buttons = (host: ParentNode) => [...host.querySelectorAll("button")];
const click = (host: ParentNode, label: string) =>
    act(() => buttons(host).find((b) => b.textContent === label)!.click());

beforeEach(() => {
    vi.stubGlobal("fetch", vi.fn(() => new Promise(() => {})));
});
afterEach(() => {
    act(() => root?.unmount());
    document.body.innerHTML = "";
    lang.messages = {};
    lang.direction = "ltr";
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

describe("laboratory cases", () => {
    it("offers one named button per allowed action in each state", () => {
        expect(caseActions("ordered", false)).toEqual(["edit", "send", "cancel"]);
        expect(caseActions("sent", false)).toEqual(["edit", "receive", "cancel"]);
        expect(caseActions("received", false)).toEqual(["edit", "fit", "remake", "cancel"]);
        expect(caseActions("fitted", false)).toEqual(["remake"]);
        expect(caseActions("cancelled", false)).toEqual([]);
        expect(caseActions("received", true)).toEqual(["cancel"]);
        expect(caseActions("sent", true)).toEqual(["receive", "cancel"]);
    });

    it("sends only after confirming", () => {
        const host = render();
        vi.stubGlobal("confirm", vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true));
        click(host, "Send to laboratory");
        expect(inertia.router.patch).not.toHaveBeenCalled();
        click(host, "Send to laboratory");
        expect(inertia.router.patch).toHaveBeenCalledWith("/clinics/5/branches/9/laboratory-cases/3/send", {}, expect.anything());
    });

    it("asks for a history note only from someone who may write one", () => {
        const confirm = vi.fn().mockReturnValue(false);
        vi.stubGlobal("confirm", confirm);
        const writer = render();
        click(writer, "Cancel case");
        expect(document.body.querySelector('[role="dialog"] textarea[name="note"]')).not.toBeNull();
        expect(confirm).not.toHaveBeenCalled();
        act(() => root!.unmount());
        document.body.innerHTML = "";
        click(render([row()], { ...all, notes: false }), "Cancel case");
        expect(confirm).toHaveBeenCalled();
        expect(document.body.querySelector('[role="dialog"]')).toBeNull();
    });

    it("hides actions a user may not take, and remake without create", () => {
        const readOnly = render([row()], { create: false, update: false, notes: false, planItems: false });
        expect(buttons(readOnly).map((b) => b.textContent)).not.toContain("Send to laboratory");
        expect(buttons(readOnly).map((b) => b.textContent)).not.toContain("Create case");
        act(() => root!.unmount());
        const noCreate = render([row({ status: "fitted" })], { ...all, create: false });
        expect(buttons(noCreate).map((b) => b.textContent)).not.toContain("Request remake");
    });

    it("leaves only the expected date and notes editable once sent", () => {
        const host = render([row({ status: "sent", notes: "Private" })]);
        click(host, "Edit");
        const dialog = document.body.querySelector('[role="dialog"]')!;
        expect([...dialog.querySelectorAll("input, textarea, select")].map((field) => field.getAttribute("name"))).toEqual(["expected_back_at", "notes"]);
        expect(fetch).not.toHaveBeenCalled();
    });

    it("loads choices for a new case and hides notes without their permission", () => {
        const host = render([], { ...all, notes: false });
        expect(host.textContent).toContain("No laboratory cases yet.");
        click(host, "Create case");
        const dialog = document.body.querySelector('[role="dialog"]')!;
        expect(dialog.textContent).toContain("Loading…");
        expect(dialog.querySelector('[name="notes"]')).toBeNull();
        expect(dialog.querySelector('[name="case_no"]')).not.toBeNull();
        expect(fetch).toHaveBeenCalledWith("/clinics/5/branches/9/laboratory-cases/options?q=", expect.anything());
    });

    it("shows a case's teeth and ticks only what the permissions allow, inside the case form", () => {
        const teeth = [
            { id: 1, code: "11", name: "Upper central incisor", dentition: "permanent" },
            { id: 2, code: "21", name: "Upper central incisor", dentition: "permanent" },
            { id: 3, code: "51", name: "Primary incisor", dentition: "primary" },
        ];
        for (const [status, extra, disabled] of [
            ["ordered", { addTeeth: true, removeTeeth: true }, [false, false, false]],
            ["ordered", { addTeeth: true, removeTeeth: false }, [true, false, false]],
            ["ordered", { addTeeth: false, removeTeeth: true }, [false, true, true]],
            ["sent", { addTeeth: true, removeTeeth: true }, [true, true, true]],
        ] as const) {
            const host = render([row({ status, tooth_ids: [1] })], { ...all, teeth: true, ...extra } as typeof all, "all", teeth);
            expect(host.textContent).toContain("Teeth: 11");
            click(host, "Edit");
            const boxes = [...document.body.querySelectorAll<HTMLInputElement>('[name="tooth_ids"]')];
            expect(boxes.map((box) => box.checked)).toEqual([true, false, false]);
            expect(boxes.map((box) => box.disabled)).toEqual(disabled);
            act(() => root!.unmount());
            document.body.innerHTML = "";
        }
        const host = render([row()], all, "all", teeth);
        click(host, "Edit");
        expect(document.body.querySelector('[name="tooth_ids"]')).toBeNull();
    });

    it("renders right to left with Dari and Pashto text for every label", () => {
        for (const locale of ["fa-AF", "ps-AF"]) {
            lang.messages = JSON.parse(readFileSync(`lang/${locale}.json`, "utf8")) as Record<string, string>;
            lang.direction = "rtl";
            const host = render([row({ status: "received" })], all, "received");
            expect(host.querySelector("[dir='rtl']")).not.toBeNull();
            for (const key of ["Laboratory cases", "Create case", "Mark fitted", "Request remake", "Cancel case", "Received", "Case number", "All dentists"]) {
                expect(lang.messages[key], `${locale} ${key}`).toBeTruthy();
                expect(host.textContent).toContain(lang.messages[key]);
            }
            act(() => root!.unmount());
            host.remove();
        }
    });
});
