import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";
const statusLabels: Record<string, string> = {
    ordered: "Ordered",
    sent: "Sent",
    received: "Received",
    fitted: "Fitted",
    remake: "Remake",
    cancelled: "Cancelled",
};

type Event = { id: number; previous_status: string | null; new_status: string; actor: string; occurred_at: string; note?: string | null };
type Filters = { status: string; actor: string; from: string; to: string; dir: string };
type Props = {
    branch: { id: number; name: string; time_zone: string };
    case: { id: number; case_no: string };
    casesUrl: string;
    base: string;
    filters: Filters;
    events: Paginated<Event>;
    actors: { id: number; name: string }[];
};

export default function LaboratoryCaseHistory({ branch, case: record, casesUrl, base, filters, events, actors }: Props) {
    const { t, direction } = useTrans();
    const [loading, setLoading] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const visit = (changes: Partial<Filters> & { page?: number }) =>
        router.get(base, { ...filters, ...changes }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setErrors({});
                setLoading(true);
            },
            onError: setErrors,
            onFinish: () => setLoading(false),
        });
    const filtered = filters.status !== "all" || filters.actor || filters.from || filters.to;
    const failure = Object.values(errors)[0];
    // An unknown state name is shown as it is rather than hidden.
    const state = (value: string) => t(statusLabels[value] ?? value);

    return (
        <div dir={direction} className="module-index min-w-0 space-y-5 p-4 md:p-6" aria-busy={loading}>
            <Head title={t("Case history")} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading title={`${t("Case history")} · ${record.case_no}`} description={branch.name} />
                <Button variant="outline" asChild><Link href={casesUrl}>{t("Laboratory cases")}</Link></Button>
            </div>
            <div className="module-filters flex flex-wrap items-end gap-2">
                <select className={selectClass} value={filters.status} aria-label={t("Status")} onChange={(e) => visit({ status: e.target.value })}>
                    <option value="all">{t("All")}</option>
                    {Object.entries(statusLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
                <select className={selectClass} value={filters.actor} aria-label={t("Recorded by")} onChange={(e) => visit({ actor: e.target.value })}>
                    <option value="">{t("Everyone")}</option>
                    {actors.map((actor) => <option key={actor.id} value={actor.id}>{actor.name}</option>)}
                </select>
                <label className="space-y-1 text-xs">
                    <span className="block">{t("From date")}</span>
                    <Input type="date" name="from" dir="ltr" key={filters.from} defaultValue={filters.from} onChange={(e) => visit({ from: e.target.value })} />
                </label>
                <label className="space-y-1 text-xs">
                    <span className="block">{t("To date")}</span>
                    <Input type="date" name="to" dir="ltr" key={filters.to} defaultValue={filters.to} onChange={(e) => visit({ to: e.target.value })} />
                </label>
                <Button variant="outline" type="button" onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? t("Oldest first") : t("Newest first")}
                </Button>
                {filtered && <Button variant="ghost" onClick={() => visit({ status: "all", actor: "", from: "", to: "" })}>{t("Clear filters")}</Button>}
            </div>
            {loading && <p role="status">{t("Loading…")}</p>}
            {failure && <div role="alert"><InputError message={failure} /></div>}
            {!events.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filtered ? t("No matching events.") : t("No history recorded for this case yet.")}
                </p>
            ) : (
                <ol className="space-y-2">
                    {events.data.map((event) => (
                        <li key={event.id} className="rounded-lg border p-3 text-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="font-medium">
                                    {event.previous_status ? `${state(event.previous_status)} ${direction === "rtl" ? "←" : "→"} ${state(event.new_status)}` : state(event.new_status)}
                                </span>
                                <bdi dir="ltr" className="text-xs text-muted-foreground">{event.occurred_at}</bdi>
                            </div>
                            <bdi className="block text-xs text-muted-foreground">{event.actor}</bdi>
                            {event.note && <p className="mt-1 whitespace-pre-line break-words" dir="auto">{event.note}</p>}
                        </li>
                    ))}
                </ol>
            )}
            <p className="text-xs text-muted-foreground">{t("Times are in the branch time zone (:zone).", { zone: branch.time_zone })}</p>
            {events.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button variant="outline" disabled={loading || events.current_page <= 1} onClick={() => visit({ page: events.current_page - 1 })}>{t("Previous")}</Button>
                    <span>{t("Page :page of :pages", { page: events.current_page, pages: events.last_page })}</span>
                    <Button variant="outline" disabled={loading || events.current_page >= events.last_page} onClick={() => visit({ page: events.current_page + 1 })}>{t("Next")}</Button>
                </div>
            )}
        </div>
    );
}
