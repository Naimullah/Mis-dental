import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export type Status =
    | "pending"
    | "confirmed"
    | "arrived"
    | "in_treatment"
    | "completed"
    | "cancelled"
    | "no_show"
    | "expired";

export type AppointmentEvent = {
    id: number;
    appointment_id: number;
    appointment_no: string;
    patient_no: string;
    patient_name: string;
    previous_status: Status | null;
    new_status: Status;
    actor_name: string;
    occurred_at: string;
    occurred_at_local: string;
    note?: string | null;
};

type Props = {
    branch: { id: number; name: string; time_zone: string };
    events: Paginated<AppointmentEvent>;
    filters: {
        q?: string;
        status?: string;
        actor_id?: number | string;
        appointment_id?: number | string;
        from?: string;
        to?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    actors: { id: number; name: string }[];
    base: string;
    appointmentsUrl: string;
    abilities: { note: boolean };
};

const STATUS_LABEL: Record<Status, string> = {
    pending: "Pending",
    confirmed: "Confirmed",
    arrived: "Arrived",
    in_treatment: "In treatment",
    completed: "Completed",
    cancelled: "Cancelled",
    no_show: "No-show",
    expired: "Expired",
};

/**
 * Read-only status history of the appointments of one branch, in the branch time zone, newest first. Nothing on this
 * page creates, edits or deletes an event: history is only ever added by the appointment actions. The private note is
 * shown only with the reason permission. Times and numbers always read left to right.
 */
export default function AppointmentEvents({
    branch,
    events,
    filters,
    actors,
    base,
    appointmentsUrl,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const select = "rounded border bg-background p-2";
    const label = (status: Status) => t(STATUS_LABEL[status]);

    function visit(query: Record<string, string | number | undefined>) {
        setError("");
        router.get(base, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setLoading(true),
            onError: (errors) => setError(Object.values(errors).join(" ")),
            onHttpException: (response) => {
                if (response.status === 403) {
                    setError(t("You do not have access to this history."));

                    return false;
                }
            },
            onFinish: () => setLoading(false),
        });
    }

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(
            new FormData(event.currentTarget).entries(),
        ) as Record<string, string>;
        visit(
            Object.fromEntries(
                Object.entries(values).filter(([, value]) => value !== ""),
            ),
        );
    }

    return (
        <main
            className="space-y-5 p-4 md:p-6"
            dir={direction}
            aria-busy={loading}
        >
            <Head title={t("Appointment history")} />
            <div className="flex flex-wrap items-start justify-between gap-2">
                <Heading
                    title={t("Appointment history")}
                    description={`${branch.name} · ${branch.time_zone}`}
                />
                <Link
                    href={appointmentsUrl}
                    className="text-sm underline underline-offset-4"
                >
                    {t("Back to appointments")}
                </Link>
            </div>
            <p className="text-sm text-muted-foreground" role="note">
                {t("This history is read-only and cannot be changed.")}
            </p>

            <form className="flex flex-wrap items-end gap-3" onSubmit={search}>
                <label className="grid gap-1">
                    {t("Search")}
                    <Input
                        name="q"
                        dir="auto"
                        maxLength={180}
                        defaultValue={filters.q ?? ""}
                        placeholder={t(
                            "Search by appointment number or patient",
                        )}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select
                        className={select}
                        name="status"
                        defaultValue={filters.status ?? ""}
                    >
                        <option value="">{t("All statuses")}</option>
                        {(Object.keys(STATUS_LABEL) as Status[]).map(
                            (status) => (
                                <option key={status} value={status}>
                                    {label(status)}
                                </option>
                            ),
                        )}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Recorded by")}
                    <select
                        className={select}
                        name="actor_id"
                        defaultValue={filters.actor_id ?? ""}
                    >
                        <option value="">{t("Everyone")}</option>
                        {actors.map((actor) => (
                            <option key={actor.id} value={actor.id}>
                                {actor.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("From")}
                    <Input
                        name="from"
                        type="date"
                        dir="ltr"
                        defaultValue={filters.from ?? ""}
                    />
                </label>
                <label className="grid gap-1">
                    {t("To")}
                    <Input
                        name="to"
                        type="date"
                        dir="ltr"
                        defaultValue={filters.to ?? ""}
                    />
                </label>
                {filters.appointment_id !== undefined && (
                    <input
                        type="hidden"
                        name="appointment_id"
                        value={filters.appointment_id}
                    />
                )}
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select
                        className={select}
                        name="sort"
                        defaultValue={filters.sort ?? "occurred_at"}
                    >
                        <option value="occurred_at">{t("Time")}</option>
                        <option value="appointment_no">{t("Number")}</option>
                        <option value="new_status">{t("Status")}</option>
                        <option value="actor">{t("Recorded by")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select
                        className={select}
                        name="dir"
                        defaultValue={filters.dir ?? "desc"}
                    >
                        <option value="desc">{t("Newest first")}</option>
                        <option value="asc">{t("Oldest first")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select
                        className={select}
                        name="per_page"
                        defaultValue={events.per_page}
                    >
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <Button type="submit" disabled={loading}>
                    {t("Search")}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    disabled={loading}
                    onClick={() => visit({})}
                >
                    {t("Reset")}
                </Button>
            </form>

            {filters.appointment_id !== undefined && (
                <p className="text-sm">
                    {t("Showing the history of one appointment.")}{" "}
                    <button
                        type="button"
                        className="underline underline-offset-4"
                        onClick={() => visit({})}
                    >
                        {t("Show all")}
                    </button>
                </p>
            )}

            {loading && <p role="status">{t("Loading...")}</p>}
            <InputError message={error} />

            {!loading && events.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">
                    {t("No history found.")}
                </p>
            ) : (
                <ol className="divide-y rounded-xl border" aria-live="polite">
                    {events.data.map((item) => (
                        <li key={item.id} className="space-y-1 p-4">
                            <b className="block" dir="auto">
                                <bdi>{item.patient_name}</bdi>{" "}
                                <bdi dir="ltr">({item.patient_no})</bdi>
                            </b>
                            <span className="block text-sm">
                                <bdi dir="ltr">{item.appointment_no}</bdi> ·{" "}
                                {item.previous_status === null
                                    ? t("Booked as :status", {
                                          status: label(item.new_status),
                                      })
                                    : t(":from → :to", {
                                          from: label(item.previous_status),
                                          to: label(item.new_status),
                                      })}
                            </span>
                            <span className="block text-sm text-muted-foreground">
                                <bdi dir="ltr">{item.occurred_at_local}</bdi> ·{" "}
                                {t("Recorded by :name", {
                                    name: item.actor_name,
                                })}
                            </span>
                            {abilities.note && item.note && (
                                <span className="block text-sm" dir="auto">
                                    {t("Note")}: {item.note}
                                </span>
                            )}
                        </li>
                    ))}
                </ol>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <Button
                    variant="outline"
                    disabled={loading || events.current_page <= 1}
                    onClick={() =>
                        visit({ ...filters, page: events.current_page - 1 })
                    }
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: events.current_page,
                        pages: events.last_page,
                    })}
                </span>
                <Button
                    variant="outline"
                    disabled={
                        loading || events.current_page >= events.last_page
                    }
                    onClick={() =>
                        visit({ ...filters, page: events.current_page + 1 })
                    }
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
