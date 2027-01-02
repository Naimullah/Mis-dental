import ModuleTable from "@/components/module-table";
import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export type Schedule = {
    id: number;
    dentist_id: number;
    dentist_first_name: string;
    dentist_last_name: string;
    weekday: number;
    starts_at_local: string;
    ends_at_local: string;
    slot_minutes: number;
    effective_from: string;
    effective_to: string | null;
    status: "active" | "inactive";
    room_id: number | null;
    room_code: string | null;
    deleted_at: string | null;
};

type Props = {
    branch: { id: number; name: string };
    schedules: Paginated<Schedule>;
    timeOff?: {
        id: number;
        first_name: string;
        last_name: string;
        starts_at: string;
        ends_at: string;
        approval_status: "pending" | "approved";
    }[];
    filters: {
        q?: string;
        status?: string;
        weekday?: number | string;
        dentist_id?: number | string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    options: {
        dentists: { id: number; name: string }[];
        rooms: { id: number; code: string; name: string }[];
    };
    base: string;
    abilities: Record<"create" | "update" | "archive" | "restore", boolean>;
};

type Editor = { mode: "create" } | { mode: "edit"; schedule: Schedule };

const DAYS = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
const blank = {
    dentist_id: "",
    weekday: "1",
    starts_at_local: "08:00",
    ends_at_local: "12:00",
    slot_minutes: "30",
    effective_from: "",
    effective_to: "",
    room_id: "",
};

/**
 * Weekly periods of the dentists of one branch (weekday ISO 1 to 7, branch-local times). Dentist and weekday are set
 * at creation and then read-only. Each state change is its own button: activate, deactivate, archive (inactive only)
 * and restore (returns the schedule inactive). Times and codes always read left to right.
 */
export default function DentistSchedules({
    branch,
    schedules,
    timeOff = [],
    filters,
    options,
    base,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const form = useForm(blank);
    const select = "rounded border bg-background p-2";
    const [showLeave, setShowLeave] = useState(false);
    const [leaveError, setLeaveError] = useState("");
    const leaveAction = (suffix: string, data: Record<string, string> = {}) => {
        router.visit(base + "/time-off" + suffix, {
            method: suffix ? "patch" : "post",
            data,
            preserveScroll: true,
            preserveState: true,
            onStart: () => { setLoading(true); setLeaveError(""); },
            onFinish: () => setLoading(false),
            onSuccess: () => setShowLeave(false),
            onError: issues => setLeaveError(String(Object.values(issues)[0])),
        });
    };
    const canWrite = Object.values(abilities).some(Boolean);
    const formErrors = form.errors as Record<string, string | undefined>;
    const order = direction === "rtl" ? [6, 7, 1, 2, 3, 4, 5] : [1, 2, 3, 4, 5, 6, 7];
    const day = (n: number) => t(DAYS[n - 1] ?? "");
    const archived = filters.status === "archived";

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
        const values = Object.fromEntries(new FormData(event.currentTarget).entries()) as Record<
            string,
            string
        >;
        visit(Object.fromEntries(Object.entries(values).filter(([, value]) => value !== "")));
    }

    function open(next: Editor) {
        form.clearErrors();
        setError("");
        if (next.mode === "edit") {
            const s = next.schedule;
            form.setData({
                dentist_id: String(s.dentist_id),
                weekday: String(s.weekday),
                starts_at_local: s.starts_at_local,
                ends_at_local: s.ends_at_local,
                slot_minutes: String(s.slot_minutes),
                effective_from: s.effective_from.slice(0, 10),
                effective_to: s.effective_to?.slice(0, 10) ?? "",
                room_id: s.room_id === null ? "" : String(s.room_id),
            });
        } else {
            form.setData({ ...blank });
        }
        setEditor(next);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditor(null),
        };
        if (editor?.mode === "edit") {
            // Dentist and weekday are fixed after creation, so they are never sent on update.
            form.transform(({ dentist_id, weekday, ...rest }) => {
                void dentist_id;
                void weekday;

                return {
                    ...rest,
                    effective_to: rest.effective_to || null,
                    room_id: rest.room_id || null,
                };
            });
            form.put(`${base}/${editor.schedule.id}`, options);
        } else {
            form.transform((data) => ({
                ...data,
                effective_to: data.effective_to || null,
                room_id: data.room_id || null,
            }));
            form.post(base, options);
        }
    }

    function act(schedule: Schedule, action: "activate" | "deactivate" | "archive" | "restore") {
        setError("");
        router.patch(
            `${base}/${schedule.id}/${action}`,
            {},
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

    const field = (name: keyof typeof blank) => <InputError message={formErrors[name]} />;

    return (
        <main className="module-index" dir={direction} aria-busy={loading}>
            <Head title={t("Dentist schedules")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Dentist schedules")} description={branch.name} />
                {abilities.create && editor === null && (
                    <Button onClick={() => open({ mode: "create" })}>{t("Add schedule")}</Button>
                )}
            </div>
            <section className="space-y-2 rounded border p-3">
                <h2 className="font-medium">{t("Dentist time off")}</h2>
                {abilities.create && (
                    <Button disabled={loading} variant="outline" onClick={() => setShowLeave(!showLeave)}>
                        {showLeave ? t("Cancel") : t("Request time off")}
                    </Button>
                )}
                {showLeave && abilities.create && (
                    <form className="flex flex-wrap items-end gap-3" onSubmit={(event) => {
                        event.preventDefault();
                        leaveAction("", Object.fromEntries(new FormData(event.currentTarget)) as Record<string, string>);
                    }}>
                        <label>{t("Dentist")}
                            <select className={select} name="dentist_id" required defaultValue="">
                                <option value=""/>
                                {options.dentists.map(d => <option key={d.id} value={d.id}>{d.name}</option>)}
                            </select>
                        </label>
                        <label>{t("Start")}<Input type="datetime-local" name="starts_at_local" required /></label>
                        <label>{t("End")}<Input type="datetime-local" name="ends_at_local" required /></label>
                        <Button disabled={loading}>{t("Save")}</Button>
                    </form>
                )}
                {leaveError && <p className="text-destructive" role="alert">{leaveError}</p>}
                {timeOff.map(item => (
                    <div className="flex flex-wrap items-center gap-3 text-sm" key={item.id}>
                        <span>{item.first_name} {item.last_name}</span>
                        <bdi dir="ltr">{item.starts_at} – {item.ends_at}</bdi>
                        {item.approval_status === "pending" ? t("Pending") : t("Approved")}
                        {abilities.update && <>
                            {item.approval_status === "pending" && <Button disabled={loading} size="sm" onClick={() => leaveAction("/" + item.id + "/approved")}>{t("Approve")}</Button>}
                            <Button disabled={loading} size="sm" variant="outline" onClick={() => leaveAction("/" + item.id + "/cancelled")}>{t("Cancel time off")}</Button>
                        </>}
                    </div>
                ))}
            </section>
            {!canWrite && (
                <p className="text-sm text-muted-foreground" role="note">
                    {t("You can view schedules but not change them.")}
                </p>
            )}

            {editor !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                >
                    <h2 className="font-semibold">
                        {editor.mode === "edit" ? t("Edit schedule") : t("Add schedule")}
                    </h2>
                    {editor.mode === "edit" ? (
                        <p>
                            <b dir="auto">
                                <bdi>
                                    {editor.schedule.dentist_first_name}{" "}
                                    {editor.schedule.dentist_last_name}
                                </bdi>
                            </b>{" "}
                            · {day(editor.schedule.weekday)}
                        </p>
                    ) : (
                        <>
                            <label className="grid gap-1">
                                {t("Dentist")}
                                <select
                                    className={select}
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
                                {t("Weekday")}
                                <select
                                    className={select}
                                    value={form.data.weekday}
                                    onChange={(event) =>
                                        form.setData("weekday", event.target.value)
                                    }
                                >
                                    {order.map((n) => (
                                        <option key={n} value={n}>
                                            {day(n)}
                                        </option>
                                    ))}
                                </select>
                                {field("weekday")}
                            </label>
                        </>
                    )}
                    <div className="flex flex-wrap gap-3">
                        <label className="grid gap-1">
                            {t("Start time")}
                            <Input
                                type="time"
                                dir="ltr"
                                value={form.data.starts_at_local}
                                onChange={(event) =>
                                    form.setData("starts_at_local", event.target.value)
                                }
                            />
                            {field("starts_at_local")}
                        </label>
                        <label className="grid gap-1">
                            {t("End time")}
                            <Input
                                type="time"
                                dir="ltr"
                                value={form.data.ends_at_local}
                                onChange={(event) =>
                                    form.setData("ends_at_local", event.target.value)
                                }
                            />
                            {field("ends_at_local")}
                        </label>
                        <label className="grid gap-1">
                            {t("Slot length (minutes)")}
                            <Input
                                type="number"
                                dir="ltr"
                                min={5}
                                max={120}
                                step={5}
                                value={form.data.slot_minutes}
                                onChange={(event) =>
                                    form.setData("slot_minutes", event.target.value)
                                }
                            />
                            {field("slot_minutes")}
                        </label>
                    </div>
                    <div className="flex flex-wrap gap-3">
                        <label className="grid gap-1">
                            {t("Starts on")}
                            <Input
                                type="date"
                                dir="ltr"
                                value={form.data.effective_from}
                                onChange={(event) =>
                                    form.setData("effective_from", event.target.value)
                                }
                            />
                            {field("effective_from")}
                        </label>
                        <label className="grid gap-1">
                            {t("Ends on (optional)")}
                            <Input
                                type="date"
                                dir="ltr"
                                value={form.data.effective_to}
                                onChange={(event) =>
                                    form.setData("effective_to", event.target.value)
                                }
                            />
                            {field("effective_to")}
                        </label>
                    </div>
                    <label className="grid gap-1">
                        {t("Room (optional)")}
                        <select
                            className={select}
                            value={form.data.room_id}
                            onChange={(event) => form.setData("room_id", event.target.value)}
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
                    <InputError
                        message={formErrors.schedule ?? formErrors.request ?? formErrors.status}
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {editor.mode === "edit" ? t("Update") : t("Save")}
                        </Button>
                        <Button type="button" variant="outline" onClick={() => setEditor(null)}>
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
                        placeholder={t("Search by dentist or registration number")}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select className={select} name="status" defaultValue={filters.status ?? "all"}>
                        <option value="all">{t("All unarchived")}</option>
                        <option value="active">{t("Active")}</option>
                        <option value="inactive">{t("Inactive")}</option>
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Weekday")}
                    <select className={select} name="weekday" defaultValue={filters.weekday ?? ""}>
                        <option value="">{t("All weekdays")}</option>
                        {order.map((n) => (
                            <option key={n} value={n}>
                                {day(n)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select className={select} name="sort" defaultValue={filters.sort ?? "weekday"}>
                        <option value="weekday">{t("Weekday")}</option>
                        <option value="starts_at_local">{t("Start time")}</option>
                        <option value="effective_from">{t("Starts on")}</option>
                        <option value="status">{t("Status")}</option>
                        <option value="dentist">{t("Dentist")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select className={select} name="dir" defaultValue={filters.dir ?? "asc"}>
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select className={select} name="per_page" defaultValue={schedules.per_page}>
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

            {!loading && schedules.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">
                    {t("No dentist schedules found.")}
                </p>
            ) : (
                <ModuleTable headings={[t("Dentist"), t("Time"), t("Status"), t("Actions")]}>
                    {schedules.data.map((schedule) => (
                        <tr key={schedule.id}>
                            <td>
                                <b className="block" dir="auto">
                                    <bdi>
                                        {schedule.dentist_first_name} {schedule.dentist_last_name}
                                    </bdi>
                                </b>
                            </td>
                            <td>
                                <span className="block text-sm">
                                    {day(schedule.weekday)} ·{" "}
                                    <bdi dir="ltr">
                                        {schedule.starts_at_local}–{schedule.ends_at_local}
                                    </bdi>{" "}
                                    ·{" "}
                                    {t("Slots of :minutes minutes", {
                                        minutes: schedule.slot_minutes,
                                    })}
                                </span>
                            </td>
                            <td>
                                <span className="block text-sm text-muted-foreground">
                                    {t("From :date", {
                                        date: schedule.effective_from.slice(0, 10),
                                    })}{" "}
                                    ·{" "}
                                    {schedule.effective_to
                                        ? t("until :date", {
                                              date: schedule.effective_to.slice(0, 10),
                                          })
                                        : t("No end date")}
                                    {schedule.room_code && (
                                        <>
                                            {" "}
                                            · <bdi dir="ltr">{schedule.room_code}</bdi>
                                        </>
                                    )}{" "}
                                    ·{" "}
                                    {schedule.deleted_at
                                        ? t("Archived")
                                        : schedule.status === "active"
                                          ? t("Active")
                                          : t("Inactive")}
                                </span>
                            </td>
                            <td>
                                <span className="flex flex-wrap gap-2">
                                    {!schedule.deleted_at && abilities.update && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => open({ mode: "edit", schedule })}
                                        >
                                            {t("Edit")}
                                        </Button>
                                    )}
                                    {!schedule.deleted_at &&
                                        abilities.update &&
                                        (schedule.status === "inactive" ? (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => act(schedule, "activate")}
                                            >
                                                {t("Activate")}
                                            </Button>
                                        ) : (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => act(schedule, "deactivate")}
                                            >
                                                {t("Deactivate")}
                                            </Button>
                                        ))}
                                    {!schedule.deleted_at &&
                                        abilities.archive &&
                                        schedule.status === "inactive" && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => {
                                                    if (
                                                        window.confirm(
                                                            t(
                                                                "Archive this schedule? It can be restored later as inactive.",
                                                            ),
                                                        )
                                                    ) {
                                                        act(schedule, "archive");
                                                    }
                                                }}
                                            >
                                                {t("Archive")}
                                            </Button>
                                        )}
                                    {schedule.deleted_at && abilities.restore && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => act(schedule, "restore")}
                                        >
                                            {t("Restore")}
                                        </Button>
                                    )}
                                </span>
                            </td>
                        </tr>
                    ))}
                </ModuleTable>
            )}
            {archived && schedules.data.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {t("Restoring a schedule returns it inactive.")}
                </p>
            )}

            <div className="module-pagination flex flex-wrap items-center gap-4">
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || schedules.current_page <= 1}
                    onClick={() => visit({ ...filters, page: schedules.current_page - 1 })}
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: schedules.current_page,
                        pages: schedules.last_page,
                    })}
                </span>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || schedules.current_page >= schedules.last_page}
                    onClick={() => visit({ ...filters, page: schedules.current_page + 1 })}
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
