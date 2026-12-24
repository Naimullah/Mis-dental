import { Head, router } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import Heading from "@/components/heading";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export const states = {
    provisional: "Provisional",
    confirmed: "Confirmed",
    resolved: "Resolved",
    entered_in_error: "Entered in error",
};
type Status = keyof typeof states;
export type Row = {
    id: number;
    examination_id: number | null;
    patient_id: number;
    patient_no: string | null;
    dentist_id: number;
    tooth_id: number | null;
    status: Status;
    created_at: string;
};
type Detail = Row & {
    diagnosis_code: string;
    diagnosis_text: string;
    code_name: string | null;
    authored_locale_code: string | null;
    events: { id: number; from_status: Status | null; to_status: Status; occurred_at: string }[];
    abilities: { confirm: boolean; resolve: boolean; void: boolean };
};
type Tooth = { id: number; tooth_code: string; tooth_name: string };
type Dentist = { id: number; first_name: string; last_name: string };
type Choices = {
    patients: { id: number; patient_no: string }[];
    examinations: { id: number; status: string; examined_at: string }[];
    dentists: Dentist[];
    teeth: Tooth[];
    codes: { code: string; english_name: string }[];
    languages: string[];
};
export type Props = {
    base: string;
    branchName: string;
    diagnoses: Paginated<Row>;
    canCreate: boolean;
    teeth: Tooth[];
    dentists: Dentist[];
    filters: Record<string, string | number>;
};
const field = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const utc = (value: string) => value.slice(0, 19).replace("T", " ");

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
                    .join(" ") || "Check the diagnosis fields.",
            );
        }
        throw new Error("Could not complete the diagnosis request.");
    }
    return response.json();
}

function toothLabel(id: number | null, teeth: Tooth[], whole: string) {
    if (id === null) return whole;
    const tooth = teeth.find((item) => item.id === id);
    return tooth ? tooth.tooth_code + " · " + tooth.tooth_name : "#" + id;
}

const dentistName = (id: number, dentists: Dentist[]) => {
    const d = dentists.find((item) => item.id === id);
    return d ? d.first_name + " " + d.last_name : "#" + id;
};

function DiagnosisPanel({
    base,
    teeth,
    dentists,
    id,
    refresh,
    close,
    deny,
}: { id: number | null; refresh: () => void; close: () => void; deny: () => void } & Pick<
    Props,
    "base" | "teeth" | "dentists"
>) {
    const { t, direction } = useTrans();
    const [record, setRecord] = useState<Detail | null>(null);
    const [busy, setBusy] = useState(id !== null);
    const [error, setError] = useState("");
    const [term, setTerm] = useState("");
    const [patientId, setPatientId] = useState("");
    const [choices, setChoices] = useState<Choices | null>(null);
    const [exams, setExams] = useState<Choices["examinations"]>([]);
    const [looking, setLooking] = useState(false);
    const active = useRef(true);
    function fail(e: unknown) {
        if (!active.current || (e instanceof DOMException && e.name === "AbortError")) return;
        if (e instanceof Error && e.message === "Access denied") {
            deny();
            return;
        }
        setError(t(e instanceof Error ? e.message : "Could not complete the diagnosis request."));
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
    useEffect(() => {
        if (id !== null) return;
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
    }, [id, term, base]);
    useEffect(() => {
        setExams([]);
        if (id !== null || !patientId) return;
        const controller = new AbortController();
        api<Choices>(
            base + "/options?patient_id=" + encodeURIComponent(patientId),
            "GET",
            undefined,
            controller.signal,
        )
            .then((c) => setExams(c.examinations))
            .catch(fail);
        return () => controller.abort();
    }, [id, patientId, base]);
    async function submit(
        action: "create" | "confirm" | "resolve" | "void",
        form?: HTMLFormElement,
    ) {
        if (busy) return;
        if (
            action === "void" &&
            !window.confirm(
                t(
                    "Mark this diagnosis as entered in error? This cannot be undone and it stays in the record.",
                ),
            )
        )
            return;
        setBusy(true);
        setError("");
        const values: Record<string, FormDataEntryValue> = form
            ? Object.fromEntries(new FormData(form))
            : {};
        for (const key of ["examination_id", "tooth_id", "authored_locale_code"])
            if (values[key] === "") delete values[key];
        try {
            const saved = await api<{ id: number }>(
                action === "create" ? base : base + "/" + record?.id + "/" + action,
                action === "create" ? "POST" : "PATCH",
                action === "create" ? values : undefined,
            );
            if (!active.current) return;
            refresh();
            setRecord(await api<Detail>(base + "/" + saved.id));
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    const usable = choices?.codes ?? [];
    const mine = choices?.dentists ?? [];
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) close();
            }}
        >
            <DialogContent dir={direction} className="max-h-[92dvh] overflow-y-auto sm:max-w-xl">
                <DialogTitle>
                    {t(!record && id === null ? "New diagnosis" : "Diagnosis details")}
                </DialogTitle>
                <DialogDescription>
                    {record ? (
                        <>
                            <bdi>{record.patient_no}</bdi> · {t(states[record.status])} ·{" "}
                            <bdi>{utc(record.created_at)} UTC</bdi>
                        </>
                    ) : (
                        t("Record a diagnosis as the diagnosing dentist.")
                    )}
                </DialogDescription>
                {busy && <p role="status">{t("Loading...")}</p>}
                {error && (
                    <p role="alert" className="text-destructive wrap-anywhere">
                        {error}
                    </p>
                )}
                {record && (
                    <>
                        <dl className="grid gap-2 text-sm">
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Tooth")}</dt>
                                <dd>
                                    <bdi>
                                        {toothLabel(record.tooth_id, teeth, t("Whole mouth"))}
                                    </bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Dentist")}</dt>
                                <dd>
                                    <bdi>{dentistName(record.dentist_id, dentists)}</bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    {t("Diagnosis code")}
                                </dt>
                                <dd>
                                    <bdi>{record.code_name ?? record.diagnosis_code}</bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    {t("Diagnosis text")}
                                </dt>
                                <dd dir="auto" className="whitespace-pre-wrap wrap-anywhere">
                                    {record.diagnosis_text}
                                </dd>
                            </div>
                            {record.authored_locale_code && (
                                <div>
                                    <dt className="text-xs text-muted-foreground">
                                        {t("Language of the text")}
                                    </dt>
                                    <dd>
                                        <bdi>{record.authored_locale_code}</bdi>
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
                        <div className="flex flex-wrap justify-end gap-2">
                            {record.abilities.confirm && (
                                <Button disabled={busy} onClick={() => submit("confirm")}>
                                    {t("Confirm")}
                                </Button>
                            )}
                            {record.abilities.resolve && (
                                <Button
                                    disabled={busy}
                                    variant="outline"
                                    onClick={() => submit("resolve")}
                                >
                                    {t("Resolve")}
                                </Button>
                            )}
                            {record.abilities.void && (
                                <Button
                                    disabled={busy}
                                    variant="destructive"
                                    onClick={() => submit("void")}
                                >
                                    {t("Mark as entered in error")}
                                </Button>
                            )}
                        </div>
                    </>
                )}
                {!record && id === null && (
                    <form
                        className="grid min-w-0 gap-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void submit("create", e.currentTarget);
                        }}
                    >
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
                        {!looking && !choices?.patients.length && <p>{t("No patients found.")}</p>}
                        <label>
                            {t("Examination")}
                            <select className={field} name="examination_id" defaultValue="">
                                <option value="">—</option>
                                {exams.map((x) => (
                                    <option key={x.id} value={x.id}>
                                        {utc(x.examined_at)} UTC
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label>
                            {t("Dentist")}
                            <select className={field} required name="dentist_id" defaultValue="">
                                <option value="">—</option>
                                {mine.map((x) => (
                                    <option key={x.id} value={x.id}>
                                        {x.first_name} {x.last_name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {choices && !mine.length && (
                            <p>{t("Only the diagnosing dentist can record a diagnosis.")}</p>
                        )}
                        <label>
                            {t("Tooth")}
                            <select className={field} name="tooth_id" defaultValue="">
                                <option value="">{t("Whole mouth")}</option>
                                {(choices?.teeth ?? []).map((x) => (
                                    <option key={x.id} value={x.id}>
                                        {x.tooth_code} · {x.tooth_name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label>
                            {t("Diagnosis code")}
                            <select
                                className={field}
                                required
                                name="diagnosis_code"
                                defaultValue=""
                            >
                                <option value="">—</option>
                                {usable.map((x) => (
                                    <option key={x.code} value={x.code}>
                                        {x.english_name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {choices && !usable.length && (
                            <p>{t("No reviewed diagnosis codes are available yet.")}</p>
                        )}
                        <label>
                            {t("Diagnosis text")}
                            <textarea
                                name="diagnosis_text"
                                dir="auto"
                                required
                                className={field}
                                rows={5}
                                maxLength={2000}
                            />
                        </label>
                        <label>
                            {t("Language of the text")}
                            <select className={field} name="authored_locale_code" defaultValue="">
                                <option value="">—</option>
                                {(choices?.languages ?? []).map((x) => (
                                    <option key={x} value={x}>
                                        {x}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button type="button" variant="outline" disabled={busy} onClick={close}>
                                {t("Cancel")}
                            </Button>
                            <Button disabled={busy || looking}>{t("Save diagnosis")}</Button>
                        </div>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

export default function Diagnoses({
    base,
    branchName,
    diagnoses: page,
    filters,
    teeth,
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
            <Head title={t("Diagnoses")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Diagnoses")} description={branchName} />
                {canCreate && <Button onClick={() => select(null)}>{t("New diagnosis")}</Button>}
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
                    {t("Tooth")}
                    <select
                        name="tooth_id"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.tooth_id ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {teeth.map((x) => (
                            <option key={x.id} value={x.id}>
                                {x.tooth_code} · {x.tooth_name}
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
                    {t("From")} (UTC)
                    <Input type="date" name="from" defaultValue={filters.from} />
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("To")} (UTC)
                    <Input type="date" name="to" defaultValue={filters.to} />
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
                    {t("Sort by")}
                    <select
                        name="sort"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.sort ?? "created_at"}
                    >
                        <option value="created_at">{t("Recorded at")}</option>
                        <option value="tooth_id">{t("Tooth")}</option>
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
                    <p role="status">{t(busy ? "Loading..." : "No diagnoses found.")}</p>
                ) : (
                    <table className="w-full text-start" aria-label={t("Diagnoses")}>
                        <thead>
                            <tr className="border-b">
                                <th scope="col" className="p-3 text-start">
                                    {t("Patient number")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Tooth")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Dentist")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Recorded at")}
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
                                            {toothLabel(row.tooth_id, teeth, t("Whole mouth"))}
                                        </bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{dentistName(row.dentist_id, dentists)}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{utc(row.created_at)}</bdi> UTC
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
                <DiagnosisPanel
                    key={base + selected}
                    id={selected}
                    base={base}
                    teeth={teeth}
                    dentists={dentists}
                    close={() => select(undefined)}
                    deny={() => {
                        select(undefined);
                        setDenied(true);
                    }}
                    refresh={() => router.reload({ only: ["diagnoses"] })}
                />
            )}
        </main>
    );
}
