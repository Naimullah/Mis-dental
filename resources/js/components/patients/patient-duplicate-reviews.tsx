import { Link } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Registry } from "./patient-registry";
import { usePatientAction } from "./use-patient-action";

type Props = {
    reviews: NonNullable<Registry["reviews"]>;
    base: string;
    url: string;
    canOpen: boolean;
    canDecide: boolean;
};

const pageSize = 5;
const select = "block w-full rounded-md border bg-background p-2";

// Mount only while the detail is open. Closing it discards the note and cancels pending reads.
function ReviewNotes({ url }: { url: string }) {
    const { t } = useTrans();
    const [notes, setNotes] = useState<string | null>();
    const [error, setError] = useState("");

    useEffect(() => {
        const controller = new AbortController();
        async function load() {
            try {
                const response = await fetch(url, {
                    headers: { Accept: "application/json" },
                    cache: "no-store",
                    signal: controller.signal,
                });
                if (!response.ok) {
                    setError([401, 403, 404].includes(response.status) ? "Access denied" : "Could not load review notes.");
                    return;
                }
                const data = await response.json();
                if (!controller.signal.aborted) setNotes(data.notes ?? null);
            } catch {
                if (!controller.signal.aborted) setError("Could not load review notes.");
            }
        }
        void load();
        return () => controller.abort();
    }, [url]);

    if (error) return <p role="alert" className="text-destructive">{t(error)}</p>;
    if (notes === undefined) return <p role="status">{t("Loading…")}</p>;
    return <p dir="auto" className="whitespace-pre-wrap break-words">{notes || t("No notes recorded.")}</p>;
}

export default function PatientDuplicateReviews({ reviews, base, url, canOpen, canDecide }: Props) {
    const { t, direction } = useTrans();
    const { busy, error, saved, submit } = usePatientAction();
    const [query, setQuery] = useState("");
    const [filter, setFilter] = useState("");
    const [order, setOrder] = useState("pending");
    const [page, setPage] = useState(1);
    const [detail, setDetail] = useState<number | null>(null);
    const results: Record<string, string> = {
        duplicate: t("Duplicate"),
        distinct: t("Different patients"),
        inconclusive: t("Inconclusive"),
    };
    const options = Object.entries(results).map(([value, label]) => (
        <option key={value} value={value}>{label}</option>
    ));
    const term = query.trim().toLowerCase();
    const filtered = reviews.filter((row) =>
        (!filter || (row.result ?? "pending") === filter)
        && row.patient_no.toLowerCase().includes(term),
    );
    // The API defaults to pending first. IDs give registration order even before a decision.
    if (order !== "pending") {
        filtered.sort((a, b) => order === "oldest" ? a.id - b.id : b.id - a.id);
    }
    const pages = Math.ceil(filtered.length / pageSize);
    const current = Math.min(page, Math.max(1, pages));
    const visible = filtered.slice((current - 1) * pageSize, current * pageSize);

    function goTo(value: number) {
        setDetail(null);
        setPage(value);
    }

    return (
        <section dir={direction} aria-labelledby="patient-reviews-title" aria-busy={busy} className="min-w-0 space-y-4 rounded-xl border p-4">
            <h2 className="text-lg font-semibold" id="patient-reviews-title">{t("Duplicate reviews")}</h2>
            <p className="text-sm text-muted-foreground">{t("Review decisions do not merge patients.")}</p>
            {canOpen && (
                <form className="flex flex-wrap items-end gap-3" onSubmit={(event) => submit(event, url)}>
                    <label className="min-w-0">
                        {t("Other patient number")}
                        <Input name="patient_no" maxLength={40} required dir="ltr" autoComplete="off" />
                    </label>
                    <Button disabled={busy}>{t("Open review")}</Button>
                </form>
            )}
            {busy && <p role="status">{t("Loading…")}</p>}
            {error && <p role="alert" className="text-destructive">{error}</p>}
            {saved && <p role="status">{t("Changes saved.")}</p>}
            {reviews.length > 0 && (
                <div className="grid items-end gap-3 sm:grid-cols-3">
                    <label className="min-w-0">
                        {t("Search by patient number")}
                        <Input type="search" dir="ltr" autoComplete="off" maxLength={40} value={query}
                            onChange={(event) => { setQuery(event.target.value); goTo(1); }} />
                    </label>
                    <label className="min-w-0">
                        {t("Decision")}
                        <select className={select} value={filter}
                            onChange={(event) => { setFilter(event.target.value); goTo(1); }}>
                            <option value="">{t("All results")}</option>
                            <option value="pending">{t("Pending")}</option>
                            {options}
                        </select>
                    </label>
                    <label className="min-w-0">
                        {t("Sort by")}
                        <select className={select} value={order}
                            onChange={(event) => { setOrder(event.target.value); goTo(1); }}>
                            <option value="pending">{t("Pending first")}</option>
                            <option value="newest">{t("Newest first")}</option>
                            <option value="oldest">{t("Oldest first")}</option>
                        </select>
                    </label>
                </div>
            )}
            {!visible.length && (
                <p role="status">{reviews.length ? t("No reviews found.") : t("No duplicate reviews.")}</p>
            )}
            {visible.map((row) => (
                <article className="space-y-3 break-words border-t pt-3" key={row.id}>
                    <div className="flex flex-wrap items-center gap-3">
                        <Link className="font-semibold underline" href={base + "/" + row.other_id}>
                            <bdi dir="ltr">{row.patient_no}</bdi>
                        </Link>
                        <span>{row.result ? results[row.result] : t("Pending")}</span>
                        {row.reviewed_at && <bdi dir="ltr" className="text-sm">{row.reviewed_at}</bdi>}
                        {row.result && (
                            <Button variant="outline" size="sm" aria-expanded={detail === row.id}
                                onClick={() => setDetail(detail === row.id ? null : row.id)}>
                                {detail === row.id ? t("Hide notes") : t("View notes")}
                            </Button>
                        )}
                    </div>
                    {row.result && detail === row.id && <ReviewNotes url={url + "/" + row.id + "/notes"} />}
                    {canDecide && !row.result && (
                        <form className="grid items-end gap-3 md:grid-cols-3"
                            onSubmit={(event) => submit(event, url + "/" + row.id, "patch")}>
                            <label className="min-w-0">
                                {t("Decision")}
                                <select name="result" className={select} required defaultValue="">
                                    <option value="">—</option>
                                    {options}
                                </select>
                            </label>
                            <label className="min-w-0">
                                {t("Notes")}
                                <Input name="notes" maxLength={1000} autoComplete="off" dir="auto" />
                            </label>
                            <Button disabled={busy}>{t("Record decision")}</Button>
                        </form>
                    )}
                </article>
            ))}
            {pages > 1 && (
                <nav aria-label={t("Duplicate reviews")} className="flex flex-wrap items-center justify-between gap-2">
                    <Button variant="outline" disabled={current === 1} onClick={() => goTo(current - 1)}>
                        {t("Previous")}
                    </Button>
                    <bdi dir="ltr" aria-live="polite">{current} / {pages}</bdi>
                    <Button variant="outline" disabled={current === pages} onClick={() => goTo(current + 1)}>
                        {t("Next")}
                    </Button>
                </nav>
            )}
        </section>
    );
}
