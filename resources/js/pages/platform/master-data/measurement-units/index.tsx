import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const url = "/platform/master-data/measurement-units";
const selectStyle = "h-9 rounded-md border bg-background px-3 text-sm";
const dimensionLabels: Record<string, string> = {
    count: "Count",
    mass: "Mass",
    volume: "Volume",
    length: "Length",
};

type Locale = { code: string; native_name: string };
type Names = { display_name: string; short_label: string };
type Unit = {
    code: string;
    name: string;
    display_name: string;
    translations: Record<string, Names>;
    dimension: string;
    precision: number;
    archived: boolean;
};
type Filters = {
    q: string;
    dimension: string;
    status: "all" | "active" | "archived";
    sort: "code" | "name" | "dimension" | "precision";
    dir: "asc" | "desc";
    per_page: number;
};
type Props = {
    locales: Locale[];
    filters: Filters;
    units: Paginated<Unit>;
    dimensions: string[];
    abilities: { view: boolean; create: boolean; update: boolean };
};

export default function MeasurementUnits({
    locales,
    filters,
    units,
    dimensions,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Unit | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const title = t("Measurement units");

    const visit = (changes: Partial<Filters>) =>
        router.get(
            url,
            { ...filters, ...changes },
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );

    const toggle = (unit: Unit) => {
        const question = unit.archived
            ? t("Restore this unit?")
            : t("Archive this unit? It can be restored.");

        if (!window.confirm(question)) {
            return;
        }

        router.patch(
            `${url}/${unit.code}/status`,
            { archived: !unit.archived },
            {
                preserveScroll: true,
                onStart: () => {
                    setError("");
                    setSaving(true);
                },
                onError: (errors: Record<string, string>) =>
                    setError(Object.values(errors)[0] ?? ""),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <div className="module-index" dir={direction} aria-busy={loading}>
            <Head title={title} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={title} />
                {abilities.create && (
                    <Button onClick={() => setEditor("new")}>
                        {t("Add unit")}
                    </Button>
                )}
            </div>
            {!abilities.create && !abilities.update && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t(
                        "You can view measurement units but cannot change them.",
                    )}
                </p>
            )}
            <div className="module-filters flex flex-wrap items-center gap-3">
                <form
                    className="flex gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const q = new FormData(event.currentTarget).get("q");
                        visit({ q: typeof q === "string" ? q : "" });
                    }}
                >
                    <Input
                        key={filters.q}
                        name="q"
                        type="search"
                        dir="auto"
                        maxLength={100}
                        defaultValue={filters.q}
                        aria-label={t("Search by code or name")}
                        placeholder={t("Search by code or name")}
                    />
                    <Button type="submit" variant="outline">
                        {t("Search")}
                    </Button>
                </form>
                <select
                    className={selectStyle}
                    aria-label={t("Dimension")}
                    value={filters.dimension}
                    onChange={(event) =>
                        visit({ dimension: event.target.value })
                    }
                >
                    <option value="">{t("All")}</option>
                    {dimensions.map((dimension) => (
                        <option key={dimension} value={dimension}>
                            {t(dimensionLabels[dimension])}
                        </option>
                    ))}
                </select>
                <select
                    className={selectStyle}
                    aria-label={t("Status")}
                    value={filters.status}
                    onChange={(event) =>
                        visit({
                            status: event.target.value as Filters["status"],
                        })
                    }
                >
                    <option value="all">{t("All")}</option>
                    <option value="active">{t("Active")}</option>
                    <option value="archived">{t("Archived")}</option>
                </select>
            </div>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={error} />
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="bg-muted/50">
                        <tr>
                            {(
                                [
                                    ["code", "Code"],
                                    ["name", "Name"],
                                    ["dimension", "Dimension"],
                                    ["precision", "Decimal places"],
                                ] as const
                            ).map(([column, label]) => (
                                <th
                                    key={column}
                                    scope="col"
                                    className="p-3 text-start"
                                    aria-sort={
                                        filters.sort === column
                                            ? filters.dir === "asc"
                                                ? "ascending"
                                                : "descending"
                                            : "none"
                                    }
                                >
                                    <button
                                        type="button"
                                        className="hover:underline"
                                        onClick={() =>
                                            visit({
                                                sort: column,
                                                dir:
                                                    filters.sort === column &&
                                                    filters.dir === "asc"
                                                        ? "desc"
                                                        : "asc",
                                            })
                                        }
                                    >
                                        {t(label)}{" "}
                                        {filters.sort === column &&
                                            (filters.dir === "asc" ? "↑" : "↓")}
                                    </button>
                                </th>
                            ))}
                            <th scope="col" className="p-3 text-start">
                                {t("Status")}
                            </th>
                            {abilities.update && (
                                <th scope="col" className="p-3 text-start">
                                    {t("Actions")}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {units.data.map((unit) => (
                            <tr key={unit.code} className="border-t">
                                <td className="p-3">
                                    <bdi dir="ltr">{unit.code}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{unit.display_name}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(dimensionLabels[unit.dimension])}
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">{unit.precision}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(unit.archived ? "Archived" : "Active")}
                                </td>
                                {abilities.update && (
                                    <td className="flex gap-2 p-3">
                                        {!unit.archived && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() => setEditor(unit)}
                                            >
                                                {t("Edit")}
                                            </Button>
                                        )}
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            disabled={saving}
                                            onClick={() => toggle(unit)}
                                        >
                                            {t(
                                                unit.archived
                                                    ? "Restore"
                                                    : "Archive",
                                            )}
                                        </Button>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {units.data.length === 0 && (
                            <tr>
                                <td colSpan={6} className="p-6 text-center">
                                    {t("No measurement units found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="module-pagination flex flex-wrap items-center gap-3">
                {units.prev_page_url && (
                    <Link href={units.prev_page_url} preserveScroll>
                        {t("Previous")}
                    </Link>
                )}
                <span className="text-sm">
                    {t("Page :current of :last", {
                        current: units.current_page,
                        last: units.last_page,
                    })}
                </span>
                {units.next_page_url && (
                    <Link href={units.next_page_url} preserveScroll>
                        {t("Next")}
                    </Link>
                )}
            </div>
            {editor && (
                <UnitForm
                    key={editor === "new" ? "" : editor.code}
                    unit={editor === "new" ? null : editor}
                    locales={locales}
                    dimensions={dimensions}
                    close={() => setEditor(null)}
                />
            )}
        </div>
    );
}

function UnitForm({
    unit,
    locales,
    dimensions,
    close,
}: {
    unit: Unit | null;
    locales: Locale[];
    dimensions: string[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        code: unit?.code ?? "",
        name: unit?.name ?? "",
        dimension: unit?.dimension ?? "count",
        precision: String(unit?.precision ?? 0),
        translations: Object.fromEntries(
            locales.map(({ code }) => [
                code,
                unit?.translations[code] ?? {
                    display_name: "",
                    short_label: "",
                },
            ]),
        ) as Record<string, Names>,
    });
    const errors = form.errors as Partial<Record<string, string>>;
    const setName = (locale: string, field: keyof Names, value: string) =>
        form.setData("translations", {
            ...form.data.translations,
            [locale]: { ...form.data.translations[locale], [field]: value },
        });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        // The server refuses a code on an update.
        form.transform((data) => {
            if (!unit) {
                return data;
            }

            const { code: _code, ...rest } = data;

            return rest as typeof data;
        });
        const options = { preserveScroll: true, onSuccess: close };

        if (unit) {
            form.put(`${url}/${unit.code}`, options);
        } else {
            form.post(url, options);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && close()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {t(unit ? "Edit unit" : "Add unit")}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            "The code cannot be changed after the unit is added.",
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4" dir={direction}>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Code")}</span>
                        <Input
                            required
                            dir="ltr"
                            maxLength={40}
                            readOnly={unit !== null}
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData(
                                    "code",
                                    event.target.value.toLowerCase(),
                                )
                            }
                        />
                        <InputError message={form.errors.code} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Name")}</span>
                        <Input
                            required
                            dir="auto"
                            maxLength={180}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData("name", event.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Dimension")}</span>
                        <select
                            className={`${selectStyle} w-full`}
                            value={form.data.dimension}
                            onChange={(event) =>
                                form.setData("dimension", event.target.value)
                            }
                        >
                            {dimensions.map((dimension) => (
                                <option key={dimension} value={dimension}>
                                    {t(dimensionLabels[dimension])}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.dimension} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Decimal places")}</span>
                        <Input
                            type="number"
                            required
                            dir="ltr"
                            min={0}
                            max={6}
                            value={form.data.precision}
                            onChange={(event) =>
                                form.setData("precision", event.target.value)
                            }
                        />
                        <InputError message={form.errors.precision} />
                    </label>
                    <fieldset className="space-y-3">
                        <legend className="text-sm font-medium">
                            {t("Names in other languages")}
                        </legend>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                "Leave both empty to use the English name and the unit code.",
                            )}
                        </p>
                        {locales.map((locale) => {
                            const rtl = /^(fa|ps|ar|ur)\b/.test(locale.code);

                            return (
                                <div
                                    key={locale.code}
                                    className="grid gap-2 sm:grid-cols-2"
                                >
                                    {(
                                        [
                                            ["display_name", "Display name", 120],
                                            ["short_label", "Short label", 30],
                                        ] as const
                                    ).map(([field, label, max]) => (
                                        <label
                                            key={field}
                                            className="block space-y-1 text-sm"
                                        >
                                            <span>
                                                {t(label)} ·{" "}
                                                <bdi>{locale.native_name}</bdi>
                                            </span>
                                            <Input
                                                name={`${locale.code}.${field}`}
                                                lang={locale.code}
                                                dir={rtl ? "rtl" : "ltr"}
                                                maxLength={max}
                                                value={
                                                    form.data.translations[
                                                        locale.code
                                                    ][field]
                                                }
                                                onChange={(event) =>
                                                    setName(
                                                        locale.code,
                                                        field,
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `translations.${locale.code}.${field}`
                                                    ]
                                                }
                                            />
                                        </label>
                                    ))}
                                </div>
                            );
                        })}
                        <InputError message={errors.translations} />
                    </fieldset>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={close}>
                            {t("Cancel")}
                        </Button>
                        <Button disabled={form.processing}>
                            {form.processing ? t("Saving…") : t("Save")}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
