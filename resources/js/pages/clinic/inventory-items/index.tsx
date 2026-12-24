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

type Item = {
    id: number;
    sku: string;
    name: string;
    category_id: number;
    category_name: string;
    base_unit_code: string;
    unit_name: string;
    lot_tracking: boolean;
    expiry_tracking: boolean;
    is_active: boolean;
    archived: boolean;
};
type Category = { id: number; name: string; is_active: boolean | number };
type Unit = { code: string; name: string };
type Filters = {
    q: string;
    category: string;
    unit: string;
    lot: "" | "yes" | "no";
    status: "all" | "active" | "inactive" | "archived";
    sort: "sku" | "name" | "category" | "unit" | "is_active";
    dir: "asc" | "desc";
};
type Props = {
    clinic: { id: number; name: string };
    filters: Filters;
    items: Paginated<Item>;
    categories: Category[];
    units: Unit[];
    abilities: { view: boolean; create: boolean; update: boolean };
    /** Whether the reader may open the item's units (table 124). */
    viewUnits?: boolean;
};

export default function InventoryItems({
    clinic,
    filters,
    items,
    categories,
    units,
    abilities,
    viewUnits = false,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Item | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const url = `/clinic/${clinic.id}/inventory-items`;
    const title = t("Inventory items");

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

    const toggle = (item: Item) => {
        const question = item.is_active
            ? t("Deactivate this item? It can be activated again.")
            : t("Activate this item?");

        if (window.confirm(question)) {
            router.patch(
                `${url}/${item.id}/status`,
                { is_active: !item.is_active },
                actionOptions,
            );
        }
    };

    const archive = (item: Item) => {
        const question = item.archived
            ? t("Restore this item?")
            : t("Archive this item? It can be restored.");

        if (!window.confirm(question)) {
            return;
        }

        if (item.archived) {
            router.post(`${url}/${item.id}/restore`, {}, actionOptions);
        } else {
            router.delete(`${url}/${item.id}`, actionOptions);
        }
    };

    return (
        <div className="module-index" dir={direction} aria-busy={loading}>
            <Head title={title} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={title} description={clinic.name} />
                {abilities.create && (
                    <Button onClick={() => setEditor("new")}>
                        {t("Add item")}
                    </Button>
                )}
            </div>
            {!abilities.create && !abilities.update && (
                <p role="note" className="text-sm text-muted-foreground">
                    {t("You can view inventory items but cannot change them.")}
                </p>
            )}
            <div className="flex flex-wrap items-center gap-3">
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
                        aria-label={t("Search by SKU or name")}
                        placeholder={t("Search by SKU or name")}
                    />
                    <Button type="submit" variant="outline">
                        {t("Search")}
                    </Button>
                </form>
                <select
                    className={selectStyle}
                    aria-label={t("Category")}
                    value={filters.category}
                    onChange={(event) =>
                        visit({ category: event.target.value })
                    }
                >
                    <option value="">{t("All categories")}</option>
                    {categories.map((category) => (
                        <option key={category.id} value={category.id}>
                            {category.name}
                        </option>
                    ))}
                </select>
                <select
                    className={selectStyle}
                    aria-label={t("Base unit")}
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
                    aria-label={t("Lot tracking")}
                    value={filters.lot}
                    onChange={(event) =>
                        visit({ lot: event.target.value as Filters["lot"] })
                    }
                >
                    <option value="">{t("All tracking")}</option>
                    <option value="yes">{t("Lot tracked")}</option>
                    <option value="no">{t("Not lot tracked")}</option>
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
                    <option value="inactive">{t("Inactive")}</option>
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
                                    ["sku", "SKU"],
                                    ["name", "Name"],
                                    ["category", "Category"],
                                    ["unit", "Base unit"],
                                    ["is_active", "Status"],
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
                                {t("Tracking")}
                            </th>
                            {(abilities.update || viewUnits) && (
                                <th scope="col" className="p-3 text-start">
                                    {t("Actions")}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {items.data.map((item) => (
                            <tr key={item.id} className="border-t">
                                <td className="p-3">
                                    <bdi dir="ltr">{item.sku}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{item.name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{item.category_name}</bdi>
                                </td>
                                <td className="p-3">
                                    <bdi>{item.unit_name}</bdi>
                                </td>
                                <td className="p-3">
                                    {t(
                                        item.archived
                                            ? "Archived"
                                            : item.is_active
                                              ? "Active"
                                              : "Inactive",
                                    )}
                                </td>
                                <td className="p-3">
                                    {t(
                                        item.expiry_tracking
                                            ? "Lot and expiry"
                                            : item.lot_tracking
                                              ? "Lot"
                                              : "None",
                                    )}
                                </td>
                                {(abilities.update || viewUnits) && (
                                    <td className="flex gap-2 p-3">
                                        {viewUnits && (
                                            <Button
                                                asChild
                                                variant="outline"
                                                size="sm"
                                            >
                                                <Link
                                                    href={`/clinic/${clinic.id}/inventory-item-units?item=${item.id}`}
                                                >
                                                    {t("Units")}
                                                </Link>
                                            </Button>
                                        )}
                                        {abilities.update && (
                                            <>
                                                {!item.archived && (
                                                    <>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setEditor(item)
                                                            }
                                                        >
                                                            {t("Edit")}
                                                        </Button>
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            disabled={saving}
                                                            onClick={() =>
                                                                toggle(item)
                                                            }
                                                        >
                                                            {t(
                                                                item.is_active
                                                                    ? "Deactivate"
                                                                    : "Activate",
                                                            )}
                                                        </Button>
                                                    </>
                                                )}
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    disabled={saving}
                                                    onClick={() =>
                                                        archive(item)
                                                    }
                                                >
                                                    {t(
                                                        item.archived
                                                            ? "Restore"
                                                            : "Archive",
                                                    )}
                                                </Button>
                                            </>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {items.data.length === 0 && (
                            <tr>
                                <td colSpan={7} className="p-6 text-center">
                                    {t("No inventory items found.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="flex flex-wrap items-center gap-3">
                {items.prev_page_url && (
                    <Link href={items.prev_page_url} preserveScroll>
                        {t("Previous")}
                    </Link>
                )}
                <span className="text-sm">
                    {t("Page :current of :last", {
                        current: items.current_page,
                        last: items.last_page,
                    })}
                </span>
                {items.next_page_url && (
                    <Link href={items.next_page_url} preserveScroll>
                        {t("Next")}
                    </Link>
                )}
            </div>
            {editor && (
                <ItemForm
                    key={editor === "new" ? "new" : editor.id}
                    url={url}
                    item={editor === "new" ? null : editor}
                    categories={categories}
                    units={units}
                    close={() => setEditor(null)}
                />
            )}
        </div>
    );
}

function ItemForm({
    url,
    item,
    categories,
    units,
    close,
}: {
    url: string;
    item: Item | null;
    categories: Category[];
    units: Unit[];
    close: () => void;
}) {
    const { t, direction } = useTrans();
    const form = useForm({
        sku: item?.sku ?? "",
        name: item?.name ?? "",
        category_id: item ? String(item.category_id) : "",
        base_unit_code: item?.base_unit_code ?? "",
        lot_tracking: item?.lot_tracking ?? false,
        expiry_tracking: item?.expiry_tracking ?? false,
    });
    // An item keeps a category that has since been deactivated; others are not offered.
    const offered = categories.filter(
        (category) => category.is_active || category.id === item?.category_id,
    );

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        // The server refuses a SKU on an update.
        form.transform((data) => {
            if (!item) {
                return data;
            }

            const { sku: _sku, ...rest } = data;

            return rest as typeof data;
        });
        const options = { preserveScroll: true, onSuccess: close };

        if (item) {
            form.put(`${url}/${item.id}`, options);
        } else {
            form.post(url, options);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && close()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {t(item ? "Edit item" : "Add item")}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            "The SKU cannot be changed after the item is added.",
                        )}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4" dir={direction}>
                    <label className="block space-y-1 text-sm">
                        <span>{t("SKU")}</span>
                        <Input
                            required
                            dir="ltr"
                            maxLength={160}
                            readOnly={item !== null}
                            value={form.data.sku}
                            onChange={(event) =>
                                form.setData(
                                    "sku",
                                    event.target.value.toUpperCase(),
                                )
                            }
                        />
                        <InputError message={form.errors.sku} />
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
                        <span>{t("Category")}</span>
                        <select
                            required
                            className={`${selectStyle} w-full`}
                            value={form.data.category_id}
                            onChange={(event) =>
                                form.setData("category_id", event.target.value)
                            }
                        >
                            <option value="">{t("Choose…")}</option>
                            {offered.map((category) => (
                                <option key={category.id} value={category.id}>
                                    {category.name}
                                </option>
                            ))}
                        </select>
                        <InputError message={form.errors.category_id} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Base unit")}</span>
                        <select
                            required
                            className={`${selectStyle} w-full`}
                            value={form.data.base_unit_code}
                            onChange={(event) =>
                                form.setData(
                                    "base_unit_code",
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
                        <InputError message={form.errors.base_unit_code} />
                    </label>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            name="lot_tracking"
                            checked={form.data.lot_tracking}
                            onChange={(event) =>
                                form.setData({
                                    ...form.data,
                                    lot_tracking: event.target.checked,
                                    expiry_tracking:
                                        event.target.checked &&
                                        form.data.expiry_tracking,
                                })
                            }
                        />
                        <span>{t("Track lots")}</span>
                    </label>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            name="expiry_tracking"
                            disabled={!form.data.lot_tracking}
                            checked={form.data.expiry_tracking}
                            onChange={(event) =>
                                form.setData(
                                    "expiry_tracking",
                                    event.target.checked,
                                )
                            }
                        />
                        <span>
                            {t("Track expiry dates (needs lot tracking)")}
                        </span>
                    </label>
                    <InputError message={form.errors.expiry_tracking} />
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
