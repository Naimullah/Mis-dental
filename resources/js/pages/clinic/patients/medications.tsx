import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Status = "active" | "stopped" | "entered_in_error";

export type Medication = {
    id: number;
    medication_name: string;
    dose_text: string;
    frequency_text: string;
    started_on: string;
    ended_on: string | null;
    status: Status;
};

type Props = {
    patient: { id: number; patient_no: string; name: string };
    path: string;
    medications: {
        data: Medication[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: {
        pm_q?: string | null;
        pm_status?: string | null;
        pm_sort?: string | null;
        pm_direction?: string | null;
    };
    canCreate: boolean;
    canUpdate: boolean;
};

/**
 * One named button per action. Medication name, dose and frequency are clinical wording shown exactly as
 * entered (dir="auto", never translated); only the labels around them are translated.
 */
export default function PatientMedications({
    patient,
    path,
    medications,
    filters,
    canCreate,
    canUpdate,
}: Props) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<number | "new" | null>(null);
    const [stopping, setStopping] = useState<number | null>(null);
    const [endedOn, setEndedOn] = useState("");
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const form = useForm({
        medication_name: "",
        dose_text: "",
        frequency_text: "",
        started_on: "",
    });
    const actions = `${path}/medications`;

    const statusLabel: Record<Status, string> = {
        active: t("Active"),
        stopped: t("Stopped"),
        entered_in_error: t("Entered in error"),
    };

    function open(row?: Medication) {
        form.clearErrors();
        setError("");
        setStopping(null);
        form.setData(
            row
                ? {
                      medication_name: row.medication_name,
                      dose_text: row.dose_text,
                      frequency_text: row.frequency_text,
                      started_on: row.started_on,
                  }
                : {
                      medication_name: "",
                      dose_text: "",
                      frequency_text: "",
                      started_on: "",
                  },
        );
        setEditing(row?.id ?? "new");
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        };
        if (editing === "new") {
            form.post(actions, options);
        } else {
            // The name is fixed after creation, so it is never sent on update.
            form.transform(({ dose_text, frequency_text, started_on }) => ({
                dose_text,
                frequency_text,
                started_on,
            }));
            form.put(`${actions}/${editing}`, options);
        }
    }

    function visit(run: (options: object) => void, done?: () => void) {
        setError("");
        run({
            preserveScroll: true,
            onStart: () => setLoading(true),
            onSuccess: () => done?.(),
            onError: (errors: Record<string, string>) =>
                setError(Object.values(errors).join(" ")),
            onFinish: () => setLoading(false),
        });
    }

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(
            new FormData(event.currentTarget).entries(),
        ) as Record<string, string>;
        visit((options) =>
            router.get(`${actions}`, values, {
                ...options,
                preserveState: true,
            }),
        );
    }

    const select = "rounded border bg-background p-2";
    const editingRow =
        typeof editing === "number"
            ? medications.data.find((row) => row.id === editing)
            : undefined;

    return (
        <main
            className="module-index"
            dir={direction}
            aria-busy={loading}
        >
            <Head title={t("Medications")} />
            <Link className="underline" href={path}>
                {t("Back to patient profile")}
            </Link>
            <div className="flex flex-wrap items-start justify-between gap-2">
                <Heading
                    title={t("Medications")}
                    description={`${patient.patient_no} · ${patient.name}`}
                />
                {canCreate && editing === null && (
                    <Button onClick={() => open()}>
                        {t("Record medication")}
                    </Button>
                )}
            </div>

            <form className="flex flex-wrap items-end gap-3" onSubmit={search}>
                <label className="grid gap-1">
                    {t("Search")}
                    <Input
                        name="pm_q"
                        maxLength={180}
                        dir="auto"
                        defaultValue={filters.pm_q ?? ""}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select
                        className={select}
                        name="pm_status"
                        defaultValue={filters.pm_status ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {(Object.keys(statusLabel) as Status[]).map((key) => (
                            <option key={key} value={key}>
                                {statusLabel[key]}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select
                        className={select}
                        name="pm_sort"
                        defaultValue={filters.pm_sort ?? "status"}
                    >
                        <option value="status">{t("Status")}</option>
                        <option value="medication_name">
                            {t("Medication")}
                        </option>
                        <option value="started_on">{t("Start date")}</option>
                        <option value="ended_on">{t("End date")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Direction")}
                    <select
                        className={select}
                        name="pm_direction"
                        defaultValue={filters.pm_direction ?? "asc"}
                    >
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <Button type="submit" variant="outline" disabled={loading}>
                    {t("Search")}
                </Button>
            </form>

            {loading && <p role="status">{t("Loading")}</p>}
            <InputError message={error} />

            {medications.data.length === 0 ? (
                <p>{t("No medications recorded.")}</p>
            ) : (
                <ul className="space-y-2">
                    {medications.data.map((row) => (
                        <li
                            key={row.id}
                            className="space-y-2 rounded border p-3"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="space-y-1">
                                    <b className="block" dir="auto">
                                        <bdi>{row.medication_name}</bdi>
                                    </b>
                                    <span className="block text-sm" dir="auto">
                                        {t("Dose")}: <bdi>{row.dose_text}</bdi>
                                    </span>
                                    <span className="block text-sm" dir="auto">
                                        {t("Frequency")}:{" "}
                                        <bdi>{row.frequency_text}</bdi>
                                    </span>
                                    <span className="block text-sm text-muted-foreground">
                                        {statusLabel[row.status]} ·{" "}
                                        {t("Started")}:{" "}
                                        <bdi>{row.started_on}</bdi>
                                        {row.ended_on && (
                                            <>
                                                {" · "}
                                                {t("Ended")}:{" "}
                                                <bdi>{row.ended_on}</bdi>
                                            </>
                                        )}
                                    </span>
                                </span>
                                {canUpdate &&
                                    row.status !== "entered_in_error" && (
                                        <span className="flex flex-wrap gap-2">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() => open(row)}
                                            >
                                                {t("Edit")}
                                            </Button>
                                            {row.status === "active" ? (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() => {
                                                        setEditing(null);
                                                        setEndedOn("");
                                                        setStopping(row.id);
                                                    }}
                                                >
                                                    {t("Stop")}
                                                </Button>
                                            ) : (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        visit((options) =>
                                                            router.patch(
                                                                `${actions}/${row.id}/resume`,
                                                                {},
                                                                options,
                                                            ),
                                                        )
                                                    }
                                                >
                                                    {t("Resume")}
                                                </Button>
                                            )}
                                            <Button
                                                size="sm"
                                                variant="destructive"
                                                onClick={() => {
                                                    if (
                                                        window.confirm(
                                                            t(
                                                                "Mark this medication as entered in error? This cannot be undone.",
                                                            ),
                                                        )
                                                    )
                                                        visit((options) =>
                                                            router.patch(
                                                                `${actions}/${row.id}/mark-entered-in-error`,
                                                                {},
                                                                options,
                                                            ),
                                                        );
                                                }}
                                            >
                                                {t("Mark entered in error")}
                                            </Button>
                                        </span>
                                    )}
                            </div>
                            {stopping === row.id && (
                                <form
                                    className="flex flex-wrap items-end gap-2"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        visit(
                                            (options) =>
                                                router.patch(
                                                    `${actions}/${row.id}/stop`,
                                                    { ended_on: endedOn },
                                                    options,
                                                ),
                                            () => setStopping(null),
                                        );
                                    }}
                                >
                                    <label className="grid gap-1">
                                        {t("End date")}
                                        <Input
                                            type="date"
                                            required
                                            min={row.started_on}
                                            value={endedOn}
                                            onChange={(event) =>
                                                setEndedOn(event.target.value)
                                            }
                                        />
                                    </label>
                                    <Button type="submit" disabled={loading}>
                                        {t("Stop medication")}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setStopping(null)}
                                    >
                                        {t("Cancel")}
                                    </Button>
                                </form>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            <div className="module-pagination flex gap-3">
                {medications.prev_page_url && (
                    <Button
                        variant="outline"
                        onClick={() =>
                            visit((options) =>
                                router.get(
                                    medications.prev_page_url!,
                                    {},
                                    options,
                                ),
                            )
                        }
                    >
                        {t("Previous")}
                    </Button>
                )}
                {medications.next_page_url && (
                    <Button
                        variant="outline"
                        onClick={() =>
                            visit((options) =>
                                router.get(
                                    medications.next_page_url!,
                                    {},
                                    options,
                                ),
                            )
                        }
                    >
                        {t("Next")}
                    </Button>
                )}
            </div>

            {editing !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                >
                    <label className="grid gap-1">
                        {t("Medication")}
                        <Input
                            dir="auto"
                            maxLength={180}
                            readOnly={editing !== "new"}
                            value={form.data.medication_name}
                            onChange={(event) =>
                                form.setData(
                                    "medication_name",
                                    event.target.value,
                                )
                            }
                        />
                        {editing !== "new" && (
                            <span className="text-sm text-muted-foreground">
                                {t(
                                    "The medication name cannot be changed. Mark this entry as entered in error and record a new one.",
                                )}
                            </span>
                        )}
                        <InputError message={form.errors.medication_name} />
                    </label>
                    <label className="grid gap-1">
                        {t("Dose")}
                        <textarea
                            className="min-h-16 rounded border bg-background p-2"
                            dir="auto"
                            maxLength={500}
                            value={form.data.dose_text}
                            onChange={(event) =>
                                form.setData("dose_text", event.target.value)
                            }
                        />
                        <InputError message={form.errors.dose_text} />
                    </label>
                    <label className="grid gap-1">
                        {t("Frequency")}
                        <textarea
                            className="min-h-16 rounded border bg-background p-2"
                            dir="auto"
                            maxLength={500}
                            value={form.data.frequency_text}
                            onChange={(event) =>
                                form.setData(
                                    "frequency_text",
                                    event.target.value,
                                )
                            }
                        />
                        <InputError message={form.errors.frequency_text} />
                    </label>
                    <label className="grid gap-1">
                        {t("Start date")}
                        <Input
                            type="date"
                            value={form.data.started_on}
                            onChange={(event) =>
                                form.setData("started_on", event.target.value)
                            }
                        />
                        <InputError message={form.errors.started_on} />
                    </label>
                    {editingRow?.ended_on && (
                        <p className="text-sm text-muted-foreground">
                            {t("Ended")}: <bdi>{editingRow.ended_on}</bdi>
                        </p>
                    )}
                    <InputError
                        message={
                            (form.errors as Record<string, string | undefined>)
                                .request ??
                            (form.errors as Record<string, string | undefined>)
                                .status ??
                            (form.errors as Record<string, string | undefined>)
                                .ended_on
                        }
                    />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {editing === "new" ? t("Save") : t("Update")}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setEditing(null)}
                        >
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}
        </main>
    );
}
