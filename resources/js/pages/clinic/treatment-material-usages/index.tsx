import { Head, router } from "@inertiajs/react";
import { ArrowDown, ArrowUp, ChevronLeft, Info, PackageOpen, Plus, Search } from "lucide-react";
import { useState } from "react";
import Heading from "@/components/heading";
import StockActions, { type MovementAccess } from "@/components/stock-actions";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Status = "draft" | "posted" | "reversed";
type Named = { id: number; name: string };
type Item = Named & { sku: string; base_unit_code: string; lot_tracking: boolean };
type Lot = { id: number; lot_code: string; stock_location_id: number; item_id: number };
type Usage = Named & {
    status: Status; editable: boolean; item_id: number; sku: string; base_unit_code: string;
    quantity_base: string; unit_cost_snapshot: string; total: string | null; currency: string | null;
    procedure_id: number | null; lot_id: number | null; lot_code: string | null;
    stock_location_id: number; location: string; posted_at: string | null;
};
type Filters = {
    q: string; status: Status | "all"; sort: "id" | "sku" | "name" | "quantity_base" | "unit_cost_snapshot"; dir: "asc" | "desc";
};
type Props = {
    movement?: MovementAccess;
    clinic: number; branch: Named & { currency_code: string }; session: number;
    items: Item[]; lots: Lot[]; procedures: Named[]; locations: Named[];
    usages: Paginated<Usage>; filters: Filters;
    abilities: Record<"view" | "create" | "update" | "post" | "reverse" | "editable" | "procedures" | "lots", boolean>;
};
const selectClass = "block h-9 w-full min-w-0 max-w-full rounded-md border bg-background px-2 text-sm";
const badge = {
    draft: "bg-muted text-muted-foreground",
    posted: "bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200",
    reversed: "bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200",
};

export default function TreatmentMaterials({ movement, clinic, branch, session, items, lots, procedures, locations, usages, filters, abilities }: Props) {
    const { t, direction } = useTrans();
    const parent = `/clinics/${clinic}/branches/${branch.id}/treatment-sessions`;
    const base = `${parent}/${session}/materials`;
    const [editor, setEditor] = useState<Usage | "new" | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [itemId, setItemId] = useState("");
    const [locationId, setLocationId] = useState("");
    const editing = editor && editor !== "new" ? editor : null;
    const item = items.find((i) => i.id === Number(itemId));
    const eligible = lots.filter((lot) => lot.item_id === item?.id && lot.stock_location_id === Number(locationId));
    const statuses = { draft: t("Draft"), posted: t("Posted"), reversed: t("Reversed") };
    const open = (row: Usage | "new" | null) => {
        setEditor(row);
        setErrors({});
        setItemId(row && row !== "new" ? String(row.item_id) : "");
        setLocationId(row && row !== "new" ? String(row.stock_location_id) : "");
        if (row) window.scrollTo({ top: 0 });
    };
    const options = {
        preserveScroll: true,
        onStart: () => { setBusy(true); setErrors({}); },
        onError: (messages: Record<string, string>) => { setErrors(messages); window.scrollTo({ top: 0 }); },
        onFinish: () => setBusy(false),
        onSuccess: () => open(null),
    };
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, options);
    const save = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const data = {
            expected_currency: branch.currency_code,
            item_id: itemId,
            stock_location_id: locationId,
            procedure_id: String(form.get("procedure_id") || "") || null,
            lot_id: String(form.get("lot_id") || "") || null,
            quantity_base: String(form.get("quantity_base")),
            unit_cost_snapshot: String(form.get("unit_cost_snapshot")),
        };
        if (editing) router.put(`${base}/${editing.id}`, data, options);
        else router.post(base, data, options);
    };
    const hasOptions = items.length > 0 && locations.length > 0;
    return (
        <div dir={direction} aria-busy={busy} className="module-index">
            <Head title={t("Treatment materials")} />
            <Button disabled={busy} variant="outline" size="sm" onClick={() => router.get(parent)}>
                <ChevronLeft className="rtl:rotate-180" />{t("Treatment sessions")}
            </Button>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Treatment materials")} description={`${branch.name} · ${t("Session")} #${session}`} />
                {abilities.editable && abilities.create && hasOptions && !editor &&
                    <Button disabled={busy} onClick={() => open("new")}><Plus />{t("Add material")}</Button>}
            </div>
            {!abilities.editable && <p className="text-sm">{t("This session is read-only for material usage.")}</p>}
            {abilities.editable && (abilities.create || abilities.update) && !hasOptions &&
                <p className="text-sm">{t("An active item and stock location are required.")}</p>}
            <p id="stock-help" className="flex items-start gap-2 text-sm text-muted-foreground">
                <Info className="mt-0.5 size-4 shrink-0" />
                <span>{t("Drafts do not deduct stock.")} {t("Post to deduct stock once.")}</span>
            </p>
            {busy && <p role="status">{t("Loading…")}</p>}
            {Object.keys(errors).length > 0 && <ul role="alert" className="text-sm text-destructive">
                {Object.entries(errors).map(([field, message]) => <li key={field}>{message}</li>)}
            </ul>}
            {editor && abilities.editable && (
                <form key={editing?.id ?? "new"} onSubmit={save} className="space-y-4 rounded-xl border p-4">
                    <h3 className="font-semibold">{editing ? t("Edit draft") : t("Add material")}</h3>
                    <fieldset disabled={busy} className="grid min-w-0 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        <label className="min-w-0">{t("Inventory item")}
                            <select className={selectClass} name="item_id" required value={itemId}
                                onChange={(e) => setItemId(e.target.value)} aria-invalid={!!errors.item_id}>
                                <option value="">{t("Choose an active item in this clinic.")}</option>
                                {items.map((i) => <option key={i.id} value={i.id}>{i.sku} · {i.name}</option>)}
                            </select>
                        </label>
                        <label className="min-w-0">{t("Stock location")}
                            <select className={selectClass} name="stock_location_id" required value={locationId}
                                onChange={(e) => setLocationId(e.target.value)} aria-invalid={!!errors.stock_location_id}>
                                <option value="">—</option>
                                {locations.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
                            </select>
                        </label>
                        {item?.lot_tracking && <label className="min-w-0">{t("Lot code")}
                            <select key={itemId + "-" + locationId} name="lot_id" required className={selectClass}
                                defaultValue={editing?.lot_id ?? ""} aria-invalid={!!errors.lot_id || !!errors.location_ids}>
                                <option value="">—</option>
                                {eligible.map((l) => <option key={l.id} value={l.id}>{l.lot_code}</option>)}
                            </select>
                            {locationId && !eligible.length && <span>{t("No usable lot at this location.")}</span>}
                        </label>}
                        {abilities.procedures && <label className="min-w-0">{t("Procedure")}
                            <select name="procedure_id" className={selectClass} defaultValue={editing?.procedure_id ?? ""} aria-invalid={!!errors.procedure_id}>
                                <option value="">{t("Session only")}</option>
                                {procedures.map((p) => <option key={p.id} value={p.id}>#{p.id} · {p.name}</option>)}
                            </select>
                        </label>}
                        <label className="min-w-0">{t("Quantity")} {item && <bdi>({item.base_unit_code})</bdi>}
                            <Input name="quantity_base" dir="ltr" inputMode="decimal" maxLength={19} required
                                defaultValue={editing?.quantity_base} aria-invalid={!!errors.quantity_base} />
                        </label>
                        <label className="min-w-0">{t("Unit cost")} <bdi>({branch.currency_code})</bdi>
                            <Input key={branch.currency_code} name="unit_cost_snapshot" dir="ltr" inputMode="decimal" maxLength={20} required
                                defaultValue={editing?.unit_cost_snapshot} aria-invalid={!!errors.unit_cost_snapshot} />
                        </label>
                    </fieldset>
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" disabled={busy || (item?.lot_tracking && !eligible.length)}>{t("Save draft")}</Button>
                        <Button type="button" variant="outline" disabled={busy} onClick={() => open(null)}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            <form className="flex flex-wrap items-end gap-3 text-sm" onSubmit={(event) => {
                event.preventDefault();
                visit({ q: String(new FormData(event.currentTarget).get("q") || "") });
            }}>
                <label className="grow">{t("Item, SKU, lot or location")}
                    <Input name="q" type="search" maxLength={100} disabled={busy} defaultValue={filters.q} />
                </label>
                <Button type="submit" variant="outline" disabled={busy}><Search />{t("Search")}</Button>
                <label>{t("Status")}
                    <select className={selectClass} value={filters.status} disabled={busy}
                        onChange={(e) => visit({ status: e.target.value as Filters["status"] })}>
                        <option value="all">{t("All statuses")}</option>
                        {Object.entries(statuses).map(([key, text]) => <option key={key} value={key}>{text}</option>)}
                    </select>
                </label>
                <label>{t("Sort by")}
                    <select className={selectClass} value={filters.sort} disabled={busy}
                        onChange={(e) => visit({ sort: e.target.value as Filters["sort"] })}>
                        <option value="id">{t("Usage ID")}</option>
                        <option value="sku">{t("SKU")}</option>
                        <option value="name">{t("Name")}</option>
                        <option value="quantity_base">{t("Quantity")}</option>
                        <option value="unit_cost_snapshot">{t("Unit cost")}</option>
                    </select>
                </label>
                <Button type="button" variant="outline" disabled={busy} aria-label={filters.dir === "asc" ? t("Descending") : t("Ascending")}
                    onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? <ArrowUp /> : <ArrowDown />}
                </Button>
            </form>
            {!usages.data.length ? <div className="flex flex-col items-center gap-3 rounded-xl border border-dashed p-8 text-center">
                <PackageOpen className="size-7 text-muted-foreground" />
                <p>{t("No material usage found.")}</p>
            </div> : <ul className="divide-y rounded-xl border">
                {usages.data.map((row) => <li key={row.id} className="flex flex-wrap items-center justify-between gap-4 p-4">
                    <div className="min-w-0 space-y-1 text-sm wrap-anywhere">
                        <div className="flex flex-wrap items-center gap-2">
                            <strong className="min-w-0"><bdi>{row.sku}</bdi> · <bdi>{row.name}</bdi></strong>
                            <span className={`rounded-full px-2 py-1 text-xs font-medium ${badge[row.status]}`}>{statuses[row.status]}</span>
                        </div>
                        <p><bdi>{row.location}</bdi>{row.lot_code && <> · {t("Lot code")} <bdi>{row.lot_code}</bdi></>}
                            {row.procedure_id && <> · {t("Procedure")} <bdi>#{row.procedure_id}</bdi></>}</p>
                        <p><bdi dir="ltr">{row.quantity_base} {row.base_unit_code} × {row.unit_cost_snapshot} {row.currency}</bdi></p>
                        {row.posted_at && <p><bdi dir="ltr">{row.posted_at}</bdi></p>}
                    </div>
                    <strong className="min-w-0 wrap-anywhere">{row.total !== null
                        ? <bdi dir="ltr">{row.total} {row.currency}</bdi> : t("Currency unavailable")}</strong>
                    <div className="flex flex-wrap gap-2">
                        {row.editable && abilities.editable && abilities.update && hasOptions &&
                            <Button variant="outline" size="sm" disabled={busy} onClick={() => open(row)}>{t("Edit")}</Button>}
                        {row.status === "draft" && abilities.post && <StockActions busy={busy} action="post" enabled={!!movement?.post && abilities.editable}
                            submit={() => router.patch(base + "/" + row.id + "/post", {}, options)} />}
                        {row.status === "posted" && abilities.reverse && <StockActions busy={busy} action="reverse" enabled={!!movement?.reverse && abilities.editable}
                            submit={(reason) => router.patch(base + "/" + row.id + "/reverse", { reason }, options)} />}
                    </div>
                </li>)}
            </ul>}
            {usages.last_page > 1 && <nav aria-label={t("Pagination")} className="flex flex-wrap items-center gap-3">
                <Button variant="outline" disabled={busy || !usages.prev_page_url} onClick={() => usages.prev_page_url && router.get(usages.prev_page_url, {}, options)}>{t("Previous")}</Button>
                <bdi dir="ltr">{usages.current_page} / {usages.last_page}</bdi>
                <Button variant="outline" disabled={busy || !usages.next_page_url} onClick={() => usages.next_page_url && router.get(usages.next_page_url, {}, options)}>{t("Next")}</Button>
            </nav>}
        </div>
    );
}
