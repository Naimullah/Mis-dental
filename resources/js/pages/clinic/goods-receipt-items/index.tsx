import { Head, router } from "@inertiajs/react";
import { ArrowDown, ArrowUp, Plus } from "lucide-react";
import { useState } from "react";
import Heading from "@/components/heading";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type OrderLine = { id: number; item_id: number; sku: string; name: string; base_unit_code: string; quantity: string; lot_tracking: boolean };
type Lot = { id: number; item_id: number; lot_code: string; expiry_date: string | null };
type Location = { id: number; code: string; name: string };
type Line = {
    id: number; purchase_order_item_id: number; lot_id: number | null; stock_location_id: number;
    quantity_base: string; unit_cost_snapshot: string; sku: string; name: string; base_unit_code: string;
    lot_code: string | null; location_code: string; location_name: string;
};
type Filters = { q: string; sort: "id" | "sku" | "name" | "quantity"; dir: "asc" | "desc" };
type Props = {
    clinic: { id: number; name: string };
    branch: { id: number; name: string };
    receipt: { id: number; receipt_no: string; draft: boolean };
    orderLines: OrderLine[];
    lots: Lot[];
    locations: Location[];
    lines: Paginated<Line>;
    filters: Filters;
    abilities: Record<"view" | "create" | "update", boolean>;
};
const selectClass = "block h-9 w-full min-w-0 max-w-full rounded-md border bg-background px-2 text-sm";

export default function GoodsReceiptItems({ clinic, branch, receipt, orderLines, lots, locations, lines, filters, abilities }: Props) {
    const { t, direction } = useTrans();
    const parent = `/clinics/${clinic.id}/branches/${branch.id}/goods-receipts`;
    const base = `${parent}/${receipt.id}/items`;
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [editor, setEditor] = useState<Line | "new" | null>(null);
    const [orderLineId, setOrderLineId] = useState("");
    const [confirm, setConfirm] = useState<number | null>(null);
    const editing = editor && editor !== "new" ? editor : null;
    const chosen = orderLines.find((line) => line.id === (editing?.purchase_order_item_id ?? Number(orderLineId)));
    const close = () => { setEditor(null); setConfirm(null); setErrors({}); setOrderLineId(""); };
    const options = {
        preserveScroll: true,
        onStart: () => { setBusy(true); setErrors({}); },
        onFinish: () => setBusy(false),
        onError: (messages: Record<string, string>) => { setErrors(messages); window.scrollTo({ top: 0 }); },
        onSuccess: close,
    };
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, options);
    const save = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const lot = form.get("lot_id");
        const data = {
            lot_id: lot ? Number(lot) : null,
            stock_location_id: Number(form.get("stock_location_id")),
            quantity_base: form.get("quantity_base") as string,
        };
        if (editing) router.put(`${base}/${editing.id}`, data, options);
        else router.post(base, { ...data, purchase_order_item_id: Number(orderLineId) }, options);
    };
    return (
        <div dir={direction} aria-busy={busy} className="module-index">
            <Head title={t("Receipt items")} />
            <Button disabled={busy} variant="outline" size="sm" onClick={() => router.get(parent)}>{t("Goods receipts")}</Button>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Receipt items")} description={`${clinic.name} · ${branch.name}`} />
                {receipt.draft && abilities.create && !editor && orderLines.length > 0 &&
                    <Button disabled={busy} onClick={() => { close(); setEditor("new"); }}><Plus />{t("Add receipt item")}</Button>}
            </div>
            <p className="rounded-xl border bg-muted/40 p-4 text-sm wrap-anywhere">{t("Receipt number")}: <bdi className="font-semibold">{receipt.receipt_no}</bdi></p>
            {!receipt.draft && <p className="text-sm text-muted-foreground">{t("Only draft goods receipts can be edited.")}</p>}
            {receipt.draft && abilities.create && !orderLines.length && <p className="text-sm">{t("This order has no lines.")}</p>}
            {busy && <p role="status">{t("Loading…")}</p>}
            {Object.keys(errors).length > 0 && <ul role="alert" className="text-sm text-destructive">
                {Object.entries(errors).map(([field, message]) => <li key={field}>{message}</li>)}
            </ul>}
            {editor && receipt.draft && (
                <form key={editing?.id ?? "new"} className="space-y-4 rounded-xl border p-4" onSubmit={save}>
                    {editing && <h3 className="font-semibold"><bdi>{editing.sku}</bdi> · <bdi>{editing.name}</bdi></h3>}
                    <fieldset disabled={busy} className="grid min-w-0 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                        {!editing && <label className="min-w-0">{t("Order line")}
                            <select className={selectClass} name="purchase_order_item_id" value={orderLineId} required
                                onChange={(e) => setOrderLineId(e.target.value)} aria-invalid={!!errors.purchase_order_item_id}>
                                <option value="">{t("Choose a line of this receipt's order.")}</option>
                                {orderLines.map((line) => <option key={line.id} value={line.id}>
                                    {`${line.sku} · ${line.name} · ${line.quantity} ${line.base_unit_code}`}
                                </option>)}
                            </select>
                        </label>}
                        <label>{t("Quantity")} {chosen && <bdi>({chosen.base_unit_code})</bdi>}
                            <Input name="quantity_base" required inputMode="decimal" dir="ltr" maxLength={19}
                                defaultValue={editing?.quantity_base} aria-invalid={!!errors.quantity_base} />
                        </label>
                        {chosen?.lot_tracking && <label className="min-w-0">{t("Lot")}
                            <select key={chosen.id} className={selectClass} name="lot_id" required defaultValue={editing?.lot_id ?? ""}
                                aria-invalid={!!errors.lot_id}>
                                <option value="">{t("Choose a lot of this item.")}</option>
                                {lots.filter((lot) => lot.item_id === chosen.item_id).map((lot) => <option key={lot.id} value={lot.id}>
                                    {lot.expiry_date ? `${lot.lot_code} · ${lot.expiry_date}` : lot.lot_code}
                                </option>)}
                            </select>
                        </label>}
                        <label className="min-w-0">{t("Stock location")}
                            <select className={selectClass} name="stock_location_id" required
                                defaultValue={editing?.stock_location_id ?? ""} aria-invalid={!!errors.stock_location_id}>
                                <option value="">{t("Choose an active location in this branch.")}</option>
                                {locations.map((location) => <option key={location.id} value={location.id}>{`${location.code} · ${location.name}`}</option>)}
                            </select>
                        </label>
                    </fieldset>
                    <p className="text-sm text-muted-foreground">{t("The item and unit cost come from the order line.")}</p>
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={busy} type="submit">{t("Save")}</Button>
                        <Button disabled={busy} type="button" variant="ghost" onClick={close}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            <form className="flex flex-wrap items-end gap-3 text-sm" onSubmit={(event) => {
                event.preventDefault();
                visit({ q: (new FormData(event.currentTarget).get("q") as string | null) ?? "" });
            }}>
                <label className="grow">{t("Search by item or lot")}
                    <Input name="q" type="search" defaultValue={filters.q} maxLength={100} disabled={busy} />
                </label>
                <Button type="submit" disabled={busy} variant="outline">{t("Search")}</Button>
                <label>{t("Sort by")}
                    <select className={selectClass} disabled={busy} value={filters.sort}
                        onChange={(e) => visit({ sort: e.target.value as Filters["sort"] })}>
                        <option value="id">{t("Order added")}</option>
                        <option value="sku">{t("SKU")}</option>
                        <option value="name">{t("Name")}</option>
                        <option value="quantity">{t("Quantity")}</option>
                    </select>
                </label>
                <Button type="button" variant="outline" disabled={busy} aria-label={filters.dir === "asc" ? t("Descending") : t("Ascending")}
                    onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? <ArrowUp /> : <ArrowDown />}
                </Button>
            </form>
            {!lines.data.length ? <p className="rounded-xl border border-dashed p-8 text-center">{t("No receipt items found.")}</p> :
                <ul className="divide-y rounded-xl border">
                    {lines.data.map((line) => <li key={line.id} className="flex flex-wrap items-center justify-between gap-4 p-4">
                        <div className="min-w-0 space-y-1 text-sm wrap-anywhere">
                            <strong><bdi>{line.sku}</bdi> · <bdi>{line.name}</bdi></strong>
                            {line.lot_code && <p>{t("Lot")}: <bdi>{line.lot_code}</bdi></p>}
                            <p>{t("Stock location")}: <bdi>{line.location_code}</bdi> · <bdi>{line.location_name}</bdi></p>
                            <p><bdi dir="ltr">{`${line.quantity_base} ${line.base_unit_code} × ${line.unit_cost_snapshot}`}</bdi></p>
                        </div>
                        {receipt.draft && abilities.update && <div className="flex flex-wrap items-center gap-2">
                            {confirm === line.id ? <>
                                <span className="text-sm">{t("Remove this line?")}</span>
                                <Button size="sm" variant="destructive" disabled={busy}
                                    onClick={() => router.delete(`${base}/${line.id}`, options)}>{t("Confirm")}</Button>
                                <Button size="sm" variant="ghost" disabled={busy} onClick={close}>{t("Cancel")}</Button>
                            </> : <>
                                <Button size="sm" variant="outline" disabled={busy}
                                    onClick={() => { close(); setEditor(line); window.scrollTo({ top: 0 }); }}>{t("Edit")}</Button>
                                <Button size="sm" variant="outline" disabled={busy}
                                    onClick={() => { close(); setConfirm(line.id); }}>{t("Remove")}</Button>
                            </>}
                        </div>}
                    </li>)}
                </ul>}
            {lines.last_page > 1 && <nav aria-label={t("Pagination")} className="flex items-center gap-3">
                <Button variant="outline" disabled={busy || !lines.prev_page_url} onClick={() => lines.prev_page_url && router.get(lines.prev_page_url, {}, options)}>{t("Previous")}</Button>
                <bdi dir="ltr">{lines.current_page} / {lines.last_page}</bdi>
                <Button variant="outline" disabled={busy || !lines.next_page_url} onClick={() => lines.next_page_url && router.get(lines.next_page_url, {}, options)}>{t("Next")}</Button>
            </nav>}
        </div>
    );
}
