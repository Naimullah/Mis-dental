import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import { DentistCompetenciesForm } from "@/components/dentists/competencies-form";
import type { ServiceOption } from "@/components/dentists/competencies-form";
import { DentistSpecialtiesForm } from "@/components/dentists/specialties-form";
import type { SpecialtyOption } from "@/components/dentists/specialties-form";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

const selectStyle = "h-9 rounded-md border bg-background px-3 text-sm";
const statusLabels = {
    active: "Active",
    suspended: "Suspended",
    inactive: "Inactive",
} as const;

type Dentist = {
    id: number;
    clinic_id: number;
    employee_id: number;
    professional_registration_no: string;
    license_country_code: string;
    license_type_id: number;
    license_valid_until: string | null;
    professional_status: keyof typeof statusLabels;
    employee_no: string;
    first_name: string;
    last_name: string;
    clinic_name: string;
    license_type_name: string;
    is_expired: boolean;
};
type Filters = {
    q: string | null;
    status: string | null;
    license: string | null;
    country: string | null;
    sort: string;
    direction: string;
};
const blank = {
    employee_id: "",
    professional_registration_no: "",
    license_country_code: "",
    license_type_id: "",
    license_valid_until: "",
    professional_status: "active",
};

export default function Dentists({
    clinic,
    clinicOptions = [],
    dentistsUrl: url,
    filters,
    dentists,
    employees,
    countries,
    licenseTypes,
    canManage,
    canViewAssignments,
    canViewSpecialties = false,
    canManageSpecialties = false,
    specialtyOptions = [],
    dentistSpecialties = {},
    canViewCompetencies = false,
    canManageCompetencies = false,
    serviceOptions = [],
    dentistCompetencies = {},
}: {
    clinic: { id: number; name: string } | null;
    clinicOptions?: { id: number; name: string }[];
    dentistsUrl: string;
    filters: Filters;
    dentists: {
        data: Dentist[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    employees: {
        id: number;
        employee_no: string;
        first_name: string;
        last_name: string;
    }[];
    countries: { iso2: string; english_name: string }[];
    licenseTypes: {
        id: number;
        country_code: string;
        name: string;
        is_active: boolean | number;
    }[];
    canManage: boolean;
    canViewAssignments: boolean;
    canViewSpecialties?: boolean;
    canManageSpecialties?: boolean;
    specialtyOptions?: SpecialtyOption[];
    dentistSpecialties?: Record<string, number[]>;
    canViewCompetencies?: boolean;
    canManageCompetencies?: boolean;
    serviceOptions?: ServiceOption[];
    dentistCompetencies?: Record<string, number[]>;
}) {
    const { t, direction } = useTrans();
    const [query, setQuery] = useState(filters);
    const [editing, setEditing] = useState<Dentist | null>(null);
    const form = useForm(blank);
    const errors: Record<string, string | undefined> = form.errors;
    const clinicUrl = (id: number | string) =>
        `/platform/tenants/clinics/${id}/dentists`;
    const types = licenseTypes.filter(
        (row) =>
            row.country_code === form.data.license_country_code &&
            (row.is_active || row.id === editing?.license_type_id),
    );

    function edit(row: Dentist | null) {
        setEditing(row);
        form.clearErrors();
        form.setData(
            row
                ? {
                      employee_id: String(row.employee_id),
                      professional_registration_no:
                          row.professional_registration_no,
                      license_country_code: row.license_country_code,
                      license_type_id: String(row.license_type_id),
                      license_valid_until:
                          row.license_valid_until?.slice(0, 10) ?? "",
                      professional_status: row.professional_status,
                  }
                : blank,
        );
    }

    return (
        <section dir={direction} className="module-index">
            <Head title={t("Dentists")} />
            <Heading title={t("Dentists")} description={clinic?.name} />
            {clinic === null && (
                <label className="grid max-w-sm gap-1">
                    {t("Open a clinic to add or change dentists")}
                    <select
                        className={selectStyle}
                        defaultValue=""
                        onChange={(event) =>
                            router.get(clinicUrl(event.target.value))
                        }
                    >
                        <option value="" disabled>
                            {t("Choose a clinic")}
                        </option>
                        {clinicOptions.map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.name}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, query);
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
                <label className="grid gap-1">
                    {t("License")}
                    <select
                        className={selectStyle}
                        value={query.license ?? ""}
                        onChange={(event) =>
                            setQuery({ ...query, license: event.target.value })
                        }
                    >
                        <option value="">{t("All")}</option>
                        <option value="valid">{t("Valid")}</option>
                        <option value="expired">{t("Expired")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Country")}
                    <select
                        className={selectStyle}
                        value={query.country ?? ""}
                        onChange={(event) =>
                            setQuery({ ...query, country: event.target.value })
                        }
                    >
                        <option value="">{t("All")}</option>
                        {countries.map((row) => (
                            <option key={row.iso2} value={row.iso2}>
                                {row.english_name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select
                        className={selectStyle}
                        value={query.sort}
                        onChange={(event) =>
                            setQuery({ ...query, sort: event.target.value })
                        }
                    >
                        <option value="name">{t("Name")}</option>
                        <option value="registration">
                            {t("Registration number")}
                        </option>
                        <option value="valid_until">
                            {t("License valid until")}
                        </option>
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
            {canManage && (
                <form
                    id="dentist-editor"
                    className="grid max-w-3xl gap-3 rounded-md border p-4 md:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => edit(null),
                        };
                        if (editing) {
                            form.transform(({ employee_id, ...data }) => {
                                void employee_id;
                                return {
                                    ...data,
                                    license_valid_until:
                                        data.license_valid_until || null,
                                };
                            });
                            form.put(`${url}/${editing.id}`, options);
                        } else {
                            form.transform((data) => ({
                                ...data,
                                license_valid_until:
                                    data.license_valid_until || null,
                            }));
                            form.post(url, options);
                        }
                    }}
                >
                    <h2 className="font-medium md:col-span-2">
                        {t(editing ? "Edit dentist" : "Add dentist")}
                    </h2>
                    <label className="grid gap-1">
                        {t("Employee")}
                        {editing ? (
                            <Input
                                readOnly
                                value={`${editing.first_name} ${editing.last_name} (${editing.employee_no})`}
                            />
                        ) : (
                            <select
                                required
                                className={selectStyle}
                                value={form.data.employee_id}
                                onChange={(event) =>
                                    form.setData(
                                        "employee_id",
                                        event.target.value,
                                    )
                                }
                            >
                                <option value="">—</option>
                                {employees.map((row) => (
                                    <option key={row.id} value={row.id}>
                                        {`${row.first_name} ${row.last_name} (${row.employee_no})`}
                                    </option>
                                ))}
                            </select>
                        )}
                        <InputError message={errors.employee_id} />
                    </label>
                    <label className="grid gap-1">
                        {t("Registration number")}
                        <Input
                            required
                            dir="ltr"
                            maxLength={64}
                            value={form.data.professional_registration_no}
                            onChange={(event) =>
                                form.setData(
                                    "professional_registration_no",
                                    event.target.value,
                                )
                            }
                        />
                        <InputError
                            message={errors.professional_registration_no}
                        />
                    </label>
                    <label className="grid gap-1">
                        {t("Country")}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.license_country_code}
                            onChange={(event) =>
                                form.setData({
                                    ...form.data,
                                    license_country_code: event.target.value,
                                    license_type_id: "",
                                })
                            }
                        >
                            <option value="">—</option>
                            {countries.map((row) => (
                                <option key={row.iso2} value={row.iso2}>
                                    {row.english_name}
                                </option>
                            ))}
                        </select>
                        <InputError message={errors.license_country_code} />
                    </label>
                    <label className="grid gap-1">
                        {t("License type")}
                        <select
                            required
                            className={selectStyle}
                            value={form.data.license_type_id}
                            onChange={(event) =>
                                form.setData(
                                    "license_type_id",
                                    event.target.value,
                                )
                            }
                        >
                            <option value="">—</option>
                            {types.map((row) => (
                                <option key={row.id} value={row.id}>
                                    {row.name}
                                </option>
                            ))}
                        </select>
                        {form.data.license_country_code !== "" &&
                            types.length === 0 && (
                                <span className="text-sm text-muted-foreground">
                                    {t(
                                        "Add a practitioner license type for this country first.",
                                    )}
                                </span>
                            )}
                        <InputError message={errors.license_type_id} />
                    </label>
                    <label className="grid gap-1">
                        {t("License valid until")}
                        <Input
                            type="date"
                            dir="ltr"
                            value={form.data.license_valid_until}
                            onChange={(event) =>
                                form.setData(
                                    "license_valid_until",
                                    event.target.value,
                                )
                            }
                        />
                        <InputError message={errors.license_valid_until} />
                    </label>
                    <label className="grid gap-1">
                        {t("Professional status")}
                        <select
                            className={selectStyle}
                            value={form.data.professional_status}
                            onChange={(event) =>
                                form.setData(
                                    "professional_status",
                                    event.target.value,
                                )
                            }
                        >
                            {Object.entries(statusLabels).map(
                                ([value, label]) => (
                                    <option key={value} value={value}>
                                        {t(label)}
                                    </option>
                                ),
                            )}
                        </select>
                        <InputError message={errors.professional_status} />
                    </label>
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
            {canViewSpecialties && editing && (
                <DentistSpecialtiesForm
                    key={`${editing.id}:${(dentistSpecialties[editing.id] ?? []).join(",")}`}
                    url={`${url}/${editing.id}/specialties`}
                    options={specialtyOptions}
                    selected={dentistSpecialties[editing.id] ?? []}
                    canManage={canManageSpecialties}
                />
            )}
            {canViewCompetencies && editing && (
                <DentistCompetenciesForm
                    key={`${editing.id}:${(dentistCompetencies[editing.id] ?? []).join(",")}`}
                    url={`${url}/${editing.id}/competencies`}
                    options={serviceOptions}
                    selected={dentistCompetencies[editing.id] ?? []}
                    canManage={canManageCompetencies}
                />
            )}
            {clinic !== null && !canViewCompetencies && (
                <p role="alert" className="text-sm text-destructive">
                    {t("You do not have permission to view service competencies.")}
                </p>
            )}
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b">
                            {[
                                "Name",
                                "Registration number",
                                "License type",
                                "Country",
                                "License valid until",
                                "Professional status",
                                ...(canViewSpecialties ? ["Specialties"] : []),
                                ...(canViewCompetencies
                                    ? ["Competencies"]
                                    : []),
                                ...(clinic === null ? ["Clinic"] : []),
                                "Actions",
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
                        {dentists.data.map((row) => (
                            <tr
                                key={row.id}
                                className="border-b last:border-b-0"
                            >
                                <th scope="row" className="p-3 text-start">
                                    <bdi>
                                        {row.first_name} {row.last_name}
                                    </bdi>
                                </th>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.professional_registration_no}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.license_type_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.license_country_code}
                                    </bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {row.license_valid_until?.slice(
                                            0,
                                            10,
                                        ) ?? "—"}
                                    </bdi>
                                    {row.is_expired && (
                                        <div className="text-destructive">
                                            {t("Expired")}
                                        </div>
                                    )}
                                </td>
                                <td className="p-3">
                                    {t(statusLabels[row.professional_status])}
                                </td>
                                {canViewSpecialties && (
                                    <td className="p-3">
                                        <bdi>
                                            {specialtyOptions
                                                .filter((option) =>
                                                    dentistSpecialties[
                                                        row.id
                                                    ]?.includes(option.id),
                                                )
                                                .map((option) => option.name)
                                                .join(", ") || "—"}
                                        </bdi>
                                    </td>
                                )}
                                {canViewCompetencies && (
                                    <td className="p-3">
                                        {dentistCompetencies[row.id]?.length ??
                                            0}
                                    </td>
                                )}
                                {clinic === null && (
                                    <td className="p-3">
                                        <Link
                                            className="underline underline-offset-2"
                                            href={clinicUrl(row.clinic_id)}
                                        >
                                            <bdi>{row.clinic_name}</bdi>
                                        </Link>
                                    </td>
                                )}
                                <td className="p-3">
                                    <div className="flex flex-wrap gap-2">
                                        {canViewAssignments && (
                                            <Link
                                                className="underline underline-offset-2"
                                                href={`${clinicUrl(row.clinic_id)}/${row.id}/assignments`}
                                            >
                                                {t("Dentist assignments")}
                                            </Link>
                                        )}
                                        {canManage && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <a
                                                    href="#dentist-editor"
                                                    onClick={() => edit(row)}
                                                >
                                                    {t("Edit")}
                                                </a>
                                            </Button>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        ))}
                        {dentists.data.length === 0 && (
                            <tr>
                                <td colSpan={8} className="p-3">
                                    {t("No dentists found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            {dentists.last_page > 1 && (
                <nav
                    aria-label={t("Pagination")}
                    className="flex items-center gap-3"
                >
                    {dentists.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={dentists.prev_page_url}>
                                {t("Previous")}
                            </Link>
                        </Button>
                    )}
                    <bdi>
                        {dentists.current_page} / {dentists.last_page}
                    </bdi>
                    {dentists.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={dentists.next_page_url}>
                                {t("Next")}
                            </Link>
                        </Button>
                    )}
                </nav>
            )}
        </section>
    );
}
