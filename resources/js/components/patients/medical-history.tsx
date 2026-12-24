import { useForm } from "@inertiajs/react";
import { useTrans } from "@/lib/i18n";

type Entry = {
    id: number;
    condition_id: number;
    onset_on: string;
    resolved_on: string | null;
    notes: string | null;
    status: "active" | "resolved" | "entered_in_error";
    history?: { from_status: Entry["status"] | null; to_status: Entry["status"]; previous_resolved_on: string | null; resolved_on: string | null; occurred_at: string; notes_changed: boolean }[];
};
export type MedicalHistory = {
    rows: Entry[];
    options: { id: number; name: string; active: boolean }[];
    canCreate: boolean;
    canUpdate: boolean;
};
const field = "block w-full min-w-0 rounded border bg-background p-2";
const button = "rounded bg-primary px-4 py-2 text-primary-foreground disabled:opacity-50";

function EntryForm({
    row,
    name,
    url,
    editable,
}: {
    row: Entry;
    name: string;
    url: string;
    editable: boolean;
}) {
    const { t } = useTrans();
    const form = useForm({
        notes: row.notes ?? "",
        status: row.status,
        resolved_on: row.resolved_on ?? "",
    });
    const labels = {
        active: t("Active"),
        resolved: t("Resolved"),
        entered_in_error: t("Entered in error"),
    };
    return (
        <article className="space-y-2 border-t pt-3">
            <h3 className="font-medium">
                <bdi>{name}</bdi> · {labels[row.status]}
            </h3>
            <p>
                {t("Onset date")} <bdi>{row.onset_on}</bdi>{" "}
                {row.resolved_on && (
                    <>
                        {t("Resolved date")} <bdi>{row.resolved_on}</bdi>
                    </>
                )}
            </p>
            {!!row.history?.length && <details>
                <summary>{t("Condition history")}</summary>
                <ol>{row.history.map((change, i) => <li key={i}>
                    <bdi>{change.occurred_at}</bdi> · {change.from_status && labels[change.from_status]} → {labels[change.to_status]}
                    {change.previous_resolved_on && <> · {t("Previous resolution")} <bdi>{change.previous_resolved_on}</bdi></>}
                    {change.resolved_on && <> · {t("Resolved date")} <bdi>{change.resolved_on}</bdi></>}
                    {change.notes_changed && <> · {t("Notes updated")}</>}
                </li>)}</ol>
            </details>}
            {editable && row.status !== "entered_in_error" ? (
                <form
                    className="grid gap-3 sm:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (
                            form.data.status === "entered_in_error" &&
                            !window.confirm(t("Mark entered in error"))
                        )
                            return;
                        form.put(url + "/" + row.id, { preserveScroll: true });
                    }}
                >
                    <label>
                        {t("Status")}
                        <select
                            className={field}
                            value={form.data.status}
                            onChange={(event) =>
                                form.setData({
                                    ...form.data,
                                    status: event.target.value as Entry["status"],
                                    resolved_on:
                                        event.target.value === "resolved"
                                            ? form.data.resolved_on
                                            : "",
                                })
                            }
                        >
                            {Object.entries(labels).map(([key, label]) => (
                                <option key={key} value={key}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </label>
                    {form.data.status === "resolved" && (
                        <label>
                            {t("Resolved date")}
                            <input
                                className={field}
                                required
                                type="date"
                                min={row.onset_on}
                                value={form.data.resolved_on}
                                onChange={(e) => form.setData("resolved_on", e.target.value)}
                            />
                        </label>
                    )}
                    <label className="sm:col-span-2">
                        {t("Notes")}
                        <textarea
                            dir="auto"
                            className={field}
                            maxLength={5000}
                            value={form.data.notes}
                            onChange={(e) => form.setData("notes", e.target.value)}
                        />
                    </label>
                    {form.hasErrors && <p role="alert">{Object.values(form.errors).join(" ")}</p>}
                    <button
                        className={button + " justify-self-start"}
                        disabled={form.processing || !form.isDirty}
                    >
                        {t(form.processing ? "Saving..." : "Save")}
                    </button>
                </form>
            ) : (
                <p dir="auto" className="whitespace-pre-wrap break-words">
                    {row.notes}
                </p>
            )}
        </article>
    );
}

export default function History({
    path,
    history,
    mutable,
}: {
    path: string;
    history: MedicalHistory;
    mutable: boolean;
}) {
    const { t } = useTrans();
    const form = useForm({ condition_id: "", onset_on: "", notes: "" });
    const url = path + "/medical-conditions";
    const choices = history.options.filter(
        (o) =>
            o.active &&
            !history.rows.some((r) => r.condition_id === o.id && r.status === "active"),
    );
    return (
        <section className="space-y-4 border-t pt-4">
            <h2 id="patient-conditions-title" className="text-lg font-semibold">{t("Patient medical conditions")}</h2>
            {!history.rows.length && <p>{t("No medical conditions found.")}</p>}
            {mutable && history.canCreate && !history.options.some((o) => o.active) && (
                <p>{t("No active conditions are available.")}</p>
            )}
            {mutable && history.canCreate && choices.length > 0 && (
                <form
                    className="grid gap-3 sm:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(url, { preserveScroll: true, onSuccess: () => form.reset() });
                    }}
                >
                    <label>
                        {t("Medical conditions")}
                        <select
                            className={field}
                            required
                            value={form.data.condition_id}
                            onChange={(e) => form.setData("condition_id", e.target.value)}
                        >
                            <option value="">—</option>
                            {choices.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label>
                        {t("Onset date")}
                        <input
                            className={field}
                            type="date"
                            required
                            value={form.data.onset_on}
                            onChange={(e) => form.setData("onset_on", e.target.value)}
                        />
                    </label>
                    <label className="sm:col-span-2">
                        {t("Notes")}
                        <textarea
                            className={field}
                            dir="auto"
                            maxLength={5000}
                            value={form.data.notes}
                            onChange={(e) => form.setData("notes", e.target.value)}
                        />
                    </label>
                    {form.hasErrors && <p role="alert">{Object.values(form.errors).join(" ")}</p>}
                    <button className={button + " justify-self-start"} disabled={form.processing}>
                        {t(form.processing ? "Saving..." : "Add medical condition")}
                    </button>
                </form>
            )}
            {history.rows.map((row) => (
                <EntryForm
                    key={row.id + "-" + row.status}
                    name={history.options.find((o) => o.id === row.condition_id)?.name ?? "—"}
                    row={row}
                    url={url}
                    editable={mutable && history.canUpdate}
                />
            ))}
        </section>
    );
}
