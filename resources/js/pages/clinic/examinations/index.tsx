import { Head, router } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import Heading from "@/components/heading";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const states = { draft: "Draft", signed: "Signed", amended: "Amended" };
type Status = keyof typeof states;
type Row = {
    id: number;
    patient_id: number;
    patient_no: string;
    dentist_id: number;
    appointment_id: number | null;
    examined_at: string;
    status: Status;
};
type Notes = { chief_complaint: string; clinical_notes: string };
type Detail = Row &
    Notes & {
        authored_locale_code: string | null;
        signed_at: string | null;
        abilities: { sign: boolean; amend: boolean; update: boolean };
        versions: (Notes & { version_no: number; saved_at: string; status: Status })[];
    };
type Props = {
    base: string;
    branchName: string;
    examinations: Paginated<Row>;
    canCreate: boolean;
    dentists: { id: number; first_name: string; last_name: string; available: number }[];
    noteLanguages: string[];
    filters: Record<string, string | number>;
};
type Choice = { id: number; patient_no: string };
type Appointment = { id: number; appointment_no: string; starts_at: string };
const field = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const utc = (value: string) => value.slice(0, 19).replace("T", " ");
const nameOf = (d: Props["dentists"][number]) => d.first_name + " " + d.last_name;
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
                    .join(" ") || "Check the examination fields.",
            );
        }
        throw new Error("Could not complete the examination request.");
    }
    return response.json();
}
function NoteText({ value }: { value: Notes }) {
    const { t } = useTrans();
    return (
        <dl className="space-y-2">
            {(["chief_complaint", "clinical_notes"] as const).map((key) => (
                <div key={key}>
                    <dt className="text-xs text-muted-foreground">
                        {t(key === "chief_complaint" ? "Chief complaint" : "Clinical notes")}
                    </dt>
                    <dd dir="auto" className="whitespace-pre-wrap wrap-anywhere">
                        {value[key]}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function ExamPanel({
    base,
    dentists,
    noteLanguages,
    id,
    refresh,
    close,
    deny,
}: { id: number | null; refresh: () => void; close: () => void; deny: () => void } & Pick<
    Props,
    "base" | "dentists" | "noteLanguages"
>) {
    const { t, direction } = useTrans();
    const [record, setRecord] = useState<Detail | null>(null);
    const [mode, setMode] = useState<"read" | "draft" | "amend">(id === null ? "draft" : "read");
    const [busy, setBusy] = useState(id !== null);
    const [error, setError] = useState("");
    const [term, setTerm] = useState("");
    const [patient, setPatient] = useState("");
    const [patients, setPatients] = useState<Choice[]>([]);
    const [appointments, setAppointments] = useState<Appointment[]>([]);
    const [looking, setLooking] = useState(false);
    const active = useRef(true);
    function fail(e: unknown) {
        if (!active.current || (e instanceof DOMException && e.name === "AbortError")) return;
        if (e instanceof Error && e.message === "Access denied") {
            deny();
            return;
        }
        setError(t(e instanceof Error ? e.message : "Could not complete the examination request."));
    }
    useEffect(() => {
        active.current = true;
        const controller = new AbortController();
        if (id !== null)
            api<Detail>(base + "/" + id, "GET", undefined, controller.signal)
                .then((row) => {
                    setRecord(row);
                    setPatient(String(row.patient_id));
                })
                .catch(fail)
                .finally(() => {
                    if (!controller.signal.aborted) setBusy(false);
                });
        return () => {
            active.current = false;
            controller.abort();
        };
    }, [id, base]);
    useEffect(() => {
        if (mode !== "draft") return;
        const controller = new AbortController();
        setLooking(true);
        const timer = setTimeout(() => {
            const query = patient ? "patient_id=" + patient : "q=" + encodeURIComponent(term);
            const request = patient
                ? api<Appointment[]>(
                      base + "/options?" + query,
                      "GET",
                      undefined,
                      controller.signal,
                  ).then(setAppointments)
                : api<Choice[]>(
                      base + "/options?" + query,
                      "GET",
                      undefined,
                      controller.signal,
                  ).then(setPatients);
            request.catch(fail).finally(() => {
                if (!controller.signal.aborted) setLooking(false);
            });
        }, 150);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [patient, mode, term, base]);
    async function submit(action: "draft" | "amend" | "sign", form?: HTMLFormElement) {
        if (busy) return;
        if (
            action === "sign" &&
            !window.confirm(t("Sign this examination? The original notes will be retained."))
        )
            return;
        setBusy(true);
        setError("");
        const values = form ? Object.fromEntries(new FormData(form)) : undefined;
        if (values && action === "draft")
            values.examined_at = utc(String(values.examined_at).padEnd(19, ":00"));
        const target = record?.id ?? id;
        const path =
            base + (target === null ? "" : "/" + target) + (action === "draft" ? "" : "/" + action);
        try {
            const saved = await api<{ id: number }>(
                path,
                action === "draft" ? (target === null ? "POST" : "PUT") : "PATCH",
                values ?? {},
            );
            if (!active.current) return;
            refresh();
            const row = await api<Detail>(base + "/" + saved.id);
            if (!active.current) return;
            setRecord(row);
            setPatient(String(row.patient_id));
            setMode("read");
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    const dentist = dentists.find((d) => d.id === record?.dentist_id);
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) close();
            }}
        >
            <DialogContent dir={direction} className="max-h-[92dvh] overflow-y-auto sm:max-w-2xl">
                <DialogTitle>
                    {t(
                        mode === "amend"
                            ? "Amend examination"
                            : !record && id === null
                              ? "New examination"
                              : "Examination details",
                    )}
                </DialogTitle>
                <DialogDescription>
                    {record ? (
                        <>
                            <bdi>{record.patient_no}</bdi> · {t(states[record.status])} ·{" "}
                            <bdi>{utc(record.examined_at)} UTC</bdi>
                        </>
                    ) : (
                        t("Enter the examination time in UTC.")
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
                        <div className="flex flex-wrap gap-3 text-sm">
                            <span>
                                {t("Dentist")}{" "}
                                <bdi>{dentist ? nameOf(dentist) : record.dentist_id}</bdi>
                            </span>
                            {record.appointment_id && (
                                <span>
                                    {t("Appointment")} #{record.appointment_id}
                                </span>
                            )}
                            {record.authored_locale_code && (
                                <bdi>{record.authored_locale_code}</bdi>
                            )}
                        </div>
                        <NoteText value={record} />
                        {record.signed_at && (
                            <p className="text-sm">
                                {t("Signed")} · <bdi>{utc(record.signed_at)} UTC</bdi>
                            </p>
                        )}
                        {record.versions.length > 0 && (
                            <section className="space-y-2 border-t pt-3">
                                <h3 className="font-semibold">{t("Note history")}</h3>
                                {record.versions.map((v) => (
                                    <details className="rounded-md border p-3" key={v.version_no}>
                                        <summary className="cursor-pointer text-sm">
                                            #{v.version_no} · {t(states[v.status])} ·{" "}
                                            <bdi>{utc(v.saved_at)} UTC</bdi>
                                        </summary>
                                        <NoteText value={v} />
                                    </details>
                                ))}
                            </section>
                        )}
                        <div className="flex flex-wrap justify-end gap-2">
                            {record.abilities.update && (
                                <Button
                                    disabled={busy}
                                    variant="outline"
                                    onClick={() => setMode("draft")}
                                >
                                    {t("Edit draft")}
                                </Button>
                            )}
                            {record.abilities.sign && (
                                <Button disabled={busy} onClick={() => submit("sign")}>
                                    {t("Sign")}
                                </Button>
                            )}
                            {record.abilities.amend && (
                                <Button disabled={busy} onClick={() => setMode("amend")}>
                                    {t("Amend")}
                                </Button>
                            )}
                        </div>
                    </>
                )}
                {mode !== "read" && (
                    <form
                        className="grid min-w-0 gap-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void submit(mode, e.currentTarget);
                        }}
                    >
                        {mode === "draft" && (
                            <>
                                {!record && (
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <label>
                                            {t("Search by patient number")}
                                            <input
                                                type="search"
                                                className={field}
                                                value={term}
                                                maxLength={100}
                                                onChange={(e) => {
                                                    setTerm(e.target.value);
                                                    setPatient("");
                                                    setPatients([]);
                                                    setAppointments([]);
                                                }}
                                            />
                                        </label>
                                        <label>
                                            {t("Patient")}
                                            <select
                                                className={field}
                                                required
                                                value={patient}
                                                name="patient_id"
                                                onChange={(e) => {
                                                    setPatient(e.target.value);
                                                    setAppointments([]);
                                                }}
                                            >
                                                <option value="">—</option>
                                                {patients.map((p) => (
                                                    <option key={p.id} value={p.id}>
                                                        {p.patient_no}
                                                    </option>
                                                ))}
                                            </select>
                                        </label>
                                        {!looking && !patients.length && (
                                            <p>{t("No patients found.")}</p>
                                        )}
                                    </div>
                                )}
                                {looking && <p role="status">{t("Loading...")}</p>}
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <label>
                                        {t("Dentist")}
                                        <select
                                            required
                                            className={field}
                                            name="dentist_id"
                                            defaultValue={record?.dentist_id ?? ""}
                                        >
                                            <option value="">—</option>
                                            {dentists
                                                .filter(
                                                    (d) =>
                                                        d.available || d.id === record?.dentist_id,
                                                )
                                                .map((d) => (
                                                    <option key={d.id} value={d.id}>
                                                        {nameOf(d)}
                                                    </option>
                                                ))}
                                        </select>
                                    </label>
                                    <label>
                                        {t("Appointment")}
                                        <select
                                            key={patient}
                                            className={field}
                                            name="appointment_id"
                                            defaultValue={record?.appointment_id ?? ""}
                                        >
                                            <option value="">{t("No appointment")}</option>
                                            {record?.appointment_id && (
                                                <option value={record.appointment_id}>
                                                    #{record.appointment_id}
                                                </option>
                                            )}
                                            {appointments.map((a) => (
                                                <option key={a.id} value={a.id}>
                                                    {a.appointment_no} · {a.starts_at} UTC
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                    <label>
                                        {t("Examined at")} (UTC)
                                        <input
                                            className={field}
                                            type="datetime-local"
                                            required
                                            step="1"
                                            name="examined_at"
                                            defaultValue={(
                                                record?.examined_at ?? new Date().toISOString()
                                            ).slice(0, 19)}
                                        />
                                    </label>
                                    <label>
                                        {t("Note language")}
                                        <select
                                            name="authored_locale_code"
                                            className={field}
                                            defaultValue={record?.authored_locale_code ?? ""}
                                        >
                                            <option value="">—</option>
                                            {noteLanguages.map((c) => (
                                                <option key={c}>{c}</option>
                                            ))}
                                        </select>
                                    </label>
                                </div>
                            </>
                        )}
                        <label>
                            {t("Chief complaint")}
                            <textarea
                                name="chief_complaint"
                                dir="auto"
                                className={field}
                                required
                                maxLength={2000}
                                defaultValue={record?.chief_complaint}
                            />
                        </label>
                        <label>
                            {t("Clinical notes")}
                            <textarea
                                name="clinical_notes"
                                dir="auto"
                                className={field}
                                required
                                rows={5}
                                maxLength={8000}
                                defaultValue={record?.clinical_notes}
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
                                {t(mode === "draft" ? "Save draft" : "Save amendment")}
                            </Button>
                        </div>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

export default function Examinations({
    base,
    branchName,
    examinations: page,
    filters,
    dentists,
    noteLanguages,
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
    const dentistNames = new Map(dentists.map((d) => [d.id, nameOf(d)]));
    return (
        <main dir={direction} className="module-index">
            <Head title={t("Examinations")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Examinations")} description={branchName} />
                {canCreate && <Button onClick={() => select(null)}>{t("New examination")}</Button>}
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
                        {dentists.map((d) => (
                            <option key={d.id} value={d.id}>
                                {nameOf(d)}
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
                    <Input type="date" name="from" defaultValue={filters.from} />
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
                        defaultValue={filters.sort ?? "examined_at"}
                    >
                        <option value="examined_at">{t("Examined at")}</option>
                        <option value="status">{t("Status")}</option>
                        <option value="dentist_id">{t("Dentist")}</option>
                        <option value="patient_id">{t("Patient")}</option>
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
                    <p role="status">{t(busy ? "Loading..." : "No examinations found.")}</p>
                ) : (
                    <table className="w-full text-start" aria-label={t("Examinations")}>
                        <thead>
                            <tr className="border-b">
                                <th scope="col" className="p-3 text-start">
                                    {t("Patient number")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Dentist")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Examined at")}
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
                                            <bdi>{row.patient_no ?? "#" + row.patient_id}</bdi>
                                        </button>
                                    </td>
                                    <td className="p-3">
                                        <bdi>
                                            {dentistNames.get(row.dentist_id) ??
                                                "#" + row.dentist_id}
                                        </bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{utc(row.examined_at)}</bdi> UTC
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
                    {t("Page :page of :pages", { page: page.current_page, pages: page.last_page })}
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
                <ExamPanel
                    key={base + selected}
                    id={selected}
                    base={base}
                    dentists={dentists}
                    noteLanguages={noteLanguages}
                    close={() => select(undefined)}
                    deny={() => {
                        select(undefined);
                        setDenied(true);
                    }}
                    refresh={() => router.reload({ only: ["examinations"] })}
                />
            )}
        </main>
    );
}
