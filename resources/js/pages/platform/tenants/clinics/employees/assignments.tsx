import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

const selectStyle = "h-9 rounded-md border bg-background px-3 text-sm";
const statusLabels = {
    active: "Active",
    ended: "Ended",
    cancelled: "Cancelled",
} as const;

type Assignment = {
    id: number;
    clinic_id: number;
    employee_id: number;
    branch_id: number;
    position_id: number;
    starts_on: string;
    ends_on: string | null;
    is_primary: boolean;
    status: keyof typeof statusLabels;
    employee_no: string;
    first_name: string;
    last_name: string;
    clinic_name: string;
    branch_name: string;
    position_title: string;
};
type Filters = {
    q: string | null;
    status: string | null;
    branch: string | number | null;
    sort: string;
    direction: string;
};
const blank = {
    branch_id: "",
    position_id: "",
    starts_on: "",
    ends_on: "",
    is_primary: false,
};
const day = (value: string | null) => value?.slice(0, 10) ?? "";

export default function EmployeeAssignments({
    clinic,
    employee,
    employeesUrl,
    assignmentsUrl: url,
    filters,
    assignments,
    branches,
    positions,
    canManage,
    today = new Date().toISOString().slice(0, 10),
}: {
    clinic: { id: number; name: string } | null;
    employee: {
        id: number;
        employee_no: string;
        first_name: string;
        last_name: string;
        status: string;
    } | null;
    employeesUrl?: string;
    assignmentsUrl: string;
    filters: Filters;
    assignments: {
        data: Assignment[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    branches: { id: number; name: string; closed: boolean }[];
    positions: { id: number; title: string; is_active: boolean | number }[];
    canManage: boolean;
    today?: string;
}) {
    const [loading, setLoading] = useState(false);
    const statusText = (row: Assignment) =>
        row.status === "active" && day(row.starts_on) > today
            ? "Planned"
            : statusLabels[row.status];
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Assignment | null>(null);
    const [ending, setEnding] = useState<number | null>(null);
    const [endDate, setEndDate] = useState("");
    const form = useForm(blank);
    const errors: Record<string, string | undefined> = form.errors;
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;

    function edit(row: Assignment | null) {
        setEditing(row);
        form.clearErrors();
        form.setData(
            row
                ? {
                      branch_id: String(row.branch_id),
                      position_id: String(row.position_id),
                      starts_on: day(row.starts_on),
                      ends_on: day(row.ends_on),
                      is_primary: row.is_primary,
                  }
                : blank,
        );
    }

    return (
        <section
            dir={direction}
            className="space-y-5 p-4 md:p-6"
            aria-busy={loading}
        >
            <Head title={t("Branch assignments")} />
            {employeesUrl && (
                <Link
                    className="underline underline-offset-2"
                    href={employeesUrl}
                >
                    {t("Back to employees")}
                </Link>
            )}
            <Heading
                title={t("Branch assignments")}
                description={
                    employee
                        ? `${clinic?.name} / ${employee.first_name} ${employee.last_name} (${employee.employee_no})`
                        : undefined
                }
            />
            <p className="text-sm text-muted-foreground">
                {t(
                    "An assignment records where someone works. It does not grant system access.",
                )}
            </p>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query, {
                        onStart: () => setLoading(true),
                        onFinish: () => setLoading(false),
                    });
                }}
            >
                <label>
                    {t("Search")}
                    <Input
                        maxLength={100}
                        value={query.q ?? ""}
                        onChange={(event) =>
                            setQuery({ ...query, q: event.target.value })
                        }
                    />
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select
                        className={selectStyle}
                        value={query.status ?? ""}
                        onChange={(event) =>
                            setQuery({ ...query, status: event.target.value })
                        }
                    >
                        <option value="">{t("All statuses")}</option>
                        {Object.entries(statusLabels).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                {branches.length > 0 && (
                    <label className="grid gap-1">
                        {t("Branch")}
                        <select
                            className={selectStyle}
                            value={query.branch ?? ""}
                            onChange={(event) =>
                                setQuery({
                                    ...query,
                                    branch: event.target.value,
                                })
                            }
                        >
                            <option value="">{t("All")}</option>
                            {branches.map((row) => (
                                <option key={row.id} value={row.id}>
                                    {row.name}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="starts_on">{t("Starts on")}</option>
                        <option value="ends_on">{t("Ends on")}</option>
                        <option value="status">{t("Status")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort order")}
                    <select
                        className={selectStyle}
                        value={query.direction}
                        onChange={(event) =>
                            setQuery({
                                ...query,
                                direction: event.target.value,
                            })
                        }
                    >
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <Button variant="outline">{t("Apply filters")}</Button>
            </form>
            {!canManage && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t(
                        "You can view these assignments but cannot change them.",
                    )}
                </p>
            )}
            {loading && (
                <p role="status" className="text-sm">
                    {t("Loading…")}
                </p>
            )}
            {canManage && employee?.status !== "terminated" && (
                <form
                    id="assignment-editor"
                    className="grid max-w-3xl gap-3 rounded-md border p-4 md:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        if (editing) {
                            form.transform(
                                ({ position_id, ends_on, is_primary }) => ({
                                    position_id,
                                    ends_on: ends_on || null,
                                    is_primary,
                                }),
                            );
                            form.put(`${url}/${editing.id}`, options);
                        } else {
                            form.transform((data) => ({
                                ...data,
                                ends_on: data.ends_on || null,
                            }));
                            form.post(url, options);
                        }
                    }}
                >
                    <h2 className="font-medium md:col-span-2">
                        {t(editing ? "Edit assignment" : "Add assignment")}
                    </h2>
                    <label className="grid gap-1">
                        {t("Branch")}
                        <select
                            required
                            disabled={editing !== null}
                            className={selectStyle}
                            value={form.data.branch_id}
                            onChange={(event) =>
                                form.setData("branch_id", event.target.value)
                            }
                        >
                            <option value="">—</option>
                            {branches
                                .filter((row) => !row.closed)
                                .map((row) => (
                                    <option key={row.id} value={row.id}>
                                        {row.name}
                                    </option>
                                ))}
                        </select>
                        <InputError message={errors.branch_id} />
                    </label>
                    <label className="grid gap-1">
                        {t("Position")}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.position_id}
                            onChange={(event) =>
                                form.setData("position_id", event.target.value)
                            }
                        >
                            <option value="">—</option>
                            {positions
                                .filter(
                                    (row) =>
                                        row.is_active ||
                                        row.id === editing?.position_id,
                                )
                                .map((row) => (
                                    <option key={row.id} value={row.id}>
                                        {row.title}
                                    </option>
                                ))}
                        </select>
                        <InputError message={errors.position_id} />
                    </label>
                    {(
                        [
                            ["starts_on", "Starts on"],
                            ["ends_on", "Ends on"],
                        ] as const
                    ).map(([field, label]) => (
                        <label key={field} className="grid gap-1">
                            {t(label)}
                            <Input
                                type="date"
                                dir="ltr"
                                required={field === "starts_on"}
                                readOnly={
                                    field === "starts_on" && editing !== null
                                }
                                value={form.data[field]}
                                onChange={(event) =>
                                    form.setData(field, event.target.value)
                                }
                            />
                            <InputError message={errors[field]} />
                        </label>
                    ))}
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_primary}
                            onChange={(event) =>
                                form.setData("is_primary", event.target.checked)
                            }
                        />
                        {t("Primary assignment")}
                    </label>
                    <InputError message={errors.is_primary} />
                    <div className="flex gap-2 md:col-span-2">
                        <Button disabled={form.processing}>{t("Save")}</Button>
                        {editing && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => edit(null)}
                            >
                                {t("Cancel")}
                            </Button>
                        )}
                    </div>
                </form>
            )}
            {!form.hasErrors && (
                <InputError message={pageErrors.ends_on ?? pageErrors.status} />
            )}
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                ...(employee === null
                                    ? ["Clinic", "Name"]
                                    : []),
                                "Branch",
                                "Position",
                                "Starts on",
                                "Ends on",
                                "Primary assignment",
                                "Status",
                                ...(canManage ? ["Actions"] : []),
                            ].map((label) => (
                                <th
                                    key={label}
                                    scope="col"
                                    className="p-3 text-start"
                                >
                                    {t(label)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {assignments.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                {employee === null && (
                                    <>
                                        <td className="p-3">
                                            <bdi>{row.clinic_name}</bdi>
                                        </td>
                                        <td className="p-3">
                                            <Link
                                                className="underline underline-offset-2"
                                                href={`/platform/tenants/clinics/${row.clinic_id}/employees/${row.employee_id}/assignments`}
                                            >
                                                <bdi>
                                                    {row.first_name}{" "}
                                                    {row.last_name}
                                                </bdi>
                                            </Link>
                                        </td>
                                    </>
                                )}
                                <td className="p-3">
                                    <bdi>{row.branch_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.position_title}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{day(row.starts_on)}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {day(row.ends_on) || "—"}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    {t(row.is_primary ? "Yes" : "No")}
                                </td>
                                <td className="p-3">{t(statusText(row))}</td>
                                {canManage && (
                                    <td className="p-3">
                                        {row.status === "active" && (
                                            <div className="flex flex-wrap gap-2">
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <a
                                                        href="#assignment-editor"
                                                        onClick={() =>
                                                            edit(row)
                                                        }
                                                    >
                                                        {t("Edit")}
                                                    </a>
                                                </Button>
                                                {ending === row.id ? (
                                                    <form
                                                        className="flex gap-2"
                                                        onSubmit={(event) => {
                                                            event.preventDefault();
                                                            form.clearErrors();
                                                            router.patch(
                                                                `${url}/${row.id}/end`,
                                                                {
                                                                    ends_on:
                                                                        endDate,
                                                                },
                                                                {
                                                                    preserveScroll: true,
                                                                    onSuccess:
                                                                        () =>
                                                                            setEnding(
                                                                                null,
                                                                            ),
                                                                },
                                                            );
                                                        }}
                                                    >
                                                        <Input
                                                            required
                                                            type="date"
                                                            dir="ltr"
                                                            aria-label={t(
                                                                "End date",
                                                            )}
                                                            value={endDate}
                                                            onChange={(event) =>
                                                                setEndDate(
                                                                    event.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                        <Button size="sm">
                                                            {t("Save")}
                                                        </Button>
                                                    </form>
                                                ) : (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => {
                                                            setEndDate(
                                                                day(
                                                                    row.ends_on,
                                                                ),
                                                            );
                                                            setEnding(row.id);
                                                        }}
                                                    >
                                                        {t("End assignment")}
                                                    </Button>
                                                )}
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => {
                                                        if (
                                                            window.confirm(
                                                                t(
                                                                    "Cancel this assignment as entered by mistake?",
                                                                ),
                                                            )
                                                        ) {
                                                            form.clearErrors();
                                                            router.patch(
                                                                `${url}/${row.id}/cancel`,
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            );
                                                        }
                                                    }}
                                                >
                                                    {t("Cancel assignment")}
                                                </Button>
                                            </div>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {assignments.data.length === 0 && (
                            <tr>
                                <td colSpan={9} className="p-3">
                                    {t("No assignments found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {assignments.last_page > 1 && (
                <nav
                    aria-label={t("Pagination")}
                    className="flex items-center gap-3"
                >
                    {assignments.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={assignments.prev_page_url}>
                                {t("Previous")}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {assignments.current_page} / {assignments.last_page}
                    </bdi>
                    {assignments.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={assignments.next_page_url}>
                                {t("Next")}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
