import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Tooth = {
    tooth_code: string;
    number: string;
    event_id: number | null;
    tooth_status_code: string | null;
    english_name: string | null;
    occurred_at: string | null;
};

type Observation = {
    id: number;
    event_type: "examination" | "procedure";
    examination_id: number | null;
    procedure_id: number | null;
    procedure_status: string | null;
    recorded_by: number;
    occurred_at: string;
    number: string | null;
    tooth_status_code: string;
    english_name: string;
};

type Props = {
    patientNo: string;
    profile: string;
    path: string;
    chart: Tooth[];
    numbering: string;
    events: Paginated<Observation>;
    filters: Partial<Record<"q" | "source" | "from" | "to" | "sort", string | null>>;
};

function ToothChart({ chart, numbering }: Pick<Props, "chart" | "numbering">) {
    const { t } = useTrans();
    const current = chart.filter((tooth) => tooth.event_id !== null);
    const arches = [
        { title: t("Permanent teeth"), quadrants: ["1", "2", "4", "3"] },
        { title: t("Primary teeth"), quadrants: ["5", "6", "8", "7"] },
    ];

    return (
        <section className="space-y-4 rounded-xl border p-4">
            <div className="flex items-center justify-between gap-2">
                <h2 className="font-semibold">{t("Current tooth chart")}</h2>
                <span className="rounded bg-muted px-2 py-1 text-xs uppercase">{numbering}</span>
            </div>
            <p className="text-sm text-muted-foreground">
                {t("Latest eligible event per tooth at this branch. Timeline filters do not change the chart.")}
            </p>
            {/* Keep anatomical left and right fixed in every interface language. */}
            {arches.map(({ title, quadrants }) => (
                <div key={title}>
                    <h3 className="mb-2 text-sm font-medium">{title}</h3>
                    <div className="overflow-x-auto" dir="ltr">
                        <div className="mx-auto grid min-w-[35rem] max-w-3xl grid-cols-2 gap-2">
                            {quadrants.map((quadrant, i) => (
                                <div key={quadrant} className={i % 2 ? "flex gap-1" : "flex flex-row-reverse gap-1"}>
                                    {chart.filter((tooth) => tooth.tooth_code.startsWith(quadrant)).map((tooth) => (
                                        <span key={tooth.tooth_code}
                                            title={tooth.english_name ?? undefined}
                                            className={`min-w-0 flex-1 rounded border py-2 text-center text-xs tabular-nums ${tooth.event_id ? "bg-primary font-bold text-primary-foreground" : "text-muted-foreground"}`}>
                                            {tooth.number}
                                        </span>
                                    ))}
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            ))}
            {!current.length && <p className="text-sm text-muted-foreground">{t("No current tooth observations")}</p>}
            <ul className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                {current.map((tooth) => (
                    <li key={tooth.tooth_code} className="rounded-lg bg-muted p-3 text-sm wrap-anywhere">
                        <strong>{t("Tooth")} <bdi>{tooth.number}</bdi></strong>
                        <div dir="ltr" lang="en">{tooth.english_name} ({tooth.tooth_status_code})</div>
                        <bdi className="text-xs text-muted-foreground">{tooth.occurred_at} UTC · #{tooth.event_id}</bdi>
                    </li>
                ))}
            </ul>
        </section>
    );
}

export default function ToothEvents({ patientNo, profile, path, chart, numbering, events, filters }: Props) {
    const { t, direction } = useTrans();
    const [loading, setLoading] = useState(false);
    const [invalid, setInvalid] = useState(false);

    function visit(query: Record<string, string | number | null>) {
        setLoading(true);
        setInvalid(false);
        router.get(path, query, {
            preserveScroll: true,
            preserveState: "errors",
            onError: () => setInvalid(true),
            onFinish: () => setLoading(false),
        });
    }

    return (
        <main dir={direction} className="module-index">
            <Head title={t("Tooth history")} />
            <Link href={profile} className="text-sm underline underline-offset-4">{t("Back to patient")}</Link>
            <h1 className="text-2xl font-semibold">{t("Tooth history")} <bdi className="text-muted-foreground">{patientNo}</bdi></h1>
            <ToothChart chart={chart} numbering={numbering} />
            <section aria-busy={loading} className="space-y-4">
                <h2 className="text-lg font-semibold">{t("Event timeline")} <span className="text-muted-foreground">({events.total})</span></h2>
                <form onSubmit={(e) => {
                    e.preventDefault();
                    const query: Record<string, string> = {};
                    new FormData(e.currentTarget).forEach((value, key) => {
                        if (typeof value === "string" && value.trim()) query[key] = value.trim();
                    });
                    visit(query);
                }}>
                    <fieldset disabled={loading} className="grid min-w-0 gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        <label className="grid min-w-0 gap-1">{t("Tooth or status")}
                            <Input type="search" name="q" maxLength={40} defaultValue={filters.q ?? ""} />
                        </label>
                        <label className="grid min-w-0 gap-1">{t("Source")}
                            <select className="h-9 w-full rounded-md border bg-background px-2" name="source" defaultValue={filters.source ?? ""}>
                                <option value="">{t("All sources")}</option>
                                <option value="examination">{t("Examination")}</option>
                                <option value="procedure">{t("Procedure")}</option>
                            </select>
                        </label>
                        <label className="grid min-w-0 gap-1">{t("Sort")}
                            <select className="h-9 w-full rounded-md border bg-background px-2" name="sort" defaultValue={filters.sort ?? "newest"}>
                                <option value="newest">{t("Newest first")}</option>
                                <option value="oldest">{t("Oldest first")}</option>
                            </select>
                        </label>
                        <label className="grid min-w-0 gap-1">{t("From")} (UTC)
                            <Input name="from" type="date" defaultValue={filters.from ?? ""} />
                        </label>
                        <label className="grid min-w-0 gap-1">{t("To")} (UTC)
                            <Input name="to" type="date" defaultValue={filters.to ?? ""} />
                        </label>
                        <div className="flex flex-wrap items-end gap-2">
                            <Button type="submit">{t("Search")}</Button>
                            <Button type="button" variant="outline" onClick={() => visit({})}>{t("Reset")}</Button>
                        </div>
                    </fieldset>
                </form>
                {invalid && <p role="alert" className="text-destructive">{t("Check the tooth history filters and date range.")}</p>}
                {loading && <p role="status">{t("Loading…")}</p>}
                {!loading && !events.data.length && <p role="status">{t("No tooth events found.")}</p>}
                <ol className="divide-y border-s ps-4">
                    {events.data.map((event) => (
                        <li key={event.id}>
                            <article className="grid gap-2 py-4 text-sm wrap-anywhere sm:grid-cols-3">
                                <div>
                                    <strong>{event.number === null ? t("Patient-level event") : <>{t("Tooth")} <bdi>{event.number}</bdi></>}</strong>
                                    <div><bdi>{event.occurred_at} UTC · #{event.id}</bdi></div>
                                </div>
                                <div>
                                    <bdi lang="en">{event.english_name}</bdi>
                                    <div className="text-muted-foreground"><bdi>{event.tooth_status_code}</bdi></div>
                                </div>
                                <div>
                                    {event.event_type === "procedure" ? t("Procedure") : t("Examination")} <bdi>#{event.procedure_id ?? event.examination_id}</bdi>
                                    <div className="text-muted-foreground">{t("Recorded by")} <bdi>#{event.recorded_by}</bdi></div>
                                    {event.procedure_status === "entered_in_error" && <strong className="text-destructive">{t("Entered in error")}</strong>}
                                </div>
                            </article>
                        </li>
                    ))}
                </ol>
                {(events.last_page > 1 || events.current_page > 1) && (
                    <nav className="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <Button variant="outline" disabled={loading || events.current_page <= 1}
                            onClick={() => visit({ ...filters, page: Math.min(events.last_page, events.current_page - 1) })}>{t("Previous")}</Button>
                        {t("Page :page of :total", { page: events.current_page, total: events.last_page })}
                        <Button variant="outline" disabled={loading || events.current_page >= events.last_page}
                            onClick={() => visit({ ...filters, page: events.current_page + 1 })}>{t("Next")}</Button>
                    </nav>
                )}
            </section>
        </main>
    );
}
