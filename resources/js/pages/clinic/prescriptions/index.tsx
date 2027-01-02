import { Head, router } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";
import { api, message } from "./api";
import PrescriptionItems from "./items";
import SafetyReviews from "./safety-reviews";
import { printPrescription, type Issued } from "./print-prescription";

const states = { draft: "Draft", signed: "Signed", cancelled: "Cancelled" };
const reasons = { duplicate: "Duplicate", entered_in_error: "Entered in error", replaced: "Replaced", no_longer_needed: "No longer needed" };
const field = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const unavailable = "Signing and printing require verified prescription items and a safety review.";
type Row = {
    id: number;
    prescription_no: string;
    patient_id: number;
    patient_no: string;
    dentist_id: number;
    prescribed_at: string;
    status: keyof typeof states;
};
type Details = Omit<Row, "patient_no"> & {
    examination_id: number | null;
    session_id: number | null;
    notes: string | null;
    authored_locale_code: string | null;
    signed_by: number | null;
    signed_at: string | null;
    version: string;
    editable: boolean;
    prescriber: boolean;
    canSign: boolean;
    readyToSign: boolean;
};
type Context = {
    base: string;
    medicineLookup?: string | null;
    can: Record<string, boolean>;
    dentists: { id: number; first_name: string; last_name: string }[];
    languages: string[];
    evidenceAvailable: boolean;
};
type Props = Context & {
    branchName: string;
    prescriptions: Paginated<Row>;
    filters: Record<string, string>;
};
type Source = { id: number; time: string | null; status: string };
type Choices = Partial<Record<"examination" | "session", Source[]>>;
type Patient = { id: number; patient_no: string };

function DraftForm({ base, languages, can, dentists, detail, busy, save }: Context & {
    detail?: Details;
    busy: boolean;
    save: (data: object) => void;
}) {
    const { t } = useTrans();
    const [search, setSearch] = useState("");
    const [patients, setPatients] = useState<Patient[]>([]);
    const [patient, setPatient] = useState(String(detail?.patient_id ?? ""));
    const [dentist, setDentist] = useState(String(detail?.dentist_id ?? ""));
    const [choices, setChoices] = useState<Choices>({});
    const [error, setError] = useState("");
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        const controller = new AbortController();
        const signal = controller.signal;
        setChoices({});
        setError("");
        const findPatient = !detail && !patient;
        const findSource = patient && dentist && (can.examination || can.session);
        setLoading(Boolean(findPatient || findSource));
        if (!findPatient && !findSource) return;
        const timer = setTimeout(async () => {
            try {
                if (findPatient) {
                    const result = await api<Patient[]>(base + "/options?q=" + encodeURIComponent(search), "GET", undefined, signal);
                    if (!signal.aborted) setPatients(result);
                } else {
                    const result = await api<Choices>(base + "/options?patient_id=" + patient + "&dentist_id=" + dentist, "GET", undefined, signal);
                    if (!signal.aborted) setChoices(result);
                }
            } catch (e) {
                if (!signal.aborted) setError(message(e));
            } finally {
                if (!signal.aborted) setLoading(false);
            }
        }, findPatient ? 200 : 0);
        return () => { controller.abort(); clearTimeout(timer); };
    }, [base, patient, dentist, detail, search, can.examination, can.session]);

    return (
        <form autoComplete="off" onSubmit={(e) => {
            e.preventDefault();
            if (loading || error || busy) return;
            const form = new FormData(e.currentTarget);
            const time = String(form.get("prescribed_at")).replace("T", " ");
            const data = Object.fromEntries(form);
            save({ ...data, prescribed_at: time.length === 16 ? time + ":00" : time, ...(detail ? { version: detail.version } : {}) });
        }}>
            <fieldset disabled={busy} className="grid min-w-0 gap-4 text-sm sm:grid-cols-2">
                {!detail && <>
                    <label className="sm:col-span-2">{t("Prescription number")}
                        <Input autoFocus required name="prescription_no" maxLength={40} dir="ltr" className="mt-1 uppercase" />
                    </label>
                    <label>{t("Find patient by number")}
                        <Input type="search" value={search} maxLength={40} className="mt-1" onChange={(e) => {
                            setSearch(e.target.value); setPatient(""); setPatients([]);
                        }} />
                    </label>
                    <label>{t("Patient")}
                        <select name="patient_id" required className={field} value={patient} onChange={(e) => setPatient(e.target.value)}>
                            <option value="">{t("Select a patient")}</option>
                            {patients.map((p) => <option value={p.id} key={p.id}>{p.patient_no}</option>)}
                        </select>
                        {!patient && !loading && !patients.length && !error && <span role="status">{t("No patients found.")}</span>}
                    </label>
                </>}
                <label>{t("Prescriber")}
                    <select className={field} name="dentist_id" required value={dentist} onChange={(e) => setDentist(e.target.value)}>
                        <option value="">{t("Select a dentist")}</option>
                        {dentists.map((d) => <option key={d.id} value={d.id}>{d.first_name} {d.last_name} (#{d.id})</option>)}
                    </select>
                </label>
                <label>{t("Prescribed at")} (UTC)
                    <Input className="mt-1" name="prescribed_at" type="datetime-local" step="1" required
                        defaultValue={detail?.prescribed_at.replace(" ", "T") ?? new Date().toISOString().slice(0, 19)} />
                </label>
                {(["examination", "session"] as const).map((kind) => {
                    const selected = detail?.[kind === "session" ? "session_id" : "examination_id"];
                    const sources = choices[kind];
                    if (!can[kind] || !sources) return null;
                    const keep = selected && sources.some((source) => source.id === selected);
                    return (
                        <label key={kind + dentist + patient}>{t(kind === "session" ? "Treatment session" : "Examination")}
                            <select className={field} name={kind + "_id"} defaultValue={keep ? selected : ""}>
                                <option value="">{t("None")}</option>
                                {sources.map((source) => <option key={source.id} value={source.id}>#{source.id} {source.time && source.time + " UTC"}</option>)}
                            </select>
                            {selected && !keep && <span>{t("The previous link is unavailable. Check before saving.")}</span>}
                        </label>
                    );
                })}
                <label className="sm:col-span-2">{t("Authored language")}
                    <select name="authored_locale_code" className={field} defaultValue={detail?.authored_locale_code ?? ""}>
                        <option value="">{t("None")}</option>
                        {languages.map((code) => <option key={code}>{code}</option>)}
                    </select>
                </label>
                <label className="sm:col-span-2">{t("Internal notes")}
                    <textarea dir="auto" maxLength={5000} className={field} rows={3} name="notes" defaultValue={detail?.notes ?? ""} />
                </label>
                {loading && <p role="status">{t("Loading…")}</p>}
                {error && <p role="alert" className="text-destructive sm:col-span-2">{t(error)}</p>}
                <Button type="submit" className="sm:col-span-2" disabled={loading || !!error}>{t(detail ? "Save draft" : "Create draft")}</Button>
            </fieldset>
        </form>
    );
}

function Workflow({ row, close, ...context }: Context & { row: Row | null; close: () => void }) {
    const { t, direction } = useTrans();
    const { base, can, evidenceAvailable } = context;
    const [detail, setDetail] = useState<Details>();
    const [edit, setEdit] = useState(false);
    const [panel, setPanel] = useState<"items" | "safety-reviews">();
    const [cancel, setCancel] = useState(false);
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);
    const lock = useRef(false);
    const path = row ? base + "/" + row.id : base;
    useEffect(() => {
        if (!row || panel) return;
        const controller = new AbortController();
        api<Details>(path, "GET", undefined, controller.signal)
            .then((result) => { if (!controller.signal.aborted) setDetail(result); })
            .catch((e) => { if (!controller.signal.aborted) setError(message(e)); });
        return () => controller.abort();
    }, [path, row, panel]);

    async function perform(action: string, data: object) {
        if (lock.current) return;
        lock.current = true;
        setBusy(true);
        setError("");
        try {
            if (action === "print") {
                const payload = await api<Issued>(path + "/print", "POST", data);
                printPrescription(payload, t, direction);
                return;
            }
            await api(path + (action ? "/" + action : ""), action ? "PATCH" : row ? "PUT" : "POST", data);
            close();
            router.reload();
        } catch (e) {
            const reason = message(e);
            if (reason === "Access denied") {
                setDetail(undefined);
                setEdit(false);
            }
            setError(reason);
        } finally {
            lock.current = false;
            setBusy(false);
        }
    }

    const draft = detail?.status === "draft";
    const cancelAction = draft ? "cancel-draft" : "cancel-signed";
    const label = draft ? "Cancel draft" : "Cancel signed prescription";
    return (
        <Dialog open onOpenChange={(open) => { if (!open && !busy) close(); }}>
            <DialogContent dir={direction} className="max-h-[92dvh] overflow-y-auto print:hidden sm:max-w-2xl">
                <DialogTitle>{row ? <bdi>{row.prescription_no}</bdi> : t("New prescription")}</DialogTitle>
                <DialogDescription>
                    {row ? <>{t("Patient")} <bdi>{row.patient_no}</bdi> · {t(states[detail?.status ?? row.status])}</> : t("Save a draft for this branch.")}
                </DialogDescription>
                {error && <p role="alert" className="text-destructive">{t(error)}</p>}
                {(busy || (row && !panel && !error && !detail)) && <p role="status">{t("Loading…")}</p>}
                {panel === "items" && <PrescriptionItems medicineLookup={context.medicineLookup} path={path + "/items"} close={() => setPanel(undefined)} />}
                {panel === "safety-reviews" && <SafetyReviews medicineLookup={context.medicineLookup} path={path + "/safety-reviews"} close={() => setPanel(undefined)} />}
                {error !== "Access denied" && (!row || (edit && detail)) &&
                    <DraftForm {...context} detail={detail} busy={busy} save={(data) => perform("", data)} />}
                {detail && !edit && !panel && <>
                    <dl className="grid gap-3 text-sm sm:grid-cols-2">
                        {[
                            [t("Prescriber"), "#" + detail.dentist_id],
                            [t("Prescribed at"), detail.prescribed_at + " UTC"],
                            [t("Examination"), detail.examination_id && "#" + detail.examination_id],
                            [t("Treatment session"), detail.session_id && "#" + detail.session_id],
                            [t("Authored language"), detail.authored_locale_code],
                            [t("Signed by"), detail.signed_by && "#" + detail.signed_by],
                            [t("Signed at"), detail.signed_at && detail.signed_at + " UTC"],
                        ].map(([label, value]) => value && <div key={label}>
                            <dt className="text-muted-foreground">{label}</dt><dd><bdi>{value}</bdi></dd>
                        </div>)}
                        {detail.notes && <div className="sm:col-span-2"><dt className="text-muted-foreground">{t("Internal notes")}</dt>
                            <dd dir="auto" className="whitespace-pre-wrap wrap-anywhere">{detail.notes}</dd></div>}
                    </dl>
                    {detail.status !== "cancelled" && !evidenceAvailable && <p className="rounded-md bg-muted p-3 text-sm">{t(unavailable)}</p>}
                    {draft && detail.canSign && evidenceAvailable && !detail.readyToSign &&
                        <p className="rounded-md bg-muted p-3 text-sm">{t("Verified items and a current safety review are required.")}</p>}
                    {cancel ? (
                        <form className="space-y-3" onSubmit={(e) => {
                            e.preventDefault();
                            perform(cancelAction, { version: detail.version, reason: new FormData(e.currentTarget).get("reason") });
                        }}>
                            <label>{t("Cancellation reason")}
                                <select className={field} name="reason" required defaultValue="">
                                    <option value="">{t("Select a cancellation reason.")}</option>
                                    {Object.entries(reasons).map(([key, text]) => <option key={key} value={key}>{t(text)}</option>)}
                                </select>
                            </label>
                            <div className="flex flex-wrap gap-2">
                                <Button type="button" disabled={busy} variant="outline" onClick={() => setCancel(false)}>{t("Back")}</Button>
                                <Button type="submit" disabled={busy} variant="destructive">{t(label)}</Button>
                            </div>
                        </form>
                    ) : (
                        <div className="flex flex-wrap gap-2">
                            {can.items && <Button disabled={busy} variant="outline" onClick={() => {
                                setError("");
                                setDetail(undefined);
                                setPanel("items");
                            }}>{t("Prescription items")}</Button>}
                            {can.reviews && evidenceAvailable && <Button disabled={busy} variant="outline" onClick={() => {
                                setError("");
                                setDetail(undefined);
                                setPanel("safety-reviews");
                            }}>{t("Safety review")}</Button>}
                            {detail.editable && <Button disabled={busy} onClick={() => setEdit(true)}>{t("Edit draft")}</Button>}
                            {draft && detail.canSign && <Button disabled={busy || !evidenceAvailable || !detail.readyToSign}
                                onClick={() => perform("sign", { version: detail.version })}>{t("Sign prescription")}</Button>}
                            {detail.status === "signed" && can.print && <Button disabled={busy || !evidenceAvailable}
                                onClick={() => perform("print", { version: detail.version })}>{t("Print prescription")}</Button>}
                            {detail.status !== "cancelled" && can[cancelAction] && (draft || detail.prescriber) &&
                                <Button disabled={busy} variant="outline" onClick={() => setCancel(true)}>{t(label)}</Button>}
                        </div>
                    )}
                </>}
            </DialogContent>
        </Dialog>
    );
}

export default function Prescriptions({ branchName, prescriptions, filters, ...context }: Props) {
    const { t, direction } = useTrans();
    const [row, setRow] = useState<Row | null>();
    const [loading, setLoading] = useState(false);
    const [invalid, setInvalid] = useState(false);
    function visit(query: Record<string, string | number>) {
        setLoading(true);
        setInvalid(false);
        router.get(context.base, query, {
            preserveState: "errors",
            onError: () => setInvalid(true),
            onFinish: () => setLoading(false),
        });
    }

    return (
        <main className="module-index print:hidden" dir={direction} aria-busy={loading}>
            <Head title={t("Prescriptions")} />
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p className="text-sm text-muted-foreground">{branchName}</p>
                    <h1 className="text-2xl font-semibold">{t("Prescriptions")}</h1>
                </div>
                {context.can.create && <Button onClick={() => setRow(null)}>{t("New prescription")}</Button>}
            </header>
            {!context.evidenceAvailable && <p className="rounded-lg bg-muted p-3 text-sm">{t(unavailable)}</p>}
            <form className="grid min-w-0 gap-3 rounded-xl border p-4 text-sm sm:grid-cols-2 lg:grid-cols-4" onSubmit={(e) => {
                e.preventDefault();
                const data = new FormData(e.currentTarget);
                visit({ q: String(data.get("q")).trim(), status: String(data.get("status")), sort: String(data.get("sort")) });
            }}>
                <label>{t("Prescription or patient number")}
                    <Input name="q" maxLength={40} type="search" className="mt-1" defaultValue={filters.q ?? ""} />
                </label>
                <label>{t("Status")}
                    <select className={field} name="status" defaultValue={filters.status ?? ""}>
                        <option value="">{t("All statuses")}</option>
                        {Object.entries(states).map(([key, label]) => <option key={key} value={key}>{t(label)}</option>)}
                    </select>
                </label>
                <label>{t("Sort")}
                    <select className={field} name="sort" defaultValue={filters.sort ?? "newest"}>
                        <option value="newest">{t("Newest first")}</option>
                        <option value="oldest">{t("Oldest first")}</option>
                        <option value="number">{t("Prescription number")}</option>
                    </select>
                </label>
                <div className="flex flex-wrap items-end gap-2">
                    <Button disabled={loading}>{t("Search")}</Button>
                    <Button variant="outline" type="button" disabled={loading} onClick={() => visit({})}>{t("Reset")}</Button>
                </div>
            </form>
            {invalid && <p role="alert">{t("Check the prescription fields.")}</p>}
            {loading ? <p role="status">{t("Loading…")}</p> : prescriptions.data.length === 0 ?
                <p role="status" className="py-10 text-center text-muted-foreground">{t("No prescriptions found.")}</p> : (
                <section className="divide-y rounded-xl border">
                    {prescriptions.data.map((item) => {
                        const dentist = context.dentists.find((d) => d.id === item.dentist_id);
                        return (
                            <article key={item.id} className="grid items-center gap-3 p-4 text-sm wrap-anywhere sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_auto]">
                                <div><strong><bdi>{item.prescription_no}</bdi></strong>
                                    <div className="text-muted-foreground">{t("Patient")} <bdi>{item.patient_no}</bdi></div></div>
                                <div><bdi>{dentist ? dentist.first_name + " " + dentist.last_name : "#" + item.dentist_id}</bdi>
                                    <div className="text-muted-foreground"><bdi>{item.prescribed_at} UTC</bdi></div></div>
                                <span className="w-fit rounded-md bg-muted px-2 py-1 font-medium">{t(states[item.status])}</span>
                                {context.can.detail && <Button variant="outline" onClick={() => setRow(item)}>{t("View prescription")}</Button>}
                            </article>
                        );
                    })}
                </section>
            )}
            {(prescriptions.last_page > 1 || prescriptions.current_page > 1) && (
                <nav className="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button variant="outline" disabled={loading || prescriptions.current_page <= 1}
                        onClick={() => visit({ ...filters, page: Math.min(prescriptions.last_page, prescriptions.current_page - 1) })}>{t("Previous")}</Button>
                    {t("Page :page of :total", { page: prescriptions.current_page, total: prescriptions.last_page })}
                    <Button variant="outline" disabled={loading || prescriptions.current_page >= prescriptions.last_page}
                        onClick={() => visit({ ...filters, page: prescriptions.current_page + 1 })}>{t("Next")}</Button>
                </nav>
            )}
            {row !== undefined && <Workflow {...context} row={row} close={() => setRow(undefined)} />}
        </main>
    );
}
