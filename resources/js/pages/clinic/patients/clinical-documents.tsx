import { Head, Link } from "@inertiajs/react";
import { useRef, useState, type FormEvent } from "react";
import { TeethChooser, type ToothChoice } from "@/components/teeth-chooser";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

const types = {
    radiograph: "Radiograph", clinical_photo: "Clinical photo", lab_report: "Lab report",
    referral: "Referral", consent: "Consent", other: "Other",
};
const states = { active: "Active", superseded: "Superseded", entered_in_error: "Entered in error" };
const reasons = { duplicate: "Duplicate", wrong_file: "Wrong file", incorrect_details: "Incorrect details", updated_copy: "Updated copy" };
const actions = { upload: "Upload document", supersede: "Supersede", "mark-error": "Mark entered in error", teeth: "Add teeth" };
const field = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const button = "h-auto max-w-full whitespace-normal";
const size = 8;
type Row = {
    id: number;
    document_type: keyof typeof types;
    status: keyof typeof states;
    original_name: string;
    captured_at: string;
    created_at: string;
    mime_type: string;
    size_bytes: number;
    uploaded_by: number;
    content_locale_code: string | null;
    examination_id: number | null;
    session_id: number | null;
    teeth?: Tooth[];
};
type Tooth = Pick<ToothChoice, "tooth_name" | "display_code"> & { id: number };
type Listing = {
    documents: Row[];
    patientNo: string;
    can: Record<string, boolean>;
    languages: string[];
    teeth?: ToothChoice[];
    sources: Partial<Record<"examination_id" | "session_id", number[]>>;
};
type Props = { initial: Listing; path: string; profile: string };
type Action = { kind: keyof typeof actions; row?: Row };

async function request(url: string, method: string, body?: FormData | string) {
    const csrf = document.cookie.split("; ").find((cookie) => cookie.startsWith("XSRF-TOKEN="))?.slice(11);
    const response = await fetch(url, {
        method, body, cache: "no-store",
        headers: {
            Accept: "application/json", "X-XSRF-TOKEN": decodeURIComponent(csrf ?? ""),
            ...(typeof body === "string" ? { "Content-Type": "application/json" } : {}),
        },
    });
    if (response.redirected || [401, 403, 404, 419].includes(response.status)) throw new Error("Access denied");
    if (response.status === 413) throw new Error("The file exceeds the server upload limit.");
    if (response.status === 422) {
        const { errors } = await response.json();
        throw new Error((Object.values(errors ?? {}).flat()[0] as string) || "Check the clinical document fields.");
    }
    if (!response.ok) throw new Error("The document request failed.");
    return response;
}

export default function ClinicalDocuments({ initial, profile, path }: Props) {
    const { t, direction } = useTrans();
    const [data, setData] = useState(initial);
    const [action, setAction] = useState<Action>();
    const [query, setQuery] = useState("");
    const [status, setStatus] = useState("");
    const [type, setType] = useState("");
    const [sort, setSort] = useState("newest");
    const [page, setPage] = useState(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [notice, setNotice] = useState("");
    const [selected, setSelected] = useState<number[]>([]);
    const lock = useRef(false);
    const top = useRef<HTMLDivElement>(null);

    function open(next?: Action) {
        setAction(next);
        setSelected(next?.kind === "supersede" ? (next.row?.teeth ?? []).map((tooth) => tooth.id) : []);
        setError("");
        setNotice("");
        top.current?.scrollIntoView?.({ block: "start" });
    }

    async function run(work: () => Promise<void>) {
        if (lock.current) return;
        lock.current = true;
        setBusy(true);
        setError("");
        setNotice("");
        try {
            await work();
        } catch (e) {
            setError(e instanceof Error && !(e instanceof TypeError) ? e.message : "The document request failed.");
            top.current?.scrollIntoView?.({ block: "start" });
        } finally {
            lock.current = false;
            setBusy(false);
        }
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!action) return;
        const form = new FormData(event.currentTarget);
        const url = action.row ? path + "/" + action.row.id + "/" + action.kind : path;
        const mark = action.kind === "mark-error";
        const tag = action.kind === "teeth";
        if (tag && !selected.length) {
            setError("Choose teeth from the tooth list.");
            return;
        }
        form.delete("tooth");
        if (!mark && !tag) {
            const file = form.get("file");
            if (file instanceof File && file.size > 10485760) {
                setError("Choose a valid PDF, JPEG or PNG up to 10 MiB.");
                return;
            }
            const captured = String(form.get("captured_at")).replace("T", " ");
            form.set("captured_at", captured.length === 16 ? captured + ":00" : captured);
            selected.forEach((id) => form.append("tooth_ids[]", String(id)));
        }
        void run(async () => {
            const json = mark ? { reason: form.get("reason") } : tag ? { tooth_ids: selected } : null;
            await request(url, json ? "PATCH" : "POST", json ? JSON.stringify(json) : form);
            open();
            setNotice("Document saved.");
            setQuery(""); setType(""); setStatus(""); setPage(0); setSort("newest");
            setData(await (await request(path, "GET")).json());
        });
    }

    function download(row: Row) {
        void run(async () => {
            const response = await request(path + "/" + row.id + "/download", "POST");
            const name = response.headers.get("Content-Disposition")?.match(/filename="(document-\d+\.(?:png|jpg|pdf))"/)?.[1];
            if (!name) throw new Error("The document request failed.");
            const link = document.createElement("a");
            link.href = URL.createObjectURL(await response.blob());
            link.download = name;
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        });
    }

    const filtered = data.documents.filter((row) =>
        (!status || row.status === status) && (!type || row.document_type === type) &&
        [row.original_name, t(types[row.document_type]), ...(row.teeth ?? []).map((tooth) => tooth.display_code)].some((value) => value.toLowerCase().includes(query.trim().toLowerCase())),
    );
    if (sort === "oldest") filtered.reverse();
    const linked = new Set(action?.kind === "teeth" ? action.row?.teeth?.map((tooth) => tooth.id) : []);
    const choices = (data.teeth ?? []).filter((tooth) => !linked.has(tooth.id));
    const toggle = (id: number) => setSelected((ids) => ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]);
    const back = <Link className="text-sm underline" href={profile}>{t("Back to patient")}</Link>;
    if (error === "Access denied") return <main dir={direction} className="p-5">{back}<p role="alert">{t(error)}</p></main>;

    return <main dir={direction} className="module-index text-sm wrap-anywhere print:hidden">
        <Head title={t("Clinical documents")} />
        <div ref={top}>{back}</div>
        <header className="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p className="text-muted-foreground">{t("Patient")} <bdi>{data.patientNo}</bdi></p>
                <h1 className="text-2xl font-semibold">{t("Clinical documents")}</h1>
            </div>
            {!action && data.can.upload && <Button disabled={busy} className={button} onClick={() => open({ kind: "upload" })}>{t(actions.upload)}</Button>}
        </header>
        {busy && <p role="status">{t("Loading…")}</p>}
        {notice && <p role="status">{t(notice)}</p>}
        {error && <p role="alert" className="text-destructive">{t(error)}</p>}
        {action ? <form key={action.kind} onSubmit={submit} autoComplete="off">
            <fieldset disabled={busy} className="grid min-w-0 gap-4 rounded-xl border p-4 sm:grid-cols-2">
                <legend className="px-2 text-base font-semibold">{t(actions[action.kind])}</legend>
                {action.row && <div className="sm:col-span-2">
                    <bdi className="font-medium">{action.row.original_name}</bdi>
                    <p className="text-muted-foreground">{t(action.kind === "teeth" ? "Teeth cannot be removed once added." : "The original file is retained. This action cannot be undone.")}</p>
                </div>}
                {action.kind !== "mark-error" && action.kind !== "teeth" && <>
                    <label className="min-w-0 sm:col-span-2">{t("File")}
                        <Input className="my-1" type="file" name="file" required accept="application/pdf,image/jpeg,image/png" />
                        <span className="text-xs text-muted-foreground">{t("PDF, JPEG or PNG up to 10 MiB. Radiographs and clinical photos require JPEG or PNG.")}</span>
                    </label>
                    <label>{t("Document type")}
                        <select required name="document_type" defaultValue={action.row?.document_type ?? ""} className={field}>
                            <option value="">{t("Select a document type.")}</option>
                            {Object.entries(types).map(([v, label]) => <option key={v} value={v}>{t(label)}</option>)}
                        </select>
                    </label>
                    <label className="min-w-0">{t("Captured at (UTC)")}
                        <input required name="captured_at" type="datetime-local" step="1" dir="ltr" className={field} />
                    </label>
                    <label>{t("Original language")}
                        <select name="content_locale_code" className={field} defaultValue={action.row?.content_locale_code ?? ""}>
                            <option value="">{t("Unknown")}</option>
                            {data.languages.map((v) => <option key={v} value={v}>{v}</option>)}
                        </select>
                    </label>
                    {(["examination_id", "session_id"] as const).map((key) => data.sources[key] && <label key={key}>
                        {t(key === "examination_id" ? "Examination" : "Treatment session")}
                        <select name={key} className={field} defaultValue={action.row?.[key] ?? ""}>
                            <option value="">{t("None")}</option>
                            {data.sources[key]?.map((id) => <option key={id} value={id}>#{id}</option>)}
                        </select>
                    </label>)}
                </>}
                {action.kind !== "mark-error" && (action.kind === "teeth" || data.can.teeth_create) && <div className="sm:col-span-2">
                    <TeethChooser teeth={choices} selected={selected} onToggle={toggle} />
                </div>}
                {action.row && action.kind !== "teeth" && <label>{t("Correction reason")}
                    <select name="reason" required defaultValue="" className={field}>
                        <option value="">{t("Select a correction reason.")}</option>
                        {Object.entries(reasons).map(([v, label]) => <option key={v} value={v}>{t(label)}</option>)}
                    </select>
                </label>}
                <div className="flex flex-wrap gap-2 sm:col-span-2">
                    <Button type="submit" className={button}>{t(actions[action.kind])}</Button>
                    <Button type="button" variant="outline" onClick={() => open()}>{t("Cancel")}</Button>
                </div>
            </fieldset>
        </form> : <>
            <section className="grid min-w-0 gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-4">
                <label>{t("Search")}<Input type="search" dir="auto" autoComplete="off" className="mt-1" value={query}
                    onChange={(e) => { setQuery(e.target.value); setPage(0); }} /></label>
                <label>{t("Document type")}<select className={field} value={type} onChange={(e) => { setType(e.target.value); setPage(0); }}>
                    <option value="">{t("All")}</option>
                    {Object.entries(types).map(([v, label]) => <option key={v} value={v}>{t(label)}</option>)}
                </select></label>
                <label>{t("Status")}<select className={field} value={status} onChange={(e) => { setStatus(e.target.value); setPage(0); }}>
                    <option value="">{t("All")}</option>
                    {Object.entries(states).map(([v, label]) => <option key={v} value={v}>{t(label)}</option>)}
                </select></label>
                <label>{t("Sort")}<select className={field} value={sort} onChange={(e) => { setSort(e.target.value); setPage(0); }}>
                    <option value="newest">{t("Newest first")}</option><option value="oldest">{t("Oldest first")}</option>
                </select></label>
            </section>
            {!filtered.length && <p role="status" className="py-10 text-center text-muted-foreground">{t("No matching clinical documents.")}</p>}
            {filtered.slice(page * size, (page + 1) * size).map((row) => <article key={row.id} className="grid min-w-0 gap-3 rounded-xl border p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 className="font-semibold"><bdi>{row.original_name}</bdi></h2>
                    <span className="rounded-md bg-muted px-2 py-1 text-xs">{t(states[row.status])}</span>
                </div>
                <p>{t(types[row.document_type])} · <bdi>{row.mime_type}</bdi> · <bdi>{row.size_bytes}</bdi> {t("Bytes")}
                    {row.content_locale_code && <> · <bdi>{row.content_locale_code}</bdi></>}</p>
                <div className="grid gap-1 text-muted-foreground sm:grid-cols-2">
                    <p>{t("Captured at (UTC)")} <bdi>{row.captured_at}</bdi></p>
                    <p>{t("Uploaded by")} <bdi>#{row.uploaded_by} · {row.created_at} UTC</bdi></p>
                    {row.examination_id && <p>{t("Examination")} <bdi>#{row.examination_id}</bdi></p>}
                    {row.session_id && <p>{t("Treatment session")} <bdi>#{row.session_id}</bdi></p>}
                    {!!row.teeth?.length && <p>{t("Teeth")} <bdi>{row.teeth.map((tooth) => tooth.display_code).join(", ")}</bdi></p>}
                </div>
                <div className="flex flex-wrap gap-2">
                    {(row.status === "active" ? data.can.download : data.can.history) &&
                        <Button disabled={busy} variant="outline" className={button} onClick={() => download(row)}>{t("Download")}</Button>}
                    {row.status === "active" && (["teeth", "supersede", "mark-error"] as const).map((kind) =>
                        data.can[kind] && <Button key={kind} disabled={busy} variant="outline" className={button}
                            onClick={() => open({ kind, row })}>{t(actions[kind])}</Button>)}
                </div>
            </article>)}
            {filtered.length > size && <nav className="flex flex-wrap items-center justify-between gap-2">
                <Button variant="outline" disabled={!page} onClick={() => setPage(page - 1)}>{t("Previous")}</Button>
                <bdi>{page + 1} / {Math.ceil(filtered.length / size)}</bdi>
                <Button variant="outline" disabled={(page + 1) * size >= filtered.length} onClick={() => setPage(page + 1)}>{t("Next")}</Button>
            </nav>}
        </>}
    </main>;
}
