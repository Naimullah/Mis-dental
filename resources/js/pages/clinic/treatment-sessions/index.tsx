import { Head, router } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import Heading from "@/components/heading";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from "@/components/ui/dialog";
import ProceduresSection from "@/components/treatment-sessions/procedures-section";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export const states = {
    planned: "Planned",
    in_progress: "In progress",
    completed: "Completed",
    signed: "Signed",
    cancelled: "Cancelled",
};
type Status = keyof typeof states;
export type Row = {
    id: number;
    patient_id: number;
    patient_no: string | null;
    plan_id: number | null;
    appointment_id: number | null;
    dentist_id: number;
    room_id: number | null;
    started_at: string | null;
    completed_at: string | null;
    status: Status;
    created_at: string;
};
type Abilities = {
    update: boolean;
    start: boolean;
    complete: boolean;
    sign: boolean;
    cancel: boolean;
};
type Detail = Row & {
    can_view_materials?: boolean;
    clinical_notes: string | null;
    plan_no: string | null;
    signed_at: string | null;
    procedure_counts?: Record<string, number>;
    events: {
        id: number;
        from_status: Status | null;
        to_status: Status;
        occurred_at: string;
    }[];
    abilities: Abilities;
};
type Dentist = { id: number; first_name: string; last_name: string };
type Choices = {
    patients: { id: number; patient_no: string }[];
    plans: { id: number; plan_no: string; status: string }[];
    appointments: {
        id: number;
        appointment_no: string;
        starts_at: string;
        status: string;
    }[];
    dentists: Dentist[];
    rooms: { id: number; code: string; name: string }[];
};
export type Props = {
    base: string;
    branchName: string;
    sessions: Paginated<Row>;
    canCreate: boolean;
    dentists: Dentist[];
    filters: Record<string, string | number>;
};
const field =
    "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const utc = (value: string) => value.slice(0, 19).replace("T", " ");
type Action = "start" | "complete" | "sign" | "cancel";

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
        if ([401, 403, 404, 419].includes(response.status))
            throw new Error("Access denied");
        if (response.status === 422) {
            const body = await response.json();
            throw new Error(
                Object.values(body.errors ?? {})
                    .flat()
                    .join(" ") || "Check the treatment session fields.",
            );
        }
        throw new Error("Could not complete the treatment session request.");
    }
    return response.json();
}

const dentistName = (id: number, dentists: Dentist[]) => {
    const d = dentists.find((item) => item.id === id);
    return d ? d.first_name + " " + d.last_name : "#" + id;
};

const confirmations: Partial<Record<Action, string>> = {
    sign: "Sign this session? A signed session can no longer be changed.",
    cancel: "Cancel this session? This cannot be undone and it stays in the record.",
};

function SessionPanel({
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
    const [mode, setMode] = useState<"read" | "form">(
        id === null ? "form" : "read",
    );
    const [busy, setBusy] = useState(id !== null);
    const [error, setError] = useState("");
    const [term, setTerm] = useState("");
    const [patientId, setPatientId] = useState("");
    const [patients, setPatients] = useState<Choices["patients"]>([]);
    const [choices, setChoices] = useState<Choices | null>(null);
    const [looking, setLooking] = useState(false);
    const active = useRef(true);
    function fail(e: unknown) {
        if (
            !active.current ||
            (e instanceof DOMException && e.name === "AbortError")
        )
            return;
        if (e instanceof Error && e.message === "Access denied") {
            deny();
            return;
        }
        setError(
            t(
                e instanceof Error
                    ? e.message
                    : "Could not complete the treatment session request.",
            ),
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
    // Patients to search load for a new session.
    useEffect(() => {
        if (mode !== "form" || record) return;
        const controller = new AbortController();
        setLooking(true);
        const timer = setTimeout(() => {
            api<Choices>(
                base + "/options?q=" + encodeURIComponent(term),
                "GET",
                undefined,
                controller.signal,
            )
                .then((c) => setPatients(c.patients))
                .catch(fail)
                .finally(() => {
                    if (!controller.signal.aborted) setLooking(false);
                });
        }, 150);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [mode, term, base, record]);
    // The usable plans, appointments, dentists and rooms of the chosen patient.
    const forPatient = record ? String(record.patient_id) : patientId;
    useEffect(() => {
        setChoices(null);
        if (mode !== "form" || !forPatient) return;
        const controller = new AbortController();
        api<Choices>(
            base + "/options?patient_id=" + encodeURIComponent(forPatient),
            "GET",
            undefined,
            controller.signal,
        )
            .then(setChoices)
            .catch(fail);
        return () => controller.abort();
    }, [mode, forPatient, base]);
    async function submit(
        action: "create" | "update" | Action,
        form?: HTMLFormElement,
    ) {
        if (busy) return;
        const question = confirmations[action as Action];
        if (question && !window.confirm(t(question))) return;
        setBusy(true);
        setError("");
        const values: Record<string, FormDataEntryValue | null> = form
            ? Object.fromEntries(new FormData(form))
            : {};
        if (action === "create") {
            for (const key of Object.keys(values))
                if (values[key] === "") delete values[key];
        } else if (action === "update" && record) {
            // Send only what changed; a cleared link or note is sent as null.
            const before: Record<string, string> = {
                plan_id: String(record.plan_id ?? ""),
                appointment_id: String(record.appointment_id ?? ""),
                dentist_id: String(record.dentist_id),
                room_id: String(record.room_id ?? ""),
                clinical_notes: record.clinical_notes ?? "",
            };
            for (const key of Object.keys(values)) {
                if (String(values[key]) === before[key]) delete values[key];
                else if (values[key] === "") values[key] = null;
            }
            if (!Object.keys(values).length) {
                setError(t("Nothing to change."));
                setBusy(false);
                return;
            }
        }
        try {
            const target = record?.id ?? id;
            const [url, method] =
                action === "create"
                    ? [base, "POST"]
                    : action === "update"
                      ? [base + "/" + target, "PUT"]
                      : [base + "/" + target + "/" + action, "PATCH"];
            const saved = await api<{ id: number }>(
                url,
                method,
                action === "create" || action === "update" ? values : {},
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
    const a = record?.abilities;
    const planned = !record || record.status === "planned";
    const title =
        !record && id === null
            ? "New treatment session"
            : mode === "form"
              ? "Edit session"
              : "Session details";
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) close();
            }}
        >
            <DialogContent
                dir={direction}
                className="max-h-[92dvh] overflow-y-auto sm:max-w-xl"
            >
                <DialogTitle>{t(title)}</DialogTitle>
                <DialogDescription>
                    {record ? (
                        <>
                            <bdi>{record.patient_no}</bdi> ·{" "}
                            {t(states[record.status])}
                        </>
                    ) : (
                        t("Plan a visit of a patient to a dentist.")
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
                                <dt className="text-xs text-muted-foreground">
                                    {t("Dentist")}
                                </dt>
                                <dd>
                                    <bdi>
                                        {dentistName(
                                            record.dentist_id,
                                            dentists,
                                        )}
                                    </bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    {t("Treatment plan")}
                                </dt>
                                <dd>
                                    <bdi>
                                        {record.plan_no ??
                                            (record.plan_id !== null
                                                ? "#" + record.plan_id
                                                : "—")}
                                    </bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    {t("Started")} (UTC)
                                </dt>
                                <dd>
                                    <bdi>
                                        {record.started_at
                                            ? utc(record.started_at)
                                            : "—"}
                                    </bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    {t("Completed")} (UTC)
                                </dt>
                                <dd>
                                    <bdi>
                                        {record.completed_at
                                            ? utc(record.completed_at)
                                            : "—"}
                                    </bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    {t("Clinical notes")}
                                </dt>
                                <dd
                                    dir="auto"
                                    className="whitespace-pre-wrap wrap-anywhere"
                                >
                                    {record.clinical_notes ?? "—"}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    {t("History")}
                                </dt>
                                <dd>
                                    <ol className="grid gap-1">
                                        {record.events.map((event) => (
                                            <li key={event.id}>
                                                {t(states[event.to_status])} ·{" "}
                                                <bdi>
                                                    {utc(event.occurred_at)} UTC
                                                </bdi>
                                            </li>
                                        ))}
                                    </ol>
                                </dd>
                            </div>
                        </dl>
                        {record.can_view_materials && (
                            <Button variant="outline" disabled={busy}
                                onClick={() => router.get(base + "/" + record.id + "/materials")}>
                                {t("Treatment materials")}
                            </Button>
                        )}
                        {record.procedure_counts && (
                            <ProceduresSection
                                url={base + "/" + record.id + "/procedures"}
                                onChanged={() => {
                                    refresh();
                                    api<Detail>(base + "/" + record.id)
                                        .then((d) => active.current && setRecord(d))
                                        .catch(fail);
                                }}
                            />
                        )}
                        <div className="flex flex-wrap justify-end gap-2">
                            {a?.update && (
                                <Button
                                    disabled={busy}
                                    variant="outline"
                                    onClick={() => setMode("form")}
                                >
                                    {t("Edit session")}
                                </Button>
                            )}
                            {a?.start && (
                                <Button
                                    disabled={busy}
                                    onClick={() => submit("start")}
                                >
                                    {t("Start")}
                                </Button>
                            )}
                            {a?.complete && (
                                <Button
                                    disabled={busy}
                                    onClick={() => submit("complete")}
                                >
                                    {t("Complete")}
                                </Button>
                            )}
                            {a?.sign && (
                                <Button
                                    disabled={busy}
                                    onClick={() => submit("sign")}
                                >
                                    {t("Sign")}
                                </Button>
                            )}
                            {a?.cancel && (
                                <Button
                                    disabled={busy}
                                    variant="destructive"
                                    onClick={() => submit("cancel")}
                                >
                                    {t("Cancel session")}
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
                            void submit(
                                record ? "update" : "create",
                                e.currentTarget,
                            );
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
                                        onChange={(e) =>
                                            setTerm(e.target.value)
                                        }
                                    />
                                </label>
                                {looking && (
                                    <p role="status">{t("Loading...")}</p>
                                )}
                                <label>
                                    {t("Patient")}
                                    <select
                                        className={field}
                                        required
                                        name="patient_id"
                                        value={patientId}
                                        onChange={(e) =>
                                            setPatientId(e.target.value)
                                        }
                                    >
                                        <option value="">—</option>
                                        {patients.map((x) => (
                                            <option key={x.id} value={x.id}>
                                                {x.patient_no}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                {!looking && !patients.length && (
                                    <p>{t("No patients found.")}</p>
                                )}
                            </>
                        )}
                        {planned && (
                            <>
                                <label>
                                    {t("Dentist")}
                                    <select
                                        className={field}
                                        required
                                        name="dentist_id"
                                        defaultValue={record?.dentist_id ?? ""}
                                        key={
                                            "d" +
                                            (choices?.dentists.length ?? 0)
                                        }
                                    >
                                        <option value="">—</option>
                                        {(choices?.dentists ?? []).map((x) => (
                                            <option key={x.id} value={x.id}>
                                                {x.first_name} {x.last_name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <label>
                                    {t("Treatment plan")}
                                    <select
                                        className={field}
                                        name="plan_id"
                                        defaultValue={record?.plan_id ?? ""}
                                        key={"p" + (choices?.plans.length ?? 0)}
                                    >
                                        <option value="">—</option>
                                        {(choices?.plans ?? []).map((x) => (
                                            <option key={x.id} value={x.id}>
                                                {x.plan_no}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <label>
                                    {t("Appointment")}
                                    <select
                                        className={field}
                                        name="appointment_id"
                                        defaultValue={
                                            record?.appointment_id ?? ""
                                        }
                                        key={
                                            "a" +
                                            (choices?.appointments.length ?? 0)
                                        }
                                    >
                                        <option value="">—</option>
                                        {(choices?.appointments ?? []).map(
                                            (x) => (
                                                <option key={x.id} value={x.id}>
                                                    {x.appointment_no} ·{" "}
                                                    {utc(x.starts_at)} UTC
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </label>
                                <label>
                                    {t("Room")}
                                    <select
                                        className={field}
                                        name="room_id"
                                        defaultValue={record?.room_id ?? ""}
                                        key={"r" + (choices?.rooms.length ?? 0)}
                                    >
                                        <option value="">—</option>
                                        {(choices?.rooms ?? []).map((x) => (
                                            <option key={x.id} value={x.id}>
                                                {x.code} · {x.name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            </>
                        )}
                        {!planned && (
                            <p className="text-muted-foreground">
                                {t(
                                    "Only the clinical notes can change once a session has started.",
                                )}
                            </p>
                        )}
                        <label>
                            {t("Clinical notes")}
                            <textarea
                                name="clinical_notes"
                                dir="auto"
                                className={field}
                                rows={5}
                                maxLength={8000}
                                defaultValue={record?.clinical_notes ?? ""}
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
                            <Button disabled={busy || looking}>
                                {t("Save session")}
                            </Button>
                        </div>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

export default function TreatmentSessions({
    base,
    branchName,
    sessions: page,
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
            <Head title={t("Treatment sessions")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading
                    title={t("Treatment sessions")}
                    description={branchName}
                />
                {canCreate && (
                    <Button onClick={() => select(null)}>
                        {t("New treatment session")}
                    </Button>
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
                    {t("Search by patient number")}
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
                        name="dentist_id"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.dentist_id ?? ""}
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
                    <Input type="date" name="to" defaultValue={filters.to} />
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Sort by")}
                    <select
                        name="sort"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.sort ?? "created_at"}
                    >
                        <option value="created_at">{t("Created")}</option>
                        <option value="started_at">{t("Started")}</option>
                        <option value="dentist_id">{t("Dentist")}</option>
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
                    <p role="status">
                        {t(
                            busy
                                ? "Loading..."
                                : "No treatment sessions found.",
                        )}
                    </p>
                ) : (
                    <table
                        className="w-full text-start"
                        aria-label={t("Treatment sessions")}
                    >
                        <thead>
                            <tr className="border-b">
                                <th scope="col" className="p-3 text-start">
                                    {t("Patient number")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Dentist")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Started")} (UTC)
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Status")}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {page.data.map((row) => (
                                <tr
                                    className="border-b hover:bg-muted/40"
                                    key={row.id}
                                >
                                    <td className="p-3">
                                        <button
                                            type="button"
                                            className="cursor-pointer text-start underline underline-offset-2"
                                            onClick={() => select(row.id)}
                                            aria-haspopup="dialog"
                                        >
                                            <bdi>
                                                {row.patient_no ??
                                                    "#" + row.patient_id}
                                            </bdi>
                                        </button>
                                    </td>
                                    <td className="p-3">
                                        <bdi>
                                            {dentistName(
                                                row.dentist_id,
                                                dentists,
                                            )}
                                        </bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>
                                            {row.started_at
                                                ? utc(row.started_at)
                                                : "—"}
                                        </bdi>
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
            <nav
                className="flex flex-wrap items-center gap-4"
                aria-label={t("Pagination")}
            >
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={busy || page.current_page <= 1}
                    onClick={() =>
                        visit({ ...filters, page: page.current_page - 1 })
                    }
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
                    onClick={() =>
                        visit({ ...filters, page: page.current_page + 1 })
                    }
                >
                    {t("Next")}
                </Button>
            </nav>
            {selected !== undefined && (
                <SessionPanel
                    key={base + selected}
                    id={selected}
                    base={base}
                    dentists={dentists}
                    close={() => select(undefined)}
                    deny={() => {
                        select(undefined);
                        setDenied(true);
                    }}
                    refresh={() => router.reload({ only: ["sessions"] })}
                />
            )}
        </main>
    );
}
