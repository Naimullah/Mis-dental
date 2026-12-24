import { router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Status = "active" | "inactive" | "entered_in_error";
type Severity = "mild" | "moderate" | "severe" | "unknown";

export type PatientAllergy = {
    id: number;
    substance_name: string;
    reaction: string;
    severity: Severity;
    status: Status;
    reviewed_at: string | null;
    needs_review?: boolean;
};

export type PatientAllergyPage = {
    data: PatientAllergy[];
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type PatientAllergyFilters = {
    pa_q?: string | null;
    pa_status?: string | null;
    pa_severity?: string | null;
    pa_sort?: string | null;
    pa_direction?: string | null;
};

const severities: Severity[] = ["mild", "moderate", "severe", "unknown"];

/** Clinical text is shown exactly as entered (dir="auto"); only the labels around it are translated. */
export default function PatientAllergies({
    path,
    allergies,
    filters,
    canCreate,
    canUpdate,
}: {
    path: string;
    allergies?: PatientAllergyPage;
    filters: PatientAllergyFilters;
    canCreate: boolean;
    canUpdate: boolean;
}) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<number | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const form = useForm({
        substance_name: "",
        reaction: "",
        severity: "unknown" as Severity,
    });
    const actions = `${path}/allergies`;

    const statusLabel: Record<Status, string> = {
        active: t("Active"),
        inactive: t("Inactive"),
        entered_in_error: t("Entered in error"),
    };
    const severityLabel: Record<Severity, string> = {
        mild: t("Mild"),
        moderate: t("Moderate"),
        severe: t("Severe"),
        unknown: t("Unknown"),
    };

    function open(row?: PatientAllergy) {
        form.clearErrors();
        setError("");
        form.setData(
            row
                ? {
                      substance_name: row.substance_name,
                      reaction: row.reaction,
                      severity: row.severity,
                  }
                : { substance_name: "", reaction: "", severity: "unknown" },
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
            form.put(`${actions}/${editing}`, options);
        }
    }

    function visit(run: (options: object) => void) {
        setError("");
        run({
            preserveScroll: true,
            onStart: () => setLoading(true),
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
            router.get(path, values, { ...options, preserveState: true }),
        );
    }

    const select = "rounded border bg-background p-2";

    return (
        <section
            className="space-y-3 border-t pt-4"
            aria-labelledby="patient-allergies-title"
            aria-busy={loading}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2
                    id="patient-allergies-title"
                    className="text-lg font-semibold"
                >
                    {t("Allergies")}
                </h2>
                {canCreate && editing === null && allergies && (
                    <Button onClick={() => open()}>{t("Add allergy")}</Button>
                )}
            </div>

            {!allergies ? (
                <p role="alert">{t("Access denied")}</p>
            ) : (
                <>
                    <form
                        className="flex flex-wrap items-end gap-3"
                        onSubmit={search}
                    >
                        <label className="grid gap-1">
                            {t("Search")}
                            <Input
                                name="pa_q"
                                maxLength={180}
                                dir="auto"
                                defaultValue={filters.pa_q ?? ""}
                            />
                        </label>
                        <label className="grid gap-1">
                            {t("Status")}
                            <select
                                className={select}
                                name="pa_status"
                                defaultValue={filters.pa_status ?? ""}
                            >
                                <option value="">{t("All")}</option>
                                {(Object.keys(statusLabel) as Status[]).map(
                                    (key) => (
                                        <option key={key} value={key}>
                                            {statusLabel[key]}
                                        </option>
                                    ),
                                )}
                            </select>
                        </label>
                        <label className="grid gap-1">
                            {t("Severity")}
                            <select
                                className={select}
                                name="pa_severity"
                                defaultValue={filters.pa_severity ?? ""}
                            >
                                <option value="">{t("All")}</option>
                                {severities.map((key) => (
                                    <option key={key} value={key}>
                                        {severityLabel[key]}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="grid gap-1">
                            {t("Sort by")}
                            <select
                                className={select}
                                name="pa_sort"
                                defaultValue={filters.pa_sort ?? "status"}
                            >
                                <option value="status">{t("Status")}</option>
                                <option value="substance_name">
                                    {t("Substance")}
                                </option>
                                <option value="severity">
                                    {t("Severity")}
                                </option>
                                <option value="reviewed_at">
                                    {t("Last reviewed")}
                                </option>
                                <option value="created_at">
                                    {t("Date recorded")}
                                </option>
                            </select>
                        </label>
                        <label className="grid gap-1">
                            {t("Direction")}
                            <select
                                className={select}
                                name="pa_direction"
                                defaultValue={filters.pa_direction ?? "asc"}
                            >
                                <option value="asc">{t("Ascending")}</option>
                                <option value="desc">{t("Descending")}</option>
                            </select>
                        </label>
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={loading}
                        >
                            {t("Search")}
                        </Button>
                    </form>

                    {loading && <p role="status">{t("Loading")}</p>}
                    <InputError message={error} />
                    {allergies.data.length === 0 ? (
                        <p>{t("No allergies recorded.")}</p>
                    ) : (
                        <ul className="space-y-2">
                            {allergies.data.map((row) => (
                                <li
                                    key={row.id}
                                    className="flex flex-wrap items-center justify-between gap-2 rounded border p-3"
                                >
                                    <span className="space-y-1">
                                        <b className="block" dir="auto">
                                            <bdi>{row.substance_name}</bdi>
                                        </b>
                                        <span
                                            className="block text-sm"
                                            dir="auto"
                                        >
                                            {t("Reaction")}:{" "}
                                            <bdi>{row.reaction}</bdi>
                                        </span>
                                        <span className="block text-sm text-muted-foreground">
                                            {severityLabel[row.severity]} ·{" "}
                                            {statusLabel[row.status]}
                                            {" · "}
                                            {row.reviewed_at ? (
                                                <>
                                                    {t("Reviewed")}:{" "}
                                                    <bdi>{row.reviewed_at}</bdi>
                                                    {row.needs_review && <strong className="ms-2 text-amber-700 dark:text-amber-300">{t("Details need review")}</strong>}
                                                </>
                                            ) : (
                                                t("Not reviewed")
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
                                                    <>
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                visit(
                                                                    (options) =>
                                                                        router.patch(
                                                                            `${actions}/${row.id}/review`,
                                                                            {},
                                                                            options,
                                                                        ),
                                                                )
                                                            }
                                                        >
                                                            {t("Mark reviewed")}
                                                        </Button>
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                visit(
                                                                    (options) =>
                                                                        router.patch(
                                                                            `${actions}/${row.id}/deactivate`,
                                                                            {},
                                                                            options,
                                                                        ),
                                                                )
                                                            }
                                                        >
                                                            {t("Deactivate")}
                                                        </Button>
                                                    </>
                                                ) : (
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            visit((options) =>
                                                                router.patch(
                                                                    `${actions}/${row.id}/activate`,
                                                                    {},
                                                                    options,
                                                                ),
                                                            )
                                                        }
                                                    >
                                                        {t("Activate")}
                                                    </Button>
                                                )}
                                                <Button
                                                    size="sm"
                                                    variant="destructive"
                                                    onClick={() => {
                                                        if (
                                                            window.confirm(
                                                                t(
                                                                    "Mark this allergy as entered in error? This cannot be undone.",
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
                                </li>
                            ))}
                        </ul>
                    )}

                    <div className="flex gap-3">
                        {allergies.prev_page_url && (
                            <Button
                                variant="outline"
                                onClick={() =>
                                    visit((options) =>
                                        router.get(
                                            allergies.prev_page_url!,
                                            {},
                                            options,
                                        ),
                                    )
                                }
                            >
                                {t("Previous")}
                            </Button>
                        )}
                        {allergies.next_page_url && (
                            <Button
                                variant="outline"
                                onClick={() =>
                                    visit((options) =>
                                        router.get(
                                            allergies.next_page_url!,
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
                </>
            )}

            {editing !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                >
                    <label className="grid gap-1">
                        {t("Substance")}
                        <Input
                            dir="auto"
                            maxLength={180}
                            value={form.data.substance_name}
                            onChange={(event) =>
                                form.setData(
                                    "substance_name",
                                    event.target.value,
                                )
                            }
                        />
                        <InputError message={form.errors.substance_name} />
                    </label>
                    <label className="grid gap-1">
                        {t("Reaction")}
                        <Input
                            dir="auto"
                            maxLength={160}
                            value={form.data.reaction}
                            onChange={(event) =>
                                form.setData("reaction", event.target.value)
                            }
                        />
                        <span className="text-sm text-muted-foreground">
                            {t("Enter Unknown if the reaction is not known.")}
                        </span>
                        <InputError message={form.errors.reaction} />
                    </label>
                    <label className="grid gap-1">
                        {t("Severity")}
                        <select
                            className={select}
                            value={form.data.severity}
                            onChange={(event) =>
                                form.setData(
                                    "severity",
                                    event.target.value as Severity,
                                )
                            }
                        >
                            {severities.map((key) => (
                                <option key={key} value={key}>
                                    {severityLabel[key]}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.severity} />
                    </label>
                    <InputError
                        message={
                            (form.errors as Record<string, string | undefined>)
                                .request ??
                            (form.errors as Record<string, string | undefined>)
                                .status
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
        </section>
    );
}
