import { Head, router } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import Heading from "@/components/heading";
import { TeethChooser, type ToothChoice } from "@/components/teeth-chooser";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export const states = {
    draft: "Draft",
    proposed: "Proposed",
    accepted: "Accepted",
    in_progress: "In progress",
    completed: "Completed",
    rejected: "Rejected",
    cancelled: "Cancelled",
    superseded: "Superseded",
};
type Status = keyof typeof states;
export type Row = {
    id: number;
    patient_id: number;
    patient_no: string | null;
    primary_dentist_id: number;
    plan_no: string;
    plan_date: string;
    status: Status;
    supersedes_plan_id: number | null;
};
type Abilities = {
    update: boolean;
    propose: boolean;
    accept: boolean;
    reject: boolean;
    start: boolean;
    complete: boolean;
    cancel: boolean;
    revise: boolean;
};
type Detail = Row & {
    notes: string | null;
    consent: { id: number; consent_type: string; given_at: string } | null;
    consent_given: boolean;
    supersedes_plan_no: string | null;
    superseded_by: { id: number; plan_no: string } | null;
    events: {
        id: number;
        from_status: Status | null;
        to_status: Status;
        occurred_at: string;
    }[];
    item_counts?: Record<string, number>;
    abilities: Abilities;
};
type Dentist = { id: number; first_name: string; last_name: string };
type Choices = {
    patients: { id: number; patient_no: string }[];
    consents: { id: number; consent_type: string; given_at: string }[];
    dentists: Dentist[];
};
export type Props = {
    base: string;
    branchName: string;
    plans: Paginated<Row>;
    canCreate: boolean;
    dentists: Dentist[];
    filters: Record<string, string | number>;
};
const field = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const utc = (value: string) => value.slice(0, 19).replace("T", " ");
type Action = "propose" | "accept" | "reject" | "start" | "complete" | "cancel" | "revise";

async function api<T>(
    url: string,
    method = "GET",
    data?: object,
    signal?: AbortSignal,
): Promise<T> {
    const token = document.cookie
        .split("; ")
        .find((v) => v.startsWith("XSRF-TOKEN="))
        ?.slice(11);
    const response = await fetch(url, {
        method,
        signal,
        cache: "no-store",
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-XSRF-TOKEN": decodeURIComponent(token ?? ""),
        },
        ...(method !== "GET" && data ? { body: JSON.stringify(data) } : {}),
    });
    if (!response.ok) {
        if ([401, 403, 404, 419].includes(response.status)) throw new Error("Access denied");
        if (response.status === 422) {
            const body = await response.json();
            throw new Error(
                Object.values(body.errors ?? {})
                    .flat()
                    .join(" ") || "Check the treatment plan fields.",
            );
        }
        throw new Error("Could not complete the treatment plan request.");
    }
    return response.json();
}

const dentistName = (id: number, dentists: Dentist[]) => {
    const d = dentists.find((item) => item.id === id);
    return d ? d.first_name + " " + d.last_name : "#" + id;
};

const itemStates = {
    proposed: "Proposed",
    accepted: "Accepted",
    done: "Done",
    cancelled: "Cancelled",
};
type ItemStatus = keyof typeof itemStates;
export type ItemRow = {
    id: number;
    plan_id: number;
    clinic_service_id: number;
    estimated_fee: string;
    currency_code: string;
    priority: number;
    status: ItemStatus;
    service_code: string;
    service_name: string;
    tooth_codes?: string | null;
};
type ItemDetail = ItemRow & {
    diagnosis?: { id: number; status: string; english_name: string } | null;
    events: {
        id: number;
        from_status: ItemStatus | null;
        to_status: ItemStatus;
        occurred_at: string;
    }[];
    teeth_list?: { tooth_id: number; tooth_name: string; display_code: string }[] | null;
    abilities: {
        update: boolean;
        teeth?: boolean;
        complete: boolean;
        cancel: boolean;
    };
};
type ItemChoices = {
    diagnoses: {
        id: number;
        status: string;
        english_name: string;
        tooth_id?: number | null;
    }[];
    teeth?: ToothChoice[];
    can_add_teeth?: boolean;
    services: {
        id: number;
        code: string;
        display_name: string;
        prices: { currency_code: string; unit_price: string }[];
    }[];
    currencies: { code: string; minor_units: number }[];
    plan_currency: string | null;
};
const itemBadge: Record<ItemStatus, string> = {
    proposed: "bg-amber-100 text-amber-900",
    accepted: "bg-emerald-100 text-emerald-900",
    done: "bg-emerald-200 text-emerald-950",
    cancelled: "bg-zinc-200 text-zinc-800",
};
const money = (fee: string) =>
    fee.includes(".") ? fee.replace(/0+$/, "").replace(/\.$/, "") : fee;

function ItemsSection({
    url,
    onChanged,
    deny,
}: {
    url: string;
    onChanged: () => void;
    deny: () => void;
}) {
    const { t } = useTrans();
    const [items, setItems] = useState<ItemRow[] | null>(null);
    const [canCreate, setCanCreate] = useState(false);
    const [detail, setDetail] = useState<ItemDetail | null>(null);
    const [form, setForm] = useState<"new" | "edit" | null>(null);
    const [choices, setChoices] = useState<ItemChoices | null>(null);
    const [service, setService] = useState("");
    const [currency, setCurrency] = useState("");
    const [fee, setFee] = useState("");
    const [teeth, setTeeth] = useState<number[]>([]);
    const preselected = useRef<number[]>([]);
    const [busy, setBusy] = useState(true);
    const [error, setError] = useState("");
    const active = useRef(true);
    function fail(e: unknown) {
        if (!active.current || (e instanceof DOMException && e.name === "AbortError")) return;
        if (e instanceof Error && e.message === "Access denied") {
            deny();
            return;
        }
        setError(
            t(e instanceof Error ? e.message : "Could not complete the treatment plan request."),
        );
    }
    async function load() {
        const page = await api<{
            data: ItemRow[];
            abilities: { create: boolean };
        }>(url + "?per_page=100");
        if (!active.current) return;
        setItems(page.data);
        setCanCreate(page.abilities.create);
    }
    useEffect(() => {
        active.current = true;
        load()
            .catch(fail)
            .finally(() => active.current && setBusy(false));
        return () => {
            active.current = false;
        };
    }, [url]);
    async function open(id: number) {
        setError("");
        setBusy(true);
        try {
            setDetail(await api<ItemDetail>(url + "/" + id));
            setForm(null);
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    async function openForm(kind: "new" | "edit") {
        setError("");
        setBusy(true);
        try {
            const loaded = await api<ItemChoices>(url + "/options");
            if (!active.current) return;
            setChoices(loaded);
            setService(kind === "edit" && detail ? String(detail.clinic_service_id) : "");
            setCurrency(
                kind === "edit" && detail ? detail.currency_code : (loaded.plan_currency ?? ""),
            );
            setFee(kind === "edit" && detail ? money(detail.estimated_fee) : "");
            setTeeth(
                kind === "edit" && detail ? (detail.teeth_list ?? []).map((x) => x.tooth_id) : [],
            );
            preselected.current = [];
            setForm(kind);
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    async function send(path: string, method: string, data?: object, confirmText?: string) {
        if (busy) return;
        if (confirmText && !window.confirm(t(confirmText))) return;
        setBusy(true);
        setError("");
        try {
            const saved = await api<{ id: number }>(url + path, method, data ?? {});
            if (!active.current) return;
            await load();
            setForm(null);
            setDetail(await api<ItemDetail>(url + "/" + saved.id));
            onChanged();
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    const teethEnabled =
        !!choices?.teeth?.length &&
        (form === "new" ? !!choices.can_add_teeth : !!detail?.abilities.teeth);
    /** Offers the diagnosis tooth while the user has not chosen teeth themselves. */
    function pickDiagnosis(value: string) {
        if (!teethEnabled || teeth.join() !== preselected.current.join()) return;
        const tooth = choices?.diagnoses.find((d) => String(d.id) === value)?.tooth_id;
        preselected.current = tooth ? [tooth] : [];
        setTeeth(preselected.current);
    }
    function toggleTooth(id: number) {
        setTeeth((current) =>
            current.includes(id) ? current.filter((x) => x !== id) : [...current, id],
        );
    }
    const suggestion = choices?.services
        .find((s) => String(s.id) === service)
        ?.prices.find((p) => p.currency_code === currency);
    return (
        <section aria-label={t("Items")} className="grid gap-2 border-t pt-3 text-sm">
            <div className="flex items-center justify-between gap-2">
                <h3 className="font-medium">{t("Items")}</h3>
                {canCreate && form === null && (
                    <Button size="sm" disabled={busy} onClick={() => void openForm("new")}>
                        {t("Add item")}
                    </Button>
                )}
            </div>
            {busy && <p role="status">{t("Loading...")}</p>}
            {error && (
                <p role="alert" className="text-destructive wrap-anywhere">
                    {error}
                </p>
            )}
            {items && !items.length && !busy && <p>{t("No items yet.")}</p>}
            <div className="grid gap-1">
                {items?.map((item) => (
                    <button
                        type="button"
                        key={item.id}
                        data-item={item.id}
                        onClick={() => void open(item.id)}
                        className="grid grid-cols-2 items-center gap-2 rounded-md border p-2 text-start hover:bg-muted/60 sm:grid-cols-4"
                    >
                        <span>
                            <bdi>{item.priority}</bdi> · <bdi>{item.service_name}</bdi>
                        </span>
                        <bdi>
                            {money(item.estimated_fee)} {item.currency_code}
                        </bdi>
                        <span
                            className={
                                "justify-self-start rounded-full px-2 py-0.5 text-xs " +
                                itemBadge[item.status]
                            }
                        >
                            {t(itemStates[item.status])}
                        </span>
                        {item.tooth_codes && (
                            <span className="col-span-full text-xs text-muted-foreground">
                                {t("Teeth")}: <bdi>{item.tooth_codes.split(",").join(", ")}</bdi>
                            </span>
                        )}
                    </button>
                ))}
            </div>
            {detail && form === null && (
                <div className="grid gap-2 rounded-md border p-3">
                    <p>
                        <bdi>{detail.service_code}</bdi> · <bdi>{detail.service_name}</bdi>
                    </p>
                    <p>
                        {t("Estimated fee")}:{" "}
                        <bdi>
                            {money(detail.estimated_fee)} {detail.currency_code}
                        </bdi>{" "}
                        · {t("Priority")}: <bdi>{detail.priority}</bdi>
                    </p>
                    {detail.teeth_list && (
                        <p className="wrap-anywhere">
                            {t("Teeth")}:{" "}
                            {detail.teeth_list.length ? (
                                detail.teeth_list.map((x, i) => (
                                    <span key={x.tooth_id} title={x.tooth_name}>
                                        {i > 0 && ", "}
                                        <bdi>{x.display_code}</bdi>
                                    </span>
                                ))
                            ) : (
                                <span>{t("No teeth.")}</span>
                            )}
                        </p>
                    )}
                    {detail.diagnosis && (
                        <p>
                            {t("Diagnosis")}: <bdi>{detail.diagnosis.english_name}</bdi>
                        </p>
                    )}
                    <div className="grid gap-1">
                        {detail.events.map((event) => (
                            <div key={event.id}>
                                {t(itemStates[event.to_status])} ·{" "}
                                <bdi>{utc(event.occurred_at)} UTC</bdi>
                            </div>
                        ))}
                    </div>
                    <div className="flex flex-wrap justify-end gap-2">
                        {detail.abilities.update && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() => void openForm("edit")}
                            >
                                {t("Edit item")}
                            </Button>
                        )}
                        {detail.abilities.complete && (
                            <Button
                                size="sm"
                                disabled={busy}
                                onClick={() => void send("/" + detail.id + "/complete", "PATCH")}
                            >
                                {t("Mark done")}
                            </Button>
                        )}
                        {detail.abilities.cancel && (
                            <Button
                                size="sm"
                                variant="destructive"
                                disabled={busy}
                                onClick={() =>
                                    void send(
                                        "/" + detail.id + "/cancel",
                                        "PATCH",
                                        {},
                                        "Cancel this item? This cannot be undone and it stays in the record.",
                                    )
                                }
                            >
                                {t("Cancel item")}
                            </Button>
                        )}
                    </div>
                </div>
            )}
            {form !== null && choices && (
                <form
                    className="grid gap-3 rounded-md border p-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const values = Object.fromEntries(new FormData(e.currentTarget));
                        const body: Record<string, FormDataEntryValue | number | number[]> = {
                            clinic_service_id: service,
                            estimated_fee: fee,
                            currency_code: currency,
                            priority: String(values.priority),
                        };
                        if (form === "new") body.diagnosis_id = values.diagnosis_id;
                        if (teethEnabled) {
                            const chosen = [...teeth].sort((a, b) => a - b);
                            const saved = (detail?.teeth_list ?? [])
                                .map((x) => x.tooth_id)
                                .sort((a, b) => a - b);
                            // An unchanged set is not sent, so editing other fields needs no tooth permission.
                            if (form === "new" ? chosen.length : chosen.join() !== saved.join())
                                body.tooth_ids = chosen;
                        }
                        void send(
                            form === "new" ? "" : "/" + detail?.id,
                            form === "new" ? "POST" : "PUT",
                            body,
                        );
                    }}
                >
                    {form === "new" && (
                        <label>
                            {t("Diagnosis")}
                            <select
                                className={field}
                                required
                                name="diagnosis_id"
                                defaultValue=""
                                onChange={(e) => pickDiagnosis(e.target.value)}
                            >
                                <option value="">—</option>
                                {choices.diagnoses.map((x) => (
                                    <option key={x.id} value={x.id}>
                                        {x.english_name} ·{" "}
                                        {t(x.status === "confirmed" ? "Confirmed" : "Provisional")}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    {form === "new" && !choices.diagnoses.length && (
                        <p>{t("No open diagnoses for this patient.")}</p>
                    )}
                    <label>
                        {t("Clinic service")}
                        <select
                            className={field}
                            required
                            name="clinic_service_id"
                            value={service}
                            onChange={(e) => setService(e.target.value)}
                        >
                            <option value="">—</option>
                            {choices.services.map((x) => (
                                <option key={x.id} value={x.id}>
                                    {x.code} · {x.display_name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label>
                        {t("Currency")}
                        <select
                            className={field}
                            required
                            name="currency_code"
                            value={currency}
                            onChange={(e) => setCurrency(e.target.value)}
                        >
                            <option value="">—</option>
                            {choices.currencies.map((x) => (
                                <option key={x.code} value={x.code}>
                                    {x.code}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label>
                        {t("Estimated fee")}
                        <input
                            className={field}
                            required
                            name="estimated_fee"
                            inputMode="decimal"
                            value={fee}
                            maxLength={17}
                            onChange={(e) => setFee(e.target.value)}
                        />
                    </label>
                    {suggestion && (
                        <p className="text-muted-foreground">
                            {t("Current price list: :price :currency", {
                                price: money(suggestion.unit_price),
                                currency: currency,
                            })}{" "}
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => setFee(money(suggestion.unit_price))}
                            >
                                {t("Use this price")}
                            </Button>
                        </p>
                    )}
                    {teethEnabled && choices.teeth && (
                        <TeethChooser
                            teeth={choices.teeth}
                            selected={teeth}
                            onToggle={toggleTooth}
                        />
                    )}
                    <label>
                        {t("Priority")} (1–99)
                        <input
                            className={field}
                            required
                            type="number"
                            min={1}
                            max={99}
                            name="priority"
                            defaultValue={form === "edit" ? detail?.priority : 1}
                        />
                    </label>
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => setForm(null)}
                        >
                            {t("Cancel")}
                        </Button>
                        <Button disabled={busy}>{t("Save item")}</Button>
                    </div>
                </form>
            )}
        </section>
    );
}

function PlanPanel({
    base,
    dentists,
    id,
    refresh,
    close,
    deny,
}: {
    id: number | null;
    refresh: () => void;
    close: () => void;
    deny: () => void;
} & Pick<Props, "base" | "dentists">) {
    const { t, direction } = useTrans();
    const [record, setRecord] = useState<Detail | null>(null);
    const [mode, setMode] = useState<"read" | "form">(id === null ? "form" : "read");
    const [busy, setBusy] = useState(id !== null);
    const [error, setError] = useState("");
    const [term, setTerm] = useState("");
    const [patientId, setPatientId] = useState("");
    const [choices, setChoices] = useState<Choices | null>(null);
    const [consents, setConsents] = useState<Choices["consents"]>([]);
    const [looking, setLooking] = useState(false);
    const active = useRef(true);
    function fail(e: unknown) {
        if (!active.current || (e instanceof DOMException && e.name === "AbortError")) return;
        if (e instanceof Error && e.message === "Access denied") {
            deny();
            return;
        }
        setError(
            t(e instanceof Error ? e.message : "Could not complete the treatment plan request."),
        );
    }
    useEffect(() => {
        active.current = true;
        const controller = new AbortController();
        if (id !== null)
            api<Detail>(base + "/" + id, "GET", undefined, controller.signal)
                .then(setRecord)
                .catch(fail)
                .finally(() => {
                    if (!controller.signal.aborted) setBusy(false);
                });
        return () => {
            active.current = false;
            controller.abort();
        };
    }, [id, base]);
    // The choices (patients to search, the user's own dentist records) load for a new plan and for editing a draft.
    useEffect(() => {
        if (mode !== "form") return;
        const controller = new AbortController();
        setLooking(true);
        const timer = setTimeout(() => {
            api<Choices>(
                base + "/options?q=" + encodeURIComponent(term),
                "GET",
                undefined,
                controller.signal,
            )
                .then(setChoices)
                .catch(fail)
                .finally(() => {
                    if (!controller.signal.aborted) setLooking(false);
                });
        }, 150);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [mode, term, base]);
    const forPatient = record ? String(record.patient_id) : patientId;
    useEffect(() => {
        setConsents([]);
        if (mode !== "form" || !forPatient) return;
        const controller = new AbortController();
        api<Choices>(
            base + "/options?patient_id=" + encodeURIComponent(forPatient),
            "GET",
            undefined,
            controller.signal,
        )
            .then((c) => setConsents(c.consents))
            .catch(fail);
        return () => controller.abort();
    }, [mode, forPatient, base]);
    async function submit(
        action: "create" | "update" | Action,
        form?: HTMLFormElement,
        extra: object = {},
    ) {
        if (busy) return;
        if (
            action === "cancel" &&
            !window.confirm(
                t("Cancel this plan? This cannot be undone and it stays in the record."),
            )
        )
            return;
        setBusy(true);
        setError("");
        const values: Record<string, FormDataEntryValue | number | null> = form
            ? Object.fromEntries(new FormData(form))
            : {};
        for (const key of ["notes", "consent_id", "primary_dentist_id", "plan_date"])
            if (action === "update" && values[key] === "")
                values[key] = key === "notes" || key === "consent_id" ? null : (undefined as never);
        for (const key of Object.keys(values))
            if (values[key] === "" || values[key] === undefined) delete values[key];
        if (action === "create" && !values.notes) delete values.notes;
        try {
            const target = record?.id ?? id;
            const [url, method] =
                action === "create"
                    ? [base, "POST"]
                    : action === "update"
                      ? [base + "/" + target, "PUT"]
                      : action === "revise"
                        ? [base + "/" + target + "/revise", "POST"]
                        : [base + "/" + target + "/" + action, "PATCH"];
            const saved = await api<{ id: number }>(
                url,
                method,
                action === "create" || action === "update" ? values : extra,
            );
            if (!active.current) return;
            refresh();
            setRecord(await api<Detail>(base + "/" + saved.id));
            setMode("read");
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    const mine = choices?.dentists ?? [];
    const a = record?.abilities;
    const title =
        !record && id === null
            ? "New treatment plan"
            : mode === "form"
              ? "Edit plan"
              : "Plan details";
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) close();
            }}
        >
            <DialogContent dir={direction} className="max-h-[92dvh] overflow-y-auto sm:max-w-xl">
                <DialogTitle>{t(title)}</DialogTitle>
                <DialogDescription>
                    {record ? (
                        <>
                            <bdi>{record.plan_no}</bdi> · <bdi>{record.patient_no}</bdi> ·{" "}
                            {t(states[record.status])}
                        </>
                    ) : (
                        t("Make a treatment plan as the primary dentist.")
                    )}
                </DialogDescription>
                {busy && <p role="status">{t("Loading...")}</p>}
                {error && (
                    <p role="alert" className="text-destructive wrap-anywhere">
                        {error}
                    </p>
                )}
                {mode === "read" && record && (
                    <>
                        <dl className="grid gap-2 text-sm">
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Dentist")}</dt>
                                <dd>
                                    <bdi>{dentistName(record.primary_dentist_id, dentists)}</bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Plan date")}</dt>
                                <dd>
                                    <bdi>{record.plan_date}</bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Consent")}</dt>
                                <dd>
                                    {record.consent ? (
                                        <>
                                            <bdi>
                                                {record.consent.consent_type} ·{" "}
                                                {utc(record.consent.given_at)} UTC
                                            </bdi>
                                            {!record.consent_given && (
                                                <span className="text-destructive">
                                                    {" "}
                                                    · {t("This consent is no longer given.")}
                                                </span>
                                            )}
                                        </>
                                    ) : (
                                        "—"
                                    )}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Notes")}</dt>
                                <dd dir="auto" className="whitespace-pre-wrap wrap-anywhere">
                                    {record.notes ?? "—"}
                                </dd>
                            </div>
                            {record.supersedes_plan_no && (
                                <div>
                                    <dt className="text-xs text-muted-foreground">
                                        {t("Replaces plan")}
                                    </dt>
                                    <dd>
                                        <bdi>{record.supersedes_plan_no}</bdi>
                                    </dd>
                                </div>
                            )}
                            {record.superseded_by && (
                                <div>
                                    <dt className="text-xs text-muted-foreground">
                                        {t("Replaced by plan")}
                                    </dt>
                                    <dd>
                                        <bdi>{record.superseded_by.plan_no}</bdi>
                                    </dd>
                                </div>
                            )}
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("History")}</dt>
                                <dd>
                                    <ol className="grid gap-1">
                                        {record.events.map((event) => (
                                            <li key={event.id}>
                                                {t(states[event.to_status])} ·{" "}
                                                <bdi>{utc(event.occurred_at)} UTC</bdi>
                                            </li>
                                        ))}
                                    </ol>
                                </dd>
                            </div>
                        </dl>
                        <ItemsSection
                            url={base + "/" + record.id + "/items"}
                            deny={deny}
                            onChanged={() => {
                                refresh();
                                api<Detail>(base + "/" + record.id)
                                    .then((d) => active.current && setRecord(d))
                                    .catch(fail);
                            }}
                        />
                        {record.status === "draft" &&
                            record.item_counts &&
                            Object.values(record.item_counts).reduce((x, y) => x + y, 0) -
                                (record.item_counts.cancelled ?? 0) ===
                                0 && (
                                <p className="text-sm text-muted-foreground">
                                    {t("Add at least one item before proposing.")}
                                </p>
                            )}
                        {record.status === "draft" && a?.propose === false && !record.consent && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    "Choose a given treatment consent with Edit plan before proposing.",
                                )}
                            </p>
                        )}
                        <div className="flex flex-wrap justify-end gap-2">
                            {a?.update && (
                                <Button
                                    disabled={busy}
                                    variant="outline"
                                    onClick={() => setMode("form")}
                                >
                                    {t("Edit plan")}
                                </Button>
                            )}
                            {a?.propose && (
                                <Button
                                    disabled={busy || !record.consent}
                                    onClick={() => submit("propose")}
                                >
                                    {t("Propose")}
                                </Button>
                            )}
                            {a?.accept && (
                                <Button disabled={busy} onClick={() => submit("accept")}>
                                    {t("Accept")}
                                </Button>
                            )}
                            {a?.reject && (
                                <Button
                                    disabled={busy}
                                    variant="outline"
                                    onClick={() => submit("reject")}
                                >
                                    {t("Reject")}
                                </Button>
                            )}
                            {a?.start && (
                                <Button disabled={busy} onClick={() => submit("start")}>
                                    {t("Start")}
                                </Button>
                            )}
                            {a?.complete && (
                                <Button disabled={busy} onClick={() => submit("complete")}>
                                    {t("Complete")}
                                </Button>
                            )}
                            {a?.revise && (
                                <Button
                                    disabled={busy}
                                    variant="outline"
                                    onClick={() => submit("revise")}
                                >
                                    {t("New version")}
                                </Button>
                            )}
                            {a?.cancel && (
                                <Button
                                    disabled={busy}
                                    variant="destructive"
                                    onClick={() => submit("cancel")}
                                >
                                    {t("Cancel plan")}
                                </Button>
                            )}
                        </div>
                    </>
                )}
                {mode === "form" && (
                    <form
                        className="grid min-w-0 gap-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void submit(record ? "update" : "create", e.currentTarget);
                        }}
                    >
                        {!record && (
                            <>
                                <label>
                                    {t("Search by patient number")}
                                    <input
                                        type="search"
                                        className={field}
                                        value={term}
                                        maxLength={100}
                                        onChange={(e) => setTerm(e.target.value)}
                                    />
                                </label>
                                {looking && <p role="status">{t("Loading...")}</p>}
                                <label>
                                    {t("Patient")}
                                    <select
                                        className={field}
                                        required
                                        name="patient_id"
                                        value={patientId}
                                        onChange={(e) => setPatientId(e.target.value)}
                                    >
                                        <option value="">—</option>
                                        {(choices?.patients ?? []).map((x) => (
                                            <option key={x.id} value={x.id}>
                                                {x.patient_no}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                {!looking && !choices?.patients.length && (
                                    <p>{t("No patients found.")}</p>
                                )}
                            </>
                        )}
                        <label>
                            {t("Dentist")}
                            <select
                                className={field}
                                required={!record}
                                name="primary_dentist_id"
                                defaultValue={record?.primary_dentist_id ?? ""}
                            >
                                <option value="">—</option>
                                {mine.map((x) => (
                                    <option key={x.id} value={x.id}>
                                        {x.first_name} {x.last_name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {choices && !mine.length && (
                            <p>{t("Only the primary dentist can make a treatment plan.")}</p>
                        )}
                        <label>
                            {t("Plan date")} (UTC)
                            <input
                                type="date"
                                className={field}
                                required={!record}
                                name="plan_date"
                                defaultValue={record?.plan_date ?? ""}
                            />
                        </label>
                        <label>
                            {t("Consent")}
                            <select
                                className={field}
                                name="consent_id"
                                defaultValue={record?.consent?.id ?? ""}
                                key={consents.length + ":" + (record?.consent?.id ?? "")}
                            >
                                <option value="">—</option>
                                {consents.map((x) => (
                                    <option key={x.id} value={x.id}>
                                        {x.consent_type} · {utc(x.given_at)} UTC
                                    </option>
                                ))}
                            </select>
                        </label>
                        {forPatient && !consents.length && (
                            <p>{t("No given treatment consents for this patient.")}</p>
                        )}
                        <label>
                            {t("Notes")}
                            <textarea
                                name="notes"
                                dir="auto"
                                className={field}
                                rows={4}
                                maxLength={2000}
                                defaultValue={record?.notes ?? ""}
                            />
                        </label>
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={busy}
                                onClick={() => {
                                    setError("");
                                    if (record) setMode("read");
                                    else close();
                                }}
                            >
                                {t("Cancel")}
                            </Button>
                            <Button disabled={busy || looking}>{t("Save plan")}</Button>
                        </div>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

export default function TreatmentPlans({
    base,
    branchName,
    plans: page,
    filters,
    dentists,
    canCreate,
}: Props) {
    const { t, direction } = useTrans();
    const [selected, select] = useState<number | null | undefined>(undefined);
    const [busy, setBusy] = useState(false);
    const [denied, setDenied] = useState(false);
    const [error, setError] = useState("");
    function visit(query: Record<string, string | number>) {
        setError("");
        router.get(base, query, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: (errors) => setError(Object.values(errors).join(" ")),
        });
    }
    if (denied)
        return (
            <main className="p-6" dir={direction}>
                <h1 role="alert">{t("Access denied")}</h1>
            </main>
        );
    return (
        <main dir={direction} className="module-index">
            <Head title={t("Treatment plans")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Treatment plans")} description={branchName} />
                {canCreate && (
                    <Button onClick={() => select(null)}>{t("New treatment plan")}</Button>
                )}
            </div>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    const query: Record<string, string> = {};
                    new FormData(e.currentTarget).forEach((v, k) => {
                        if (v) query[k] = String(v);
                    });
                    visit(query);
                }}
            >
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Search by plan or patient number")}
                    <Input
                        type="search"
                        name="q"

                        defaultValue={filters.q}
                        maxLength={100}
                    />
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Dentist")}
                    <select
                        name="primary_dentist_id"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.primary_dentist_id ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {dentists.map((x) => (
                            <option key={x.id} value={x.id}>
                                {x.first_name} {x.last_name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Status")}
                    <select
                        name="status"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.status ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {Object.entries(states).map(([value, key]) => (
                            <option key={value} value={value}>
                                {t(key)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Rows per page")}
                    <select
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        name="per_page"
                        defaultValue={page.per_page}
                    >
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("From")} (UTC)
                    <Input
                        type="date"
                        name="from"

                        defaultValue={filters.from}
                    />
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("To")} (UTC)
                    <Input
                        type="date"
                        name="to"

                        defaultValue={filters.to}
                    />
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Sort by")}
                    <select
                        name="sort"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.sort ?? "plan_date"}
                    >
                        <option value="plan_date">{t("Plan date")}</option>
                        <option value="plan_no">{t("Plan number")}</option>
                        <option value="primary_dentist_id">{t("Dentist")}</option>
                        <option value="status">{t("Status")}</option>
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Order")}
                    <select
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        name="dir"
                        defaultValue={filters.dir ?? "desc"}
                    >
                        <option value="desc">{t("Descending")}</option>
                        <option value="asc">{t("Ascending")}</option>
                    </select>
                </label>
                <div className="flex gap-2">
                    <Button disabled={busy}>{t("Search")}</Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy}
                        onClick={() => visit({})}
                    >
                        {t("Reset")}
                    </Button>
                </div>
            </form>
            {error && <p role="alert">{error}</p>}
            <section aria-busy={busy} className="overflow-x-auto">
                {busy || !page.data.length ? (
                    <p role="status">{t(busy ? "Loading..." : "No treatment plans found.")}</p>
                ) : (
                    <table className="w-full text-start" aria-label={t("Treatment plans")}>
                        <thead>
                            <tr className="border-b">
                                <th scope="col" className="p-3 text-start">
                                    {t("Plan number")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Patient number")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Dentist")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Plan date")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Status")}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {page.data.map((row) => (
                                <tr className="border-b hover:bg-muted/40" key={row.id}>
                                    <td className="p-3">
                                        <button
                                            type="button"
                                            className="cursor-pointer text-start underline underline-offset-2"
                                            onClick={() => select(row.id)}
                                            aria-haspopup="dialog"
                                        >
                                            <bdi>{row.plan_no}</bdi>
                                        </button>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{row.patient_no ?? "#" + row.patient_id}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{dentistName(row.primary_dentist_id, dentists)}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{row.plan_date}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{t(states[row.status])}</bdi>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </section>
            <nav className="flex flex-wrap items-center gap-4" aria-label={t("Pagination")}>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={busy || page.current_page <= 1}
                    onClick={() => visit({ ...filters, page: page.current_page - 1 })}
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: page.current_page,
                        pages: page.last_page,
                    })}
                </span>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={busy || page.current_page >= page.last_page}
                    onClick={() => visit({ ...filters, page: page.current_page + 1 })}
                >
                    {t("Next")}
                </Button>
            </nav>
            {selected !== undefined && (
                <PlanPanel
                    key={base + selected}
                    id={selected}
                    base={base}
                    dentists={dentists}
                    close={() => select(undefined)}
                    deny={() => {
                        select(undefined);
                        setDenied(true);
                    }}
                    refresh={() => router.reload({ only: ["plans"] })}
                />
            )}
        </main>
    );
}
