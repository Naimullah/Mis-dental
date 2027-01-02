// @vitest-environment happy-dom
import { act } from "react";
import { createRoot } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import Contracts from "@/pages/clinic/doctor-compensation-contracts/index";

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
const visit = vi.hoisted(() => vi.fn());
vi.mock("@inertiajs/react", () => ({ Head: () => null, Link: () => null, router: { visit } }));
vi.mock("@/lib/i18n", () => ({ useTrans: () => ({t: (key: string) => key}) }));

const page = document.createElement("div");
let root: ReturnType<typeof createRoot>;
function render(create: boolean) {
    document.body.appendChild(page);
    root = createRoot(page);
    act(() => root.render(<Contracts
        url="/contracts" can={{create, update: false}}
        dentists={[{id: 5, first_name: "Test", last_name: "Doctor", employee_no: "EMP"}]}
        entities={[{id: 2, legal_name: "Clinic"}]} currencies={["AFN"]}
        contracts={{data: [], prev_page_url: null, next_page_url: null}} />));
}

afterEach(() => {
    act(() => root.unmount());
    page.remove();
    vi.clearAllMocks();
});

it("shows no editor for viewers", () => {
    render(false);
    expect(page.querySelector("button")).toBeNull();
});

it("asks for evidence at approval and never preselects a rate", () => {
    render(true);
    act(() => page.querySelector("button")!.click());
    const status = page.querySelector<HTMLSelectElement>("[name=status]")!;
    expect(status.value).toBe("draft");
    expect(page.querySelector<HTMLInputElement>("[name=commission_percent]")!.value).toBe("");
    expect(page.querySelector("[name=signed_reference]")).toBeNull();
    act(() => {
        status.value = "approved";
        status.dispatchEvent(new Event("change", { bubbles: true }));
    });
    expect(page.querySelector<HTMLInputElement>("[name=signed_reference]")!.required).toBe(true);
    expect(page.querySelector<HTMLInputElement>("[name=signed_on]")!.required).toBe(true);
    expect(visit).not.toHaveBeenCalled();
});
