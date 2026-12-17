import { Head, Link, router, useForm } from "@inertiajs/react";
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

export type Appointment = {
    id: number;
    appointment_no: string;
    patient_id: number;
    patient_no: string;
    patient_name: string;
    dentist_id: number;
    dentist_name: string;
    clinic_service_id: number;
    service_name: string;
    room_id: number | null;
    room_code: string | null;
    status: Status;
    source: "staff" | "walk_in" | "online";
    starts_at: string;
    ends_at: string;
    starts_at_local: string;
    ends_at_local: string;
    pending_expires_at: string | null;
    lapsed: boolean;
    deleted_at: string | null;
    reason?: string | null;
};

type Options = {
    patients: { id: number; patient_no: string; name: string }[];
    dentists: { id: number; name: string }[];
    services: { id: number; name: string; minutes: number | null }[];
    rooms: { id: number; code: string; name: string }[];
};

type Props = {
    branch: { id: number; name: string; time_zone: string };
    appointments: Paginated<Appointment>;
    filters: {
        q?: string;
        status?: string;
        dentist_id?: number | string;
        date?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    options: Options;
    base: string;
    eventsUrl?: string | null;
    abilities: Record<
        "create" | "update" | "cancel" | "archive" | "restore" | "reason",
        boolean
    >;
};

type Editor = { mode: "create" } | { mode: "edit"; appointment: Appointment };
type Action =
    | "confirm"
    | "arrive"
    | "start"
    | "complete"
    | "no-show"
    | "expire"
    | "cancel"
    | "archive"
    | "restore";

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
const blank = {
    patient_id: "",
    source: "staff",
    status: "confirmed",
    hold_minutes: "30",
    dentist_id: "",
    clinic_service_id: "",
    room_id: "",
    starts_at_local: "",
    duration_minutes: "",
    reason: "",
};

function minutesBetween(from: string, to: string): number {
    const parse = (value: string) => Date.parse(value.replace(" ", "T") + "Z");

    return Math.round((parse(to) - parse(from)) / 60000);
}

/**
 * Appointments of one branch, in the branch time zone. Every status change is its own named button (confirm, check in,
 * start treatment, complete, no-show, expire, cancel, archive, restore); no status is chosen in a form. After check-in
 * only the room and the reason can change. The reason is shown and edited only with the reason permission. Times and
 * numbers always read left to right.
 */
export default function Appointments({
    branch,
    appointments,
    filters,
    options,
    base,
    eventsUrl = null,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const [patients, setPatients] = useState(options.patients);
    const form = useForm(blank);
    const select = "rounded border bg-background p-2";
    const canWrite = abilities.create || abilities.update || abilities.cancel;
    const formErrors = form.errors as Record<string, string | undefined>;
    const archived = filters.status === "archived";
    const edit = editor?.mode === "edit" ? editor.appointment : null;
    const walkIn = editor?.mode === "create" && form.data.source === "walk_in";
    const locked =
        edit !== null &&
        (edit.status === "arrived" || edit.status === "in_treatment");

    function visit(query: Record<string, string | number | undefined>) {
        router.get(base, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setLoading(true),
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

    async function findPatients(term: string) {
        try {
            const response = await fetch(
                `${base}/options?q=${encodeURIComponent(term)}`,
                { headers: { Accept: "application/json" } },
            );
            if (response.ok) {
                setPatients(((await response.json()) as Options).patients);
            }
        } catch {
            setError(t("The patient search failed. Try again."));
        }
    }

    function open(next: Editor) {
        form.clearErrors();
        setError("");
        if (next.mode === "edit") {
            const a = next.appointment;
            form.setData({
                ...blank,
                patient_id: String(a.patient_id),
                dentist_id: String(a.dentist_id),
                clinic_service_id: String(a.clinic_service_id),
                room_id: a.room_id === null ? "" : String(a.room_id),
                starts_at_local: a.starts_at_local.replace(" ", "T"),
                duration_minutes: String(
                    minutesBetween(a.starts_at, a.ends_at),
                ),
                reason: a.reason ?? "",
            });
        } else {
            form.setData({ ...blank });
        }
        setEditor(next);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const settings = {
            preserveScroll: true,
            onSuccess: () => setEditor(null),
        };
        if (edit !== null) {
            // Patient, source and status are fixed after booking, so they are never sent on update.
            form.transform((data) => ({
                dentist_id: data.dentist_id,
                clinic_service_id: data.clinic_service_id,
                room_id: data.room_id || null,
                starts_at_local: data.starts_at_local.replace("T", " "),
                duration_minutes: data.duration_minutes || null,
                ...(abilities.reason ? { reason: data.reason || null } : {}),
            }));
            form.put(`${base}/${edit.id}`, settings);
        } else {
            form.transform((data) => ({
                patient_id: data.patient_id,
                source: data.source,
                dentist_id: data.dentist_id,
                clinic_service_id: data.clinic_service_id,
                room_id: data.room_id || null,
                duration_minutes: data.duration_minutes || null,
                ...(data.source === "walk_in"
                    ? {}
                    : {
                          status: data.status,
                          starts_at_local: data.starts_at_local.replace(
                              "T",
                              " ",
                          ),
                          ...(data.status === "pending"
                              ? { hold_minutes: data.hold_minutes || null }
                              : {}),
                      }),
                ...(abilities.reason && data.reason
                    ? { reason: data.reason }
                    : {}),
            }));
            form.post(base, settings);
        }
    }

    function act(appointment: Appointment, action: Action, note?: string) {
        setError("");
        router.patch(
            `${base}/${appointment.id}/${action}`,
            note ? { note } : {},
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onError: (errors) => setError(Object.values(errors).join(" ")),
                onHttpException: (response) => {
                    if (response.status === 403) {
                        setError(t("You do not have access to this action."));

                        return false;
                    }
                },
                onFinish: () => setLoading(false),
            },
        );
    }

    const field = (name: keyof typeof blank | "starts_at_local") => (
        <InputError message={formErrors[name]} />
    );

    const button = (
        appointment: Appointment,
        action: Action,
        label: string,
        confirmText?: string,
    ) => (
        <Button
            key={action}
            size="sm"
            variant="outline"
            onClick={() => {
                if (confirmText !== undefined && !window.confirm(confirmText)) {
                    return;
                }
                // Cancel and no-show may carry a private note for the history, only for users who may use the reason.
                const note =
                    abilities.reason &&
                    (action === "cancel" || action === "no-show")
                        ? (
                              window.prompt(
                                  t("Note for the history (optional)"),
                              ) ?? ""
                          ).trim()
                        : "";
                act(appointment, action, note || undefined);
            }}
        >
            {label}
        </Button>
    );

    function actions(a: Appointment) {
        if (a.deleted_at) {
            return abilities.restore
                ? [button(a, "restore", t("Restore"))]
                : [];
        }
        const list = [];
        const update = abilities.update;
        if (
            update &&
            !["completed", "cancelled", "no_show", "expired"].includes(a.status)
        ) {
            list.push(
                <Button
                    key="edit"
                    size="sm"
                    variant="outline"
                    onClick={() => open({ mode: "edit", appointment: a })}
                >
                    {t("Edit")}
                </Button>,
            );
        }
        if (update && a.status === "pending") {
            list.push(button(a, "confirm", t("Confirm")));
            if (a.lapsed) {
                list.push(button(a, "expire", t("Expire")));
            }
        }
        if (update && a.status === "confirmed") {
            list.push(button(a, "arrive", t("Check in")));
            list.push(button(a, "no-show", t("Mark no-show")));
        }
        if (update && a.status === "arrived") {
            list.push(button(a, "start", t("Start treatment")));
        }
        if (update && a.status === "in_treatment") {
            list.push(button(a, "complete", t("Complete")));
        }
        if (
            abilities.cancel &&
            ["pending", "confirmed", "arrived"].includes(a.status)
        ) {
            list.push(
                button(
                    a,
                    "cancel",
                    t("Cancel appointment"),
                    t("Cancel this appointment? This cannot be undone."),
                ),
            );
        }
        if (
            abilities.archive &&
            ["cancelled", "no_show", "expired"].includes(a.status)
        ) {
            list.push(
                button(
                    a,
                    "archive",
                    t("Archive"),
                    t(
                        "Archive this appointment? It can be restored later in the same state.",
                    ),
                ),
            );
        }

        return list;
    }

    return (
        <main
            className="space-y-5 p-4 md:p-6"
            dir={direction}
            aria-busy={loading}
        >
            <Head title={t("Appointments")} />
            <div className="flex flex-wrap items-start justify-between gap-2">
                <Heading
                    title={t("Appointments")}
                    description={`${branch.name} · ${branch.time_zone}`}
                />
                {abilities.create && editor === null && (
                    <Button onClick={() => open({ mode: "create" })}>
                        {t("Book appointment")}
                    </Button>
                )}
            </div>
            {!canWrite && (
                <p className="text-sm text-muted-foreground" role="note">
                    {t("You can view appointments but not change them.")}
                </p>
            )}

            {editor !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                >
                    <h2 className="font-semibold">
                        {edit ? t("Edit appointment") : t("Book appointment")}
                    </h2>
                    {edit ? (
                        <p>
                            <b dir="auto">
                                <bdi>{edit.patient_name}</bdi>
                            </b>{" "}
                            · <bdi dir="ltr">{edit.appointment_no}</bdi>
                        </p>
                    ) : (
                        <>
                            <label className="grid gap-1">
                                {t("Find patient")}
                                <Input
                                    dir="auto"
                                    maxLength={80}
                                    placeholder={t("Name or patient number")}
                                    onChange={(event) =>
                                        void findPatients(event.target.value)
                                    }
                                />
                            </label>
                            <label className="grid gap-1">
                                {t("Patient")}
                                <select
                                    className={select}
                                    value={form.data.patient_id}
                                    onChange={(event) =>
                                        form.setData(
                                            "patient_id",
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">
                                        {t("Select a patient")}
                                    </option>
                                    {patients.map((patient) => (
                                        <option
                                            key={patient.id}
                                            value={patient.id}
                                        >
                                            {patient.patient_no} {patient.name}
                                        </option>
                                    ))}
                                </select>
                                {field("patient_id")}
                            </label>
                            <div className="flex flex-wrap gap-3">
                                <label className="grid gap-1">
                                    {t("Booking type")}
                                    <select
                                        className={select}
                                        value={form.data.source}
                                        onChange={(event) =>
                                            form.setData(
                                                "source",
                                                event.target.value,
                                            )
                                        }
                                    >
                                        <option value="staff">
                                            {t("Scheduled")}
                                        </option>
                                        <option value="walk_in">
                                            {t("Walk-in (starts now)")}
                                        </option>
                                    </select>
                                    {field("source")}
                                </label>
                                {!walkIn && (
                                    <label className="grid gap-1">
                                        {t("Start as")}
                                        <select
                                            className={select}
                                            value={form.data.status}
                                            onChange={(event) =>
                                                form.setData(
                                                    "status",
                                                    event.target.value,
                                                )
                                            }
                                        >
                                            <option value="confirmed">
                                                {t("Confirmed")}
                                            </option>
                                            <option value="pending">
                                                {t("Pending hold")}
                                            </option>
                                        </select>
                                        {field("status")}
                                    </label>
                                )}
                                {!walkIn && form.data.status === "pending" && (
                                    <label className="grid gap-1">
                                        {t("Hold (minutes)")}
                                        <Input
                                            type="number"
                                            dir="ltr"
                                            min={5}
                                            max={1440}
                                            value={form.data.hold_minutes}
                                            onChange={(event) =>
                                                form.setData(
                                                    "hold_minutes",
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        {field("hold_minutes")}
                                    </label>
                                )}
                            </div>
                        </>
                    )}
                    <label className="grid gap-1">
                        {t("Dentist")}
                        <select
                            className={select}
                            disabled={locked}
                            value={form.data.dentist_id}
                            onChange={(event) =>
                                form.setData("dentist_id", event.target.value)
                            }
                        >
                            <option value="">{t("Select a dentist")}</option>
                            {options.dentists.map((dentist) => (
                                <option key={dentist.id} value={dentist.id}>
                                    {dentist.name}
                                </option>
                            ))}
                        </select>
                        {field("dentist_id")}
                    </label>
                    <label className="grid gap-1">
                        {t("Service")}
                        <select
                            className={select}
                            disabled={locked}
                            value={form.data.clinic_service_id}
                            onChange={(event) =>
                                form.setData(
                                    "clinic_service_id",
                                    event.target.value,
                                )
                            }
                        >
                            <option value="">{t("Select a service")}</option>
                            {options.services.map((service) => (
                                <option key={service.id} value={service.id}>
                                    {service.name}
                                </option>
                            ))}
                        </select>
                        {field("clinic_service_id")}
                    </label>
                    <label className="grid gap-1">
                        {t("Room (optional)")}
                        <select
                            className={select}
                            value={form.data.room_id}
                            onChange={(event) =>
                                form.setData("room_id", event.target.value)
                            }
                        >
                            <option value="">{t("No room")}</option>
                            {options.rooms.map((room) => (
                                <option key={room.id} value={room.id}>
                                    {room.code} {room.name}
                                </option>
                            ))}
                        </select>
                        {field("room_id")}
                    </label>
                    {!walkIn && (
                        <div className="flex flex-wrap gap-3">
                            <label className="grid gap-1">
                                {t("Start (branch time)")}
                                <Input
                                    type="datetime-local"
                                    dir="ltr"
                                    disabled={locked}
                                    value={form.data.starts_at_local}
                                    onChange={(event) =>
                                        form.setData(
                                            "starts_at_local",
                                            event.target.value,
                                        )
                                    }
                                />
                                {field("starts_at_local")}
                            </label>
                            <label className="grid gap-1">
                                {t("Length (minutes, optional)")}
                                <Input
                                    type="number"
                                    dir="ltr"
                                    min={5}
                                    max={480}
                                    step={5}
                                    disabled={locked}
                                    value={form.data.duration_minutes}
                                    onChange={(event) =>
                                        form.setData(
                                            "duration_minutes",
                                            event.target.value,
                                        )
                                    }
                                />
                                {field("duration_minutes")}
                            </label>
                        </div>
                    )}
                    {abilities.reason && (
                        <label className="grid gap-1">
                            {t("Reason (private)")}
                            <textarea
                                className={select}
                                dir="auto"
                                maxLength={2000}
                                rows={3}
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData("reason", event.target.value)
                                }
                            />
                            {field("reason")}
                        </label>
                    )}
                    <InputError
                        message={
                            formErrors.request ??
                            formErrors.status ??
                            formErrors.branch
                        }
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {edit ? t("Update") : t("Save")}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setEditor(null)}
                        >
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}

            <form className="flex flex-wrap items-end gap-3" onSubmit={search}>
                <label className="grid gap-1">
                    {t("Search")}
                    <Input
                        name="q"
                        dir="auto"
                        maxLength={180}
                        defaultValue={filters.q ?? ""}
                        placeholder={t(
                            "Search by patient, dentist or appointment number",
                        )}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Date")}
                    <Input
                        name="date"
                        type="date"
                        dir="ltr"
                        defaultValue={filters.date ?? ""}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Dentist")}
                    <select
                        className={select}
                        name="dentist_id"
                        defaultValue={filters.dentist_id ?? ""}
                    >
                        <option value="">{t("All dentists")}</option>
                        {options.dentists.map((dentist) => (
                            <option key={dentist.id} value={dentist.id}>
                                {dentist.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select
                        className={select}
                        name="status"
                        defaultValue={filters.status ?? "all"}
                    >
                        <option value="all">{t("All unarchived")}</option>
                        {(Object.keys(STATUS_LABEL) as Status[]).map(
                            (status) => (
                                <option key={status} value={status}>
                                    {t(STATUS_LABEL[status])}
                                </option>
                            ),
                        )}
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select
                        className={select}
                        name="sort"
                        defaultValue={filters.sort ?? "starts_at"}
                    >
                        <option value="starts_at">{t("Start time")}</option>
                        <option value="appointment_no">{t("Number")}</option>
                        <option value="status">{t("Status")}</option>
                        <option value="patient">{t("Patient")}</option>
                        <option value="dentist">{t("Dentist")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select
                        className={select}
                        name="dir"
                        defaultValue={filters.dir ?? "asc"}
                    >
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select
                        className={select}
                        name="per_page"
                        defaultValue={appointments.per_page}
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

            {loading && <p role="status">{t("Loading...")}</p>}
            <InputError message={error} />

            {!loading && appointments.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">
                    {t("No appointments found.")}
                </p>
            ) : (
                <ul className="divide-y rounded-xl border" aria-live="polite">
                    {appointments.data.map((a) => (
                        <li
                            key={a.id}
                            className="flex flex-wrap items-center justify-between gap-3 p-4"
                        >
                            <span className="space-y-1">
                                <b className="block" dir="auto">
                                    <bdi>{a.patient_name}</bdi>{" "}
                                    <bdi dir="ltr">({a.patient_no})</bdi>
                                </b>
                                <span className="block text-sm">
                                    <bdi dir="ltr">
                                        {a.starts_at_local}–{a.ends_at_local}
                                    </bdi>{" "}
                                    · <bdi>{a.dentist_name}</bdi> ·{" "}
                                    <bdi>{a.service_name}</bdi>
                                    {a.room_code && (
                                        <>
                                            {" "}
                                            · <bdi dir="ltr">{a.room_code}</bdi>
                                        </>
                                    )}
                                </span>
                                <span className="block text-sm text-muted-foreground">
                                    <bdi dir="ltr">{a.appointment_no}</bdi> ·{" "}
                                    {a.deleted_at
                                        ? `${t("Archived")} (${t(STATUS_LABEL[a.status])})`
                                        : t(STATUS_LABEL[a.status])}
                                    {a.source === "walk_in" &&
                                        ` · ${t("Walk-in")}`}
                                    {a.status === "pending" && a.lapsed && (
                                        <> · {t("The hold has lapsed")}</>
                                    )}
                                </span>
                                {abilities.reason && a.reason && (
                                    <span className="block text-sm" dir="auto">
                                        {t("Reason")}: {a.reason}
                                    </span>
                                )}
                            </span>
                            <span className="flex flex-wrap gap-2">
                                {actions(a)}
                                {eventsUrl && (
                                    <Link
                                        href={`${eventsUrl}?appointment_id=${a.id}`}
                                        className="self-center text-sm underline underline-offset-4"
                                    >
                                        {t("History")}
                                    </Link>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {archived && appointments.data.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {t("Restoring an appointment keeps its state.")}
                </p>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <Button
                    variant="outline"
                    disabled={loading || appointments.current_page <= 1}
                    onClick={() =>
                        visit({
                            ...filters,
                            page: appointments.current_page - 1,
                        })
                    }
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: appointments.current_page,
                        pages: appointments.last_page,
                    })}
                </span>
                <Button
                    variant="outline"
                    disabled={
                        loading ||
                        appointments.current_page >= appointments.last_page
                    }
                    onClick={() =>
                        visit({
                            ...filters,
                            page: appointments.current_page + 1,
                        })
                    }
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
