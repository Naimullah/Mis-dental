import { useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import { api, message } from "./api";
import { labels } from "./items";
import MedicineLookup from "./medicine-lookup";

const types = { allergy: "Allergy", medication: "Medication", other: "Other", overall: "Overall review" };
const states = { pending: "Pending", resolved: "Resolved", overridden: "Overridden", completed: "Completed" };
const history = { active: "Active", inactive: "Inactive", stopped: "Stopped", entered_in_error: "Entered in error" };
const severity = { mild: "Mild", moderate: "Moderate", severe: "Severe", unknown: "Unknown" };
const control = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const primary = "h-auto max-w-full whitespace-normal";
const size = 5;

type Review = {
    id: number;
    warning_type: keyof typeof types;
    review_status: keyof typeof states;
    patient_allergy_id: number | null;
    finding_text: string;
    decision_reason: string | null;
    reviewed_by: number | null;
    reviewed_at: string | null;
};
type Listing = {
    version: string;
    status: string;
    can: Record<"create" | "resolve" | "override" | "complete", boolean>;
    items: Record<keyof typeof labels, string>[];
    catalog?: { medicine_id: number | null; ingredients: {id: number; name: string}[] }[];
    allergies: { id: number; substance_name: string; reaction: string; severity: keyof typeof severity; status: keyof typeof history }[];
    medications: { medication_name: string; dose_text: string; frequency_text: string; status: keyof typeof history; started_on: string; ended_on: string | null }[];
    reviews: Review[];
};

function Evidence({ data }: { data: Listing }) {
    const { t } = useTrans();
    return <div className="grid min-w-0 gap-4 rounded-lg border p-3">
        <section>
            <h3 className="font-semibold">{t("Prescription items")}</h3>
            {!data.items.length && <p>{t("No prescription items.")}</p>}
            {data.items.map((item, index) => <dl key={index} className="mt-2 grid min-w-0 gap-1 border-s-2 ps-3 sm:grid-cols-2">
                <dt>{t("Catalog ingredients")}</dt>
                <dd>{data.catalog?.[index]?.ingredients.map(ingredient => ingredient.name).join(", ") || t("No verified ingredient link. Review manually.")}</dd>
                {(Object.keys(labels) as (keyof typeof labels)[]).map((field) => <div key={field}>
                    <dt className="text-xs text-muted-foreground">{t(labels[field])}</dt>
                    <dd className="whitespace-pre-wrap"><bdi>{item[field]}</bdi></dd>
                </div>)}
            </dl>)}
        </section>
        <section>
            <h3 className="font-semibold">{t("Allergy history")}</h3>
            {!data.allergies.length && <p>{t("No allergies recorded.")}</p>}
            {data.allergies.map((a) => <p key={a.id} className="mt-1">
                <bdi>{a.substance_name}</bdi> · <bdi>{a.reaction}</bdi> · {t(severity[a.severity])} · {t(history[a.status])}
            </p>)}
        </section>
        <section>
            <h3 className="font-semibold">{t("Medication history")}</h3>
            {!data.medications.length && <p>{t("No medications recorded.")}</p>}
            {data.medications.map((m, i) => <p key={i} className="mt-1">
                <bdi>{m.medication_name}</bdi> · <bdi>{m.dose_text}</bdi> · <bdi>{m.frequency_text}</bdi> · {t(history[m.status])} ·{" "}
                <bdi>{m.started_on}{m.ended_on && " – " + m.ended_on}</bdi>
            </p>)}
        </section>
    </div>;
}

export default function SafetyReviews({ path, close, medicineLookup }: { path: string; close: () => void; medicineLookup?: string | null }) {
    const { t, direction } = useTrans();
    const [data, setData] = useState<Listing>();
    const [error, setError] = useState("");
    const [saving, setSaving] = useState(false);
    const [revision, refresh] = useState(0);
    const [type, setType] = useState("other");
    const [query, setQuery] = useState("");
    const [status, setStatus] = useState("");
    const [sort, setSort] = useState("newest");
    const [page, setPage] = useState(0);
    const lock = useRef(false);

    useEffect(() => {
        const controller = new AbortController();
        const signal = controller.signal;
        api<Listing>(path, "GET", undefined, signal)
            .then((result) => { if (!signal.aborted) setData(result); })
            .catch((e) => { if (!signal.aborted) setError(message(e)); });
        return () => controller.abort();
    }, [path, revision]);

    async function save(suffix: string, values: object) {
        if (!data || lock.current) return;
        lock.current = true;
        setSaving(true);
        setError("");
        try {
            await api(path + suffix, suffix && suffix !== "/complete" ? "PATCH" : "POST", { ...values, version: data.version });
            setPage(0);
            setQuery("");
            setStatus("");
            setSort("newest");
            setType("other");
            setData(undefined);
            refresh((v) => v + 1);
        } catch (e) {
            const reason = message(e);
            if (reason === "Access denied") setData(undefined);
            setError(reason);
        } finally {
            lock.current = false;
            setSaving(false);
        }
    }

    const filtered = data?.reviews.filter((r) =>
        (!status || status === r.review_status) &&
        [r.finding_text, r.decision_reason, t(types[r.warning_type]), t(states[r.review_status])]
            .some((value) => value?.toLowerCase().includes(query.trim().toLowerCase())),
    ) ?? [];
    if (sort === "newest") filtered.reverse();
    const pending = data?.reviews.some((r) => r.review_status === "pending");
    const errorBox = error && <p role="alert" className="text-destructive">{t(error)}</p>;

    return <section dir={direction} className="grid min-w-0 gap-4 text-sm wrap-anywhere print:hidden">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-lg font-semibold">{t("Safety review")}</h2>
            <Button className={primary} variant="outline" disabled={saving} onClick={close}>{t("Back to prescription")}</Button>
        </div>
        {(!data && !error || saving) && <p role="status">{t("Loading…")}</p>}
        {errorBox}
        {data && <>
            <p className="text-muted-foreground">{t("Review the current records manually. No automated safety check is performed.")}</p>
            <Evidence data={data} />
            {medicineLookup && <MedicineLookup path={medicineLookup} />}
            {data.can.create && <form autoComplete="off" onSubmit={(e) => {
                e.preventDefault();
                void save("", Object.fromEntries(new FormData(e.currentTarget)));
            }}>
                <fieldset disabled={saving} className="grid min-w-0 gap-3 rounded-lg border p-3">
                    <legend className="font-semibold">{t("Record warning")}</legend>
                    <label>{t("Warning type")}
                        <select name="warning_type" className={control} value={type} onChange={(e) => setType(e.target.value)}>
                            {(["other", "allergy", "medication"] as const).map((k) => <option key={k} value={k}>{t(types[k])}</option>)}
                        </select>
                    </label>
                    {type === "allergy" && <label>{t("Allergy")}
                        <select name="patient_allergy_id" className={control} required defaultValue="">
                            <option value="">{t("Select an allergy for this patient.")}</option>
                            {data.allergies.map((a) => <option key={a.id} value={a.id}>{a.substance_name} · {a.reaction} · {t(history[a.status])}</option>)}
                        </select>
                    </label>}
                    <label>{t("Finding")}<textarea name="finding_text" dir="auto" className={control} required maxLength={5000} /></label>
                    <Button className={primary} type="submit">{t("Record warning")}</Button>
                </fieldset>
            </form>}
            <h3 className="font-semibold">{t("Review history")} ({data.reviews.length})</h3>
            <div className="grid min-w-0 gap-3 sm:grid-cols-3">
                <label>{t("Search")}<Input type="search" dir="auto" autoComplete="off" value={query} className="mt-1"
                    onChange={(e) => { setQuery(e.target.value); setPage(0); }} /></label>
                <label>{t("Status")}<select className={control} value={status} onChange={(e) => { setStatus(e.target.value); setPage(0); }}>
                    <option value="">{t("All")}</option>
                    {Object.entries(states).map(([k, v]) => <option key={k} value={k}>{t(v)}</option>)}
                </select></label>
                <label>{t("Sort")}<select className={control} value={sort} onChange={(e) => { setSort(e.target.value); setPage(0); }}>
                    <option value="newest">{t("Newest first")}</option><option value="oldest">{t("Oldest first")}</option>
                </select></label>
            </div>
            {!filtered.length && <p role="status">{t("No matching reviews.")}</p>}
            {filtered.slice(page * size, (page + 1) * size).map((r) => <article key={r.id} className="grid min-w-0 gap-2 rounded-lg border p-3">
                <h4 className="flex flex-wrap justify-between gap-2 font-semibold">
                    {t(types[r.warning_type])}<span>{t(states[r.review_status])}</span>
                </h4>
                {r.patient_allergy_id && <bdi>{data.allergies.find((a) => a.id === r.patient_allergy_id)?.substance_name}</bdi>}
                <p className="whitespace-pre-wrap" dir="auto">{r.finding_text}</p>
                {r.decision_reason && <p className="whitespace-pre-wrap">{t("Decision reason")} · <bdi>{r.decision_reason}</bdi></p>}
                {r.reviewed_at && <p className="text-xs text-muted-foreground">{t("Reviewed by")} <bdi>#{r.reviewed_by}</bdi> · <bdi>{r.reviewed_at} UTC</bdi></p>}
                {r.review_status === "pending" && data.can.resolve && <form autoComplete="off" onSubmit={(e) => {
                    e.preventDefault();
                    const action = (e.nativeEvent as SubmitEvent).submitter?.getAttribute("value");
                    if (action === "resolve" || action === "override") {
                        void save("/" + r.id + "/" + action, Object.fromEntries(new FormData(e.currentTarget)));
                    }
                }}>
                    <label>{t("Decision reason")}<textarea name="decision_reason" dir="auto" className={control} maxLength={5000} required disabled={saving} /></label>
                    <div className="mt-2 flex flex-wrap gap-2">
                        <Button type="submit" value="resolve" disabled={saving}>{t("Resolve")}</Button>
                        {data.can.override && <Button variant="outline" type="submit" value="override" disabled={saving}>{t("Override")}</Button>}
                    </div>
                </form>}
            </article>)}
            {filtered.length > size && <nav className="flex flex-wrap items-center justify-between gap-2">
                <Button variant="outline" disabled={!page} onClick={() => setPage(page - 1)}>{t("Previous")}</Button>
                <bdi>{page + 1} / {Math.ceil(filtered.length / size)}</bdi>
                <Button variant="outline" disabled={(page + 1) * size >= filtered.length} onClick={() => setPage(page + 1)}>{t("Next")}</Button>
            </nav>}
            {data.can.complete && (pending || !data.items.length ?
                <p role="status" className="rounded-md bg-muted p-3">{t(pending ? "Review all sections and address every pending warning first." : "No prescription items.")}</p> :
                <form autoComplete="off" onSubmit={(e) => {
                    e.preventDefault();
                    void save("/complete", Object.fromEntries(new FormData(e.currentTarget)));
                }}>
                    <fieldset disabled={saving} className="grid min-w-0 gap-3 rounded-lg border p-3">
                        <legend className="font-semibold">{t("Overall review")}</legend>
                        <label>{t("Review summary")}<textarea name="finding_text" required maxLength={5000} className={control} dir="auto" /></label>
                        <label className="flex items-start gap-2">
                            <input type="checkbox" className="mt-1" name="confirmed" required />
                            {t("I reviewed the prescription items, allergy history and medication history.")}
                        </label>
                        <Button type="submit" className={primary}>{t("Complete review")}</Button>
                    </fieldset>
                </form>)}
        </>}
    </section>;
}
