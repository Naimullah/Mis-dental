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

const selectStyle = "h-9 rounded-md border bg-background px-3 text-sm";

type Row = {
    id: number;
    item_id: number;
    sku: string;
    item_name: string;
    unit_code: string;
    unit_name: string;
    base_unit_name: string;
    base_units_per_unit: string;
    barcode: string | null;
    archived: boolean;
};
type Item = {
    id: number;
    sku: string;
    name: string;
    base_unit_code: string;
    base_unit_name: string;
};
type Unit = { code: string; name: string };
type Filters = {
    q: string;
    item: string;
    unit: string;
    archived: "no" | "yes";
    sort: "sku" | "name" | "unit" | "quantity" | "barcode";
    dir: "asc" | "desc";
};
type Props = {
    clinic: { id: number; name: string };
    filters: Filters;
    rows: Paginated<Row>;
    items: Item[];
    units: Unit[];
    abilities: { view: boolean; create: boolean; update: boolean };
};

/** "100.0000" is shown as "100", "0.5000" as "0.5". */
const plain = (quantity: string) =>
    quantity.includes(".") ? quantity.replace(/\.?0+$/, "") : quantity;

export default function InventoryItemUnits({
    clinic,
    filters,
    rows,
    items,
    units,
    abilities,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Row | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const url = `/clinic/${clinic.id}/inventory-item-units`;
    const title = t("Item units");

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

    const actionOptions = {
        preserveScroll: true,
        onStart: () => {
            setError("");
            setSaving(true);
        },
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0] ?? ""),
        onFinish: () => setSaving(false),
    };

    const archive = (row: Row) => {
        const question = row.archived
            ? t("Restore this item unit?")
            : t("Archive this item unit? It can be restored.");

        if (!window.confirm(question)) {
            return;
        }

        if (row.archived) {
            router.post(`${url}/${row.id}/restore`, {}, actionOptions);
        } else {
            router.delete(`${url}/${row.id}`, actionOptions);
        }
    };

    return (
        <div className="module-index" dir={direction} aria-busy={loading}>
            <Head title={title} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={title} description={clinic.name} />
                {abilities.create && (
                    <Button onClick={() => setEditor("new")}>
                        {t("Add item unit")}
                    </Button>
                )}
            </div>
            {!abilities.create && !abilities.update && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t("You can view item units but cannot change them.")}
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
                        maxLength={160}
                        defaultValue={filters.q}
                        aria-label={t("Search by SKU, item name or barcode")}
                        placeholder={t("Search by SKU, item name or barcode")}
                    />
                    <Button type="submit" variant="outline">
                        {t("Search")}
                    </Button>
                </form>
                <select
                    className={selectStyle}
                    aria-label={t("Item")}
                    value={filters.item}
                    onChange={(event) => visit({ item: event.target.value })}
                >
                    <option value="">{t("All items")}</option>
                    {items.map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.sku} — {item.name}
                        </option>
                    ))}
                </select>
                <select
                    className={selectStyle}
                    aria-label={t("Unit")}
                    value={filters.unit}
                    onChange={(event) => visit({ unit: event.target.value })}
                >
                    <option value="">{t("All units")}</option>
                    {units.map((unit) => (
                        <option key={unit.code} value={unit.code}>
                            {unit.name}
                        </option>
                    ))}
                </select>
                <select
                    className={selectStyle}
                    aria-label={t("Status")}
                    value={filters.archived}
                    onChange={(event) =>
                        visit({
                            archived: event.target.value as Filters["archived"],
                        })
                    }
                >
                    <option value="no">{t("Current")}</option>
                    <option value="yes">{t("Archived")}</option>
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
                                    ["sku", "SKU"],
                                    ["name", "Item"],
                                    ["unit", "Unit"],
                                    ["quantity", "Base units in one"],
                                    ["barcode", "Barcode"],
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
                            {abilities.update && (
                                <th scope="col" className="p-3 text-start">
                                    {t("Actions")}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((row) => (
                            <tr key={row.id} className="border-t">
                                <td className="p-3">
                                    <bdi dir="ltr">{row.sku}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.item_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{row.unit_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi dir="ltr">
                                        {plain(row.base_units_per_unit)}
                                    </bdi>{" "}
                                    <bdi>{row.base_unit_name}</bdi>
                                </td>
                                <td className="p-3">
                                    {row.barcode ? (
                                        <bdi dir="ltr">{row.barcode}</bdi>
                                    ) : (
                                        t("None")
                                    )}
                                </td>
                                {abilities.update && (
                                    <td className="flex gap-2 p-3">
                                        {!row.archived && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() => setEditor(row)}
                                            >
                                                {t("Edit")}
                                            </Button>
                                        )}
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            disabled={saving}
                                            onClick={() => archive(row)}
                                        >
                                            {t(
                                                row.archived
                                                    ? "Restore"
                                                    : "Archive",
                                            )}
                                        </Button>
                                    </td>
                                )}
                            </tr>
                        ))}
                        {rows.data.length === 0 && (
                            <tr>
                                <td colSpan={6} className="p-6 text-center">
                                    {t("No item units found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="module-pagination flex flex-wrap items-center gap-3">
                {rows.prev_page_url && (
                    <Link href={rows.prev_page_url} preserveScroll>
                        {t("Previous")}
                    </Link>
                )}
                <span className="text-sm">
                    {t("Page :current of :last", {
                        current: rows.current_page,
                        last: rows.last_page,
                    })}
                </span>
                {rows.next_page_url && (
                    <Link href={rows.next_page_url} preserveScroll>
                        {t("Next")}
                    </Link>
                )}
            </div>
            {editor && (
                <RowForm
                    key={editor === "new" ? "new" : editor.id}
                    url={url}
                    row={editor === "new" ? null : editor}
                    chosen={filters.item}
                    items={items}
                    units={units}
                    close={() => setEditor(null)}
                />
            )}
        </div>
    );
}

function RowForm({
    url,
    row,
    chosen,
    items,
    units,
    close,
}: {
    url: string;
    row: Row | null;
    chosen: string;
    items: Item[];
    units: Unit[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        item_id: row ? String(row.item_id) : chosen,
        unit_code: row?.unit_code ?? "",
        base_units_per_unit: row ? plain(row.base_units_per_unit) : "",
        barcode: row?.barcode ?? "",
    });
    const item = items.find((one) => String(one.id) === form.data.item_id);
    const baseName = row?.base_unit_name ?? item?.base_unit_name;
    const isBase = !row && item?.base_unit_code === form.data.unit_code;

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        // The server refuses the item and unit on an update.
        form.transform((data) => {
            if (!row) {
                return data;
            }

            const { item_id: _item, unit_code: _unit, ...rest } = data;

            return rest as typeof data;
        });
        const options = { preserveScroll: true, onSuccess: close };

        if (row) {
            form.put(`${url}/${row.id}`, options);
        } else {
            form.post(url, options);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && close()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {t(row ? "Edit item unit" : "Add item unit")}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            "The item and unit cannot be changed later. Every barcode of one item and unit holds the same quantity.",
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4" dir={direction}>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Item")}</span>
                        {row ? (
                            <Input
                                readOnly
                                dir="auto"
                                value={`${row.sku} — ${row.item_name}`}
                            />
                        ) : (
                            <select
                                required
                                name="item_id"
                                className={`${selectStyle} w-full`}
                                value={form.data.item_id}
                                onChange={(event) =>
                                    form.setData("item_id", event.target.value)
                                }
                            >
                                <option value="">{t("Choose…")}</option>
                                {items.map((one) => (
                                    <option key={one.id} value={one.id}>
                                        {one.sku} — {one.name}
                                    </option>
                                ))}
                            </select>
                        )}
                        <InputError message={form.errors.item_id} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Unit")}</span>
                        {row ? (
                            <Input readOnly dir="auto" value={row.unit_name} />
                        ) : (
                            <select
                                required
                                name="unit_code"
                                className={`${selectStyle} w-full`}
                                value={form.data.unit_code}
                                onChange={(event) =>
                                    form.setData(
                                        "unit_code",
                                        event.target.value,
                                    )
                                }
                            >
                                <option value="">{t("Choose…")}</option>
                                {units.map((unit) => (
                                    <option key={unit.code} value={unit.code}>
                                        {unit.name}
                                    </option>
                                ))}
                            </select>
                        )}
                        <InputError message={form.errors.unit_code} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Base units in one")}</span>
                        <Input
                            required
                            name="base_units_per_unit"
                            dir="ltr"
                            inputMode="decimal"
                            maxLength={15}
                            value={form.data.base_units_per_unit}
                            onChange={(event) =>
                                form.setData(
                                    "base_units_per_unit",
                                    event.target.value,
                                )
                            }
                        />
                        {baseName && (
                            <span className="block text-muted-foreground">
                                {isBase
                                    ? t(
                                          "The base unit of the item always holds 1.",
                                      )
                                    : t("Counted in the base unit: :unit", {
                                          unit: baseName,
                                      })}
                            </span>
                        )}
                        <InputError message={form.errors.base_units_per_unit} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Barcode (optional)")}</span>
                        <Input
                            name="barcode"
                            dir="ltr"
                            maxLength={160}
                            value={form.data.barcode}
                            onChange={(event) =>
                                form.setData("barcode", event.target.value)
                            }
                        />
                        <InputError message={form.errors.barcode} />
                    </label>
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
