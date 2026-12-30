import { Head, router } from "@inertiajs/react";
import { ArrowDown, ArrowUp, Plus } from "lucide-react";
import { useState } from "react";
import Heading from "@/components/heading";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Item = { id: number; sku: string; name: string; base_unit_code: string };
type Line = Item & { item_id: number; quantity: string; unit_cost_snapshot: string; expected_on: string; total: string };
type Filters = {
    q: string;
    status: "active" | "archived";
    sort: "sku" | "name" | "quantity" | "unit_cost_snapshot" | "expected_on";
    dir: "asc" | "desc";
};
type Props = {
    clinic: { id: number; name: string };
    branch: { id: number; name: string };
    order: { id: number; po_no: string; date: string; currency_code: string; draft: boolean; total: string };
    items: Item[];
    lines: Paginated<Line>;
    filters: Filters;
    abilities: Record<"view" | "create" | "update" | "archive" | "restore", boolean>;
};
const selectClass = "block h-9 w-full min-w-0 max-w-full rounded-md border bg-background px-2 text-sm";

export default function PurchaseOrderItems({ clinic, branch, order, items, lines, filters, abilities }: Props) {
    const { t, direction } = useTrans();
    const parent = `/clinics/${clinic.id}/branches/${branch.id}/purchase-orders`;
    const base = `${parent}/${order.id}/items`;
    const archived = filters.status === "archived";
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [editor, setEditor] = useState<Line | "new" | null>(null);
    const [itemId, setItemId] = useState("");
    const [confirm, setConfirm] = useState<number | null>(null);
    const editing = editor && editor !== "new" ? editor : null;
    const unit = editing?.base_unit_code ?? items.find((item) => item.id === Number(itemId))?.base_unit_code;
    const close = () => { setEditor(null); setConfirm(null); setErrors({}); setItemId(""); };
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
        const data = {
            quantity: String(form.get("quantity")),
            unit_cost_snapshot: String(form.get("unit_cost_snapshot")),
            expected_on: String(form.get("expected_on")),
        };
        if (editing) router.put(`${base}/${editing.id}`, data, options);
        else router.post(base, { ...data, item_id: itemId }, options);
    };
    const move = (id: number) => {
        if (archived) router.post(`${base}/${id}/restore`, {}, options);
        else router.delete(`${base}/${id}`, options);
    };
    const action = archived ? t("Restore") : t("Archive");
    return (
        <div dir={direction} aria-busy={busy} className="module-index">
            <Head title={t("Order items")} />
            <Button disabled={busy} variant="outline" size="sm" onClick={() => router.get(parent)}>{t("Purchase orders")}</Button>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Order items")} description={`${clinic.name} · ${branch.name}`} />
                {order.draft && abilities.create && !archived && !editor &&
                    <Button disabled={busy} onClick={() => { close(); setEditor("new"); }}><Plus />{t("Add order item")}</Button>}
            </div>
            <dl className="flex flex-wrap justify-between gap-4 rounded-xl border bg-muted/40 p-4 text-sm">
                <div className="min-w-0"><dt>{t("Order number")}</dt><dd className="font-semibold wrap-anywhere"><bdi>{order.po_no}</bdi></dd></div>
                <div><dt>{t("Order date")}</dt><dd dir="ltr">{order.date}</dd></div>
                <div className="min-w-0"><dt>{t("Order total")}</dt><dd className="text-lg font-semibold wrap-anywhere"><bdi dir="ltr">{order.total} {order.currency_code}</bdi></dd></div>
            </dl>
            {!order.draft && <p className="text-sm text-muted-foreground">{t("Only draft orders allow this action.")}</p>}
            {busy && <p role="status">{t("Loading…")}</p>}
            {Object.keys(errors).length > 0 && <ul role="alert" className="text-sm text-destructive">
                {Object.entries(errors).map(([field, message]) => <li key={field}>{message}</li>)}
            </ul>}
            {editor && order.draft && !archived && (
                <form key={editing?.id ?? "new"} className="space-y-4 rounded-xl border p-4" onSubmit={save}>
                    {editing && <h3 className="font-semibold"><bdi>{editing.sku}</bdi> · <bdi>{editing.name}</bdi></h3>}
                    <fieldset disabled={busy} className="grid min-w-0 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                        {!editing && <label className="min-w-0">{t("Inventory item")}
                            <select className={selectClass} name="item_id" value={itemId} onChange={(e) => setItemId(e.target.value)}
                                required aria-invalid={!!errors.item_id}>
                                <option value="">{t("Choose an active item in this clinic.")}</option>
                                {items.map((item) => <option key={item.id} value={item.id}>{item.sku} · {item.name}</option>)}
                            </select>
                        </label>}
                        <label>{t("Quantity")} {unit && <bdi>({unit})</bdi>}
                            <Input name="quantity" required inputMode="decimal" dir="ltr" maxLength={19}
                                defaultValue={editing?.quantity} aria-invalid={!!errors.quantity} />
                        </label>
                        <label>{t("Unit cost")} <bdi>({order.currency_code})</bdi>
                            <Input name="unit_cost_snapshot" required inputMode="decimal" dir="ltr" maxLength={20}
                                defaultValue={editing?.unit_cost_snapshot} aria-invalid={!!errors.unit_cost_snapshot} />
                        </label>
                        <label className="min-w-0">{t("Expected delivery")}
                            <Input name="expected_on" required type="date" dir="ltr" min={order.date}
                                defaultValue={editing?.expected_on} aria-invalid={!!errors.expected_on} />
                        </label>
                    </fieldset>
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={busy} type="submit">{t("Save")}</Button>
                        <Button disabled={busy} type="button" variant="ghost" onClick={close}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            <form className="flex flex-wrap items-end gap-3 text-sm" onSubmit={(event) => {
                event.preventDefault();
                visit({ q: String(new FormData(event.currentTarget).get("q") || "") });
            }}>
                <label className="grow">{t("SKU or item name")}
                    <Input name="q" type="search" defaultValue={filters.q} maxLength={100} disabled={busy} />
                </label>
                <Button type="submit" disabled={busy} variant="outline">{t("Search")}</Button>
                <label>{t("Status")}
                    <select className={selectClass} disabled={busy} value={filters.status}
                        onChange={(e) => visit({ status: e.target.value as Filters["status"] })}>
                        <option value="active">{t("Active")}</option>
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label>{t("Sort by")}
                    <select className={selectClass} disabled={busy} value={filters.sort}
                        onChange={(e) => visit({ sort: e.target.value as Filters["sort"] })}>
                        <option value="expected_on">{t("Expected delivery")}</option>
                        <option value="sku">{t("SKU")}</option>
                        <option value="name">{t("Name")}</option>
                        <option value="quantity">{t("Quantity")}</option>
                        <option value="unit_cost_snapshot">{t("Unit cost")}</option>
                    </select>
                </label>
                <Button type="button" variant="outline" disabled={busy} aria-label={filters.dir === "asc" ? t("Descending") : t("Ascending")}
                    onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? <ArrowUp /> : <ArrowDown />}
                </Button>
            </form>
            {!lines.data.length ? <p className="rounded-xl border border-dashed p-8 text-center">{t("No order items found.")}</p> :
                <ul className="divide-y rounded-xl border">
                    {lines.data.map((line) => <li key={line.id} className="flex flex-wrap items-center justify-between gap-4 p-4">
                        <div className="min-w-0 space-y-1 text-sm wrap-anywhere">
                            <strong><bdi>{line.sku}</bdi> · <bdi>{line.name}</bdi></strong>
                            <p>{t("Expected delivery")} <bdi dir="ltr">{line.expected_on}</bdi></p>
                            <p><bdi dir="ltr">{line.quantity} {line.base_unit_code} × {line.unit_cost_snapshot} {order.currency_code}</bdi></p>
                        </div>
                        <strong className="min-w-0 wrap-anywhere"><bdi dir="ltr">{line.total} {order.currency_code}</bdi></strong>
                        {order.draft && <div className="flex flex-wrap items-center gap-2">
                            {confirm === line.id ? <>
                                <span className="text-sm">{action}</span>
                                <Button size="sm" disabled={busy} onClick={() => move(line.id)}>{t("Confirm")}</Button>
                                <Button size="sm" variant="ghost" disabled={busy} onClick={close}>{t("Cancel")}</Button>
                            </> : <>
                                {!archived && abilities.update && <Button size="sm" variant="outline" disabled={busy}
                                    onClick={() => { close(); setEditor(line); window.scrollTo({ top: 0 }); }}>{t("Edit")}</Button>}
                                {(archived ? abilities.restore : abilities.archive) && <Button size="sm" variant="outline"
                                    disabled={busy} onClick={() => { close(); setConfirm(line.id); }}>{action}</Button>}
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
