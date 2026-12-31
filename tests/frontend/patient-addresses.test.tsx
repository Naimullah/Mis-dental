// @vitest-environment happy-dom
import { readFileSync } from "node:fs";
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import PatientAddresses from "@/pages/clinic/patient-addresses/index";

const router = vi.hoisted(() => ({ get: vi.fn() }));
const lang = vi.hoisted(() => ({
    messages: {} as Record<string, string>,
    direction: "ltr" as "ltr" | "rtl",
}));
vi.mock("@inertiajs/react", () => ({ router, Link: "a", Head: () => null }));
vi.mock("@/lib/i18n", () => ({
    useTrans: () => ({
        t: (key: string) => lang.messages[key] ?? key,
        direction: lang.direction,
    }),
}));
(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

const row = {
    id: 1,
    patient_id: 2,
    patient_no: "PT-000002",
    address_type: "mailing" as const,
    country_code: "AF",
    area: "Sample",
    city_or_locality: "Kabul",
    neighborhood: null,
    street_address: "Sample street",
    landmark: null,
    postal_code: null,
    valid_from: "2026-12-20 10:00:00",
    valid_to: null,
};

afterEach(() => {
    document.body.innerHTML = "";
    router.get.mockReset();
});

async function render(data: (typeof row)[], lastPage = 1) {
    const div = document.body.appendChild(document.createElement("div"));
    await act(async () =>
        createRoot(div).render(
            <PatientAddresses
                branchName="Main"
                url="/list"
                patientsUrl="/patients"
                filters={{ type: "mailing" }}
                areas={[{ id: 3, country_code: "AF", name: "Sample" }]}
                addresses={{ data, current_page: 1, last_page: lastPage }}
            />,
        ),
    );
    return div;
}

it.each(["en", "fa-AF", "ps-AF"])(
    "renders the %s list and empty state",
    async (locale) => {
        lang.messages =
            locale === "en"
                ? {}
                : JSON.parse(readFileSync("lang/" + locale + ".json", "utf8"));
        lang.direction = locale === "en" ? "ltr" : "rtl";
        const t = (key: string) => (locale === "en" ? key : lang.messages[key]);

        const div = await render([row]);
        expect(div.querySelector("main")?.getAttribute("dir")).toBe(
            lang.direction,
        );
        for (const key of [
            "Patient addresses",
            "Mailing address",
            "In use",
            "Ended",
            "Patient number or city",
            "Validity",
            "Valid from",
        ]) {
            expect(t(key)).toBeTruthy();
            expect(div.textContent).toContain(t(key));
        }
        expect(div.querySelector("a")?.getAttribute("href")).toBe(
            "/patients/2?section=addresses",
        );

        const empty = await render([]);
        expect(empty.textContent).toContain(t("No addresses recorded."));
    },
);

it("sends the filters, shows loading and errors and pages", async () => {
    lang.messages = {};
    const div = await render([row], 2);
    router.get.mockImplementation((_url, _data, options) => options.onStart());
    await act(async () => div.querySelector("form")!.requestSubmit());
    expect(router.get.mock.calls[0][1]).toMatchObject({
        page: "1",
        type: "mailing",
        q: "",
    });
    expect(div.querySelector('[role="status"]')?.textContent).toBe("Loading…");

    const options = router.get.mock.calls[0][2];
    await act(async () => {
        options.onError({ q: "Too long." });
        options.onFinish();
    });
    expect(div.querySelector('[role="alert"]')?.textContent).toContain(
        "Too long.",
    );

    const next = [...div.querySelectorAll("button")].find(
        (b) => b.textContent === "Next",
    )!;
    await act(async () => next.click());
    expect(router.get.mock.calls[1][1]).toMatchObject({ page: "2" });
});
