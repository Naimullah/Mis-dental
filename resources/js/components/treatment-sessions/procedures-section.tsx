import { useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { useTrans } from "@/lib/i18n";

type Status = "planned" | "performed" | "signed" | "entered_in_error";
export const procedureStates: Record<Status, string> = {
    planned: "Planned",
    performed: "Performed",
    signed: "Signed",
    entered_in_error: "Entered in error",
};
type Row = {
    id: number;
    plan_item_id: number | null;
    clinic_service_id: number;
    actual_fee: string;
    currency_code: string;
    performed_at: string;
    status: Status;
    service_code: string;
    service_name: string;
    tooth_codes?: string | null;
};
type Tooth = {
    tooth_code: string;
    tooth_name: string;
    dentition_type: string;
    display_code: string;
};
type Detail = Row & {
    notes: string | null;
    teeth_list?: (Tooth & { tooth_id: number })[] | null;
    events: {
        id: number;
        from_status: Status | null;
        to_status: Status;
        occurred_at: string;
        reason?: string | null;
    }[];
    abilities: {
        update: boolean;
        perform: boolean;
        sign: boolean;
        void: boolean;
        teeth: boolean;
    };
};
type Choices = {
    services: {
        id: number;
        code: string;
        display_name: string;
        prices: { currency_code: string; unit_price: string }[];
    }[];
    currencies: { code: string; minor_units: number }[];
    session_currency: string | null;
    plan_items: {
        id: number;
        clinic_service_id: number;
        estimated_fee: string;
        currency_code: string;
        priority: number;
        tooth_id: number | null;
    }[];
    teeth: (Tooth & { id: number })[];
    can_add_teeth: boolean;
};
const badge: Record<Status, string> = {
    planned: "bg-amber-100 text-amber-900",
    performed: "bg-sky-100 text-sky-900",
    signed: "bg-emerald-100 text-emerald-900",
    entered_in_error: "bg-zinc-200 text-zinc-800",
};
const field =
    "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const utc = (value: string) => value.slice(0, 19).replace("T", " ");
const money = (fee: string) =>
    fee.includes(".") ? fee.replace(/0+$/, "").replace(/\.$/, "") : fee;
const confirmations: Record<string, string> = {
    perform:
        "Mark this procedure as performed? Its service and fee can no longer be changed.",
    sign: "Sign this procedure? A signed procedure can no longer be changed.",
};

async function api<T>(url: string, method = "GET", data?: object): Promise<T> {
    const token = document.cookie
        .split("; ")
        .find((v) => v.startsWith("XSRF-TOKEN="))
        ?.slice(11);
    const response = await fetch(url, {
        method,
        cache: "no-store",
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-XSRF-TOKEN": decodeURIComponent(token ?? ""),
        },
        ...(method !== "GET" && data ? { body: JSON.stringify(data) } : {}),
    });
    if (!response.ok) {
        if ([401, 403, 404, 419].includes(response.status))
            throw new Error("Access denied");
        if (response.status === 422) {
            const body = await response.json();
            throw new Error(
                Object.values(body.errors ?? {})
                    .flat()
                    .join(" ") || "Check the procedure fields.",
            );
        }
        throw new Error("Could not complete the procedure request.");
    }
    return response.json();
}

/** The procedures of one treatment session, shown inside its detail panel. */
export default function ProceduresSection({
    url,
    onChanged,
}: {
    url: string;
    onChanged: () => void;
}) {
    const { t } = useTrans();
    const [rows, setRows] = useState<Row[] | null>(null);
    const [canCreate, setCanCreate] = useState(false);
    const [hidden, setHidden] = useState(false);
    const [detail, setDetail] = useState<Detail | null>(null);
    const [form, setForm] = useState<"new" | "edit" | null>(null);
    const [voiding, setVoiding] = useState(false);
    const [choices, setChoices] = useState<Choices | null>(null);
    const [planItem, setPlanItem] = useState("");
    const [teeth, setTeeth] = useState<number[]>([]);
    const [service, setService] = useState("");
    const [currency, setCurrency] = useState("");
    const [fee, setFee] = useState("");
    const [busy, setBusy] = useState(true);
    const [error, setError] = useState("");
    const active = useRef(true);
    function fail(e: unknown) {
        if (!active.current) return;
        setError(
            t(
                e instanceof Error && e.message === "Access denied"
                    ? "You do not have access to this procedure action."
                    : e instanceof Error
                      ? e.message
                      : "Could not complete the procedure request.",
            ),
        );
    }
    async function load() {
        const page = await api<{
            data: Row[];
            abilities: { create: boolean };
        }>(url + "?per_page=100");
        if (!active.current) return;
        setRows(page.data);
        setCanCreate(page.abilities.create);
    }
    useEffect(() => {
        active.current = true;
        load()
            .catch((e) => {
                if (e instanceof Error && e.message === "Access denied")
                    setHidden(true);
                else fail(e);
            })
            .finally(() => active.current && setBusy(false));
        return () => {
            active.current = false;
        };
    }, [url]);
    async function open(id: number) {
        setError("");
        setBusy(true);
        try {
            setDetail(await api<Detail>(url + "/" + id));
            setForm(null);
            setVoiding(false);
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
            const loaded = await api<Choices>(url + "/options");
            if (!active.current) return;
            setChoices(loaded);
            const edit = kind === "edit" && detail;
            setPlanItem(
                edit && detail.plan_item_id ? String(detail.plan_item_id) : "",
            );
            setService(edit ? String(detail.clinic_service_id) : "");
            setCurrency(
                edit ? detail.currency_code : (loaded.session_currency ?? ""),
            );
            setFee(edit ? money(detail.actual_fee) : "");
            setTeeth(
                edit ? (detail.teeth_list ?? []).map((x) => x.tooth_id) : [],
            );
            setForm(kind);
            setVoiding(false);
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    async function send(
        path: string,
        method: string,
        data?: object,
        confirmText?: string,
    ) {
        if (busy) return;
        if (confirmText && !window.confirm(t(confirmText))) return;
        setBusy(true);
        setError("");
        try {
            const saved = await api<{ id: number }>(
                url + path,
                method,
                data ?? {},
            );
            if (!active.current) return;
            await load();
            setForm(null);
            setVoiding(false);
            setDetail(await api<Detail>(url + "/" + saved.id));
            onChanged();
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    function toggleTooth(id: number) {
        setTeeth((current) =>
            current.includes(id)
                ? current.filter((x) => x !== id)
                : [...current, id],
        );
    }
    const teethEnabled =
        !!choices?.teeth?.length &&
        (form === "new" ? choices.can_add_teeth : !!detail?.abilities.teeth);
    function pickItem(value: string) {
        setPlanItem(value);
        const item = choices?.plan_items.find((i) => String(i.id) === value);
        if (item) {
            setService(String(item.clinic_service_id));
            setCurrency(item.currency_code);
            if (!fee) setFee(money(item.estimated_fee));
            if (item.tooth_id && !teeth.length && teethEnabled)
                setTeeth([item.tooth_id]);
        }
    }
    const suggestion = choices?.services
        .find((s) => String(s.id) === service)
        ?.prices.find((p) => p.currency_code === currency);
    const frozen = form === "edit" && detail?.status !== "planned";
    if (hidden) return null;
    return (
        <section
            aria-label={t("Procedures")}
            className="grid gap-2 border-t pt-3 text-sm"
        >
            <div className="flex items-center justify-between gap-2">
                <h3 className="font-medium">{t("Procedures")}</h3>
                {canCreate && form === null && (
                    <Button
                        size="sm"
                        disabled={busy}
                        onClick={() => void openForm("new")}
                    >
                        {t("Add procedure")}
                    </Button>
                )}
            </div>
            {busy && <p role="status">{t("Loading...")}</p>}
            {error && (
                <p role="alert" className="text-destructive wrap-anywhere">
                    {error}
                </p>
            )}
            {rows && !rows.length && !busy && <p>{t("No procedures yet.")}</p>}
            <div className="grid gap-1">
                {rows?.map((row) => (
                    <button
                        type="button"
                        key={row.id}
                        data-procedure={row.id}
                        onClick={() => void open(row.id)}
                        className="grid grid-cols-2 items-center gap-2 rounded-md border p-2 text-start hover:bg-muted/60 sm:grid-cols-3"
                    >
                        <bdi>{row.service_name}</bdi>
                        <bdi>
                            {money(row.actual_fee)} {row.currency_code}
                        </bdi>
                        <span
                            className={
                                "justify-self-start rounded-full px-2 py-0.5 text-xs " +
                                badge[row.status]
                            }
                        >
                            {t(procedureStates[row.status])}
                        </span>
                        {row.tooth_codes && (
                            <span className="col-span-full text-xs text-muted-foreground">
                                {t("Teeth")}:{" "}
                                <bdi>
                                    {row.tooth_codes.split(",").join(", ")}
                                </bdi>
                            </span>
                        )}
                    </button>
                ))}
            </div>
            {detail && form === null && (
                <div className="grid gap-2 rounded-md border p-3">
                    <p>
                        <bdi>{detail.service_code}</bdi> ·{" "}
                        <bdi>{detail.service_name}</bdi>
                    </p>
                    <p>
                        {t("Fee")}:{" "}
                        <bdi>
                            {money(detail.actual_fee)} {detail.currency_code}
                        </bdi>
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
                    <p className="wrap-anywhere whitespace-pre-line">
                        {t("Notes")}: {detail.notes ?? "—"}
                    </p>
                    <div className="grid gap-1">
                        {detail.events.map((event) => (
                            <div key={event.id} className="wrap-anywhere">
                                {t(procedureStates[event.to_status])} ·{" "}
                                <bdi>{utc(event.occurred_at)} UTC</bdi>
                                {event.reason ? (
                                    <>
                                        {" "}
                                        · {t("Reason")}:{" "}
                                        <bdi>{event.reason}</bdi>
                                    </>
                                ) : null}
                            </div>
                        ))}
                    </div>
                    {voiding ? (
                        <form
                            className="grid gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                const reason = String(
                                    new FormData(e.currentTarget).get(
                                        "reason",
                                    ) ?? "",
                                );
                                void send("/" + detail.id + "/void", "PATCH", {
                                    reason,
                                });
                            }}
                        >
                            <label>
                                {t("Reason for voiding")}
                                <textarea
                                    className={field}
                                    required
                                    name="reason"
                                    maxLength={500}
                                    rows={3}
                                />
                            </label>
                            <div className="flex flex-wrap justify-end gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => setVoiding(false)}
                                >
                                    {t("Cancel")}
                                </Button>
                                <Button variant="destructive" disabled={busy}>
                                    {t("Confirm void")}
                                </Button>
                            </div>
                        </form>
                    ) : (
                        <div className="flex flex-wrap justify-end gap-2">
                            {detail.abilities.update && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => void openForm("edit")}
                                >
                                    {t("Edit procedure")}
                                </Button>
                            )}
                            {detail.abilities.perform && (
                                <Button
                                    size="sm"
                                    disabled={busy}
                                    onClick={() =>
                                        void send(
                                            "/" + detail.id + "/perform",
                                            "PATCH",
                                            {},
                                            confirmations.perform,
                                        )
                                    }
                                >
                                    {t("Perform")}
                                </Button>
                            )}
                            {detail.abilities.sign && (
                                <Button
                                    size="sm"
                                    disabled={busy}
                                    onClick={() =>
                                        void send(
                                            "/" + detail.id + "/sign",
                                            "PATCH",
                                            {},
                                            confirmations.sign,
                                        )
                                    }
                                >
                                    {t("Sign procedure")}
                                </Button>
                            )}
                            {detail.abilities.void && (
                                <Button
                                    size="sm"
                                    variant="destructive"
                                    disabled={busy}
                                    onClick={() => setVoiding(true)}
                                >
                                    {t("Void")}
                                </Button>
                            )}
                        </div>
                    )}
                </div>
            )}
            {form !== null && choices && (
                <form
                    className="grid gap-3 rounded-md border p-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const notes = String(
                            new FormData(e.currentTarget).get("notes") ?? "",
                        );
                        const body: Record<string, string | null | number[]> = {
                            clinic_service_id: service,
                            actual_fee: fee,
                            currency_code: currency,
                            plan_item_id: planItem === "" ? null : planItem,
                            notes: notes === "" ? null : notes,
                        };
                        if (teethEnabled)
                            body.tooth_ids = [...teeth].sort((a, b) => a - b);
                        if (form === "edit" && detail) {
                            // Send only what changed; the server refuses unchanged or frozen fields.
                            const before: Record<
                                string,
                                string | null | number[]
                            > = {
                                clinic_service_id: String(
                                    detail.clinic_service_id,
                                ),
                                actual_fee: money(detail.actual_fee),
                                currency_code: detail.currency_code,
                                plan_item_id:
                                    detail.plan_item_id === null
                                        ? null
                                        : String(detail.plan_item_id),
                                notes: detail.notes,
                                tooth_ids: (detail.teeth_list ?? [])
                                    .map((x) => x.tooth_id)
                                    .sort((a, b) => a - b),
                            };
                            for (const key of Object.keys(body))
                                if (
                                    JSON.stringify(body[key]) ===
                                    JSON.stringify(before[key])
                                )
                                    delete body[key];
                            if (!Object.keys(body).length) {
                                setError(t("Nothing to change."));
                                return;
                            }
                        }
                        void send(
                            form === "new" ? "" : "/" + detail?.id,
                            form === "new" ? "POST" : "PUT",
                            body,
                        );
                    }}
                >
                    {choices.plan_items.length > 0 && (
                        <label>
                            {t("Plan item")}
                            <select
                                className={field}
                                name="plan_item_id"
                                disabled={frozen}
                                value={planItem}
                                onChange={(e) => pickItem(e.target.value)}
                            >
                                <option value="">—</option>
                                {choices.plan_items.map((item) => {
                                    const svc = choices.services.find(
                                        (s) => s.id === item.clinic_service_id,
                                    );
                                    return (
                                        <option key={item.id} value={item.id}>
                                            {item.priority} ·{" "}
                                            {svc?.display_name ?? "#" + item.id}{" "}
                                            · {money(item.estimated_fee)}{" "}
                                            {item.currency_code}
                                        </option>
                                    );
                                })}
                            </select>
                        </label>
                    )}
                    <label>
                        {t("Clinic service")}
                        <select
                            className={field}
                            required
                            name="clinic_service_id"
                            disabled={frozen}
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
                            disabled={
                                frozen ||
                                (choices.session_currency !== null &&
                                    form === "new")
                            }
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
                        {t("Fee")}
                        <input
                            className={field}
                            required
                            name="actual_fee"
                            disabled={frozen}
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
                                currency,
                            })}{" "}
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    setFee(money(suggestion.unit_price))
                                }
                            >
                                {t("Use this price")}
                            </Button>
                        </p>
                    )}
                    {teethEnabled && choices && (
                        <fieldset className="grid gap-2">
                            <legend>{t("Teeth")}</legend>
                            {["permanent", "primary"].map((kind) => (
                                <div
                                    key={kind}
                                    className="flex flex-wrap gap-1"
                                >
                                    <span className="w-full text-xs text-muted-foreground">
                                        {t(
                                            kind === "permanent"
                                                ? "Permanent teeth"
                                                : "Primary teeth",
                                        )}
                                    </span>
                                    {(choices.teeth ?? [])
                                        .filter(
                                            (x) => x.dentition_type === kind,
                                        )
                                        .map((x) => (
                                            <label
                                                key={x.id}
                                                title={x.tooth_name}
                                                className="flex items-center gap-1 rounded-md border px-2 py-1"
                                            >
                                                <input
                                                    type="checkbox"
                                                    name="tooth"
                                                    value={x.id}
                                                    checked={teeth.includes(
                                                        x.id,
                                                    )}
                                                    onChange={() =>
                                                        toggleTooth(x.id)
                                                    }
                                                />
                                                <bdi>{x.display_code}</bdi>
                                            </label>
                                        ))}
                                </div>
                            ))}
                        </fieldset>
                    )}
                    <label>
                        {t("Notes")}
                        <textarea
                            className={field}
                            name="notes"
                            maxLength={8000}
                            rows={3}
                            defaultValue={
                                form === "edit" ? (detail?.notes ?? "") : ""
                            }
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
                        <Button disabled={busy}>{t("Save")}</Button>
                    </div>
                </form>
            )}
        </section>
    );
}
