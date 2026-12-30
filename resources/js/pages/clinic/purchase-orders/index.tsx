import { Head, router } from "@inertiajs/react";
import { ArrowDown, ArrowUp, ClipboardList, Plus } from "lucide-react";
import { useState } from "react";
import Heading from "@/components/heading";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Status = "draft" | "approved" | "partly_received" | "received" | "cancelled";
type Action = "archive" | "restore" | "cancel" | "approve";
type Order = {
    id: number;
    po_no: string;
    ordered_at: string;
    currency_code: string;
    supplier_id: number | null;
    supplier: string | null;
    status: Status;
    has_lines: boolean;
};
type Filters = {
    q: string;
    status: Status | "all" | "archived";
    sort: "ordered_at" | "po_no" | "currency_code" | "status";
    dir: "asc" | "desc";
};
type Props = {
    clinic: { id: number; name: string };
    branch: { id: number; name: string; currency_code: string | null };
    orders: Paginated<Order>;
    suppliers: { id: number; legal_name: string }[];
    currencies: string[];
    abilities: Record<Action | "view" | "create" | "update" | "lines", boolean>;
    filters: Filters;
};

const selectClass = "block h-9 w-full min-w-0 rounded-md border bg-background px-2 text-sm";

export default function PurchaseOrders({ clinic, branch, orders, suppliers, currencies, abilities, filters }: Props) {
    const { t, direction } = useTrans();
    const base = `/clinics/${clinic.id}/branches/${branch.id}/purchase-orders`;
    const archived = filters.status === "archived";
    const states = {
        draft: t("Draft"), approved: t("Approved"), partly_received: t("Partly received"),
        received: t("Received"), cancelled: t("Cancelled"),
    };
    const actions = { cancel: t("Cancel order"), archive: t("Archive"), restore: t("Restore"), approve: t("Approve") };
    const [editor, setEditor] = useState<Order | "new" | null>(null);
    const [confirm, setConfirm] = useState<{ id: number; action: Action } | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const editing = editor && editor !== "new" ? editor : null;
    const close = () => { setEditor(null); setConfirm(null); setErrors({}); };
    const options = {
        preserveScroll: true,
        onStart: () => { setBusy(true); setErrors({}); },
        onFinish: () => setBusy(false),
        onError: (messages: Record<string, string>) => setErrors(messages),
        onSuccess: close,
    };
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, options);
    const submit = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const fields = {
            supplier_id: String(data.get("supplier_id") || "") || null,
            currency_code: String(data.get("currency_code")),
            ordered_at: String(data.get("ordered_at")),
        };
        if (editing) router.put(`${base}/${editing.id}`, fields, options);
        else router.post(base, { ...fields, po_no: String(data.get("po_no")) }, options);
    };
    const change = (id: number, action: Action) => {
        const path = `${base}/${id}`;
        if (action === "archive") router.delete(path, options);
        if (action === "restore") router.post(`${path}/restore`, {}, options);
        if (action === "cancel") router.patch(`${path}/cancel`, {}, options);
        if (action === "approve") router.patch(`${path}/approve`, {}, options);
    };
    const ask = (id: number, action: Action) => (
        <Button size="sm" variant="outline" disabled={busy} onClick={() => { close(); setConfirm({ id, action }); }}>
            {actions[action]}
        </Button>
    );
    const currency = editing?.currency_code ?? branch.currency_code ?? "";
    return (
        <div dir={direction} aria-busy={busy} className="module-index">
            <Head title={t("Purchase orders")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Purchase orders")} description={`${clinic.name} · ${branch.name}`} />
                {abilities.create && !archived && !editor && (
                    <Button disabled={busy} onClick={() => { close(); setEditor("new"); }}>
                        <Plus />{t("New purchase order")}
                    </Button>
                )}
            </div>
            {busy && <p role="status">{t("Loading…")}</p>}
            {Object.keys(errors).length > 0 && <ul role="alert" className="space-y-1 text-sm text-destructive">
                {Object.entries(errors).map(([field, message]) => <li key={field}>{message}</li>)}
            </ul>}
            {editor && (
                <form key={editing?.id ?? "new"} onSubmit={submit} className="space-y-4 rounded-xl border p-4">
                    <h3 className="font-semibold">{editing ? <>{t("Edit draft")} · <bdi>{editing.po_no}</bdi></> : t("New purchase order")}</h3>
                    <fieldset disabled={busy} className="grid min-w-0 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                        {!editing && <label>{t("Order number")}
                            <Input name="po_no" dir="ltr" maxLength={40} required aria-invalid={!!errors.po_no} />
                        </label>}
                        <label className="min-w-0">{t("Ordered at (UTC)")}
                            <Input type="datetime-local" step="1" dir="ltr" name="ordered_at" required aria-invalid={!!errors.ordered_at}
                                defaultValue={editing?.ordered_at ?? new Date().toISOString().slice(0, 19)} />
                        </label>
                        <label className="min-w-0">{t("Supplier")}
                            <select className={selectClass} name="supplier_id" defaultValue={editing?.supplier_id ?? ""} aria-invalid={!!errors.supplier_id}>
                                <option value="">{t("No supplier")}</option>
                                {editing?.supplier_id && !suppliers.some((s) => s.id === editing.supplier_id) &&
                                    <option value={editing.supplier_id}>{editing.supplier} ({t("Inactive")})</option>}
                                {suppliers.map((s) => <option key={s.id} value={s.id}>{s.legal_name}</option>)}
                            </select>
                        </label>
                        <label>{t("Currency")}
                            <select className={selectClass} name="currency_code" dir="ltr" required aria-invalid={!!errors.currency_code}
                                defaultValue={currencies.includes(currency) ? currency : ""}>
                                <option value="">—</option>
                                {currencies.map((code) => <option key={code}>{code}</option>)}
                            </select>
                        </label>
                    </fieldset>
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={busy} type="submit">{t("Save draft")}</Button>
                        <Button disabled={busy} type="button" variant="ghost" onClick={close}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            <form className="flex flex-wrap items-end gap-3 text-sm" onSubmit={(event) => {
                event.preventDefault();
                visit({ q: String(new FormData(event.currentTarget).get("q") || "") });
            }}>
                <label className="grow">{t("Order number or supplier")}
                    <Input name="q" type="search" defaultValue={filters.q} maxLength={100} disabled={busy} />
                </label>
                <Button type="submit" disabled={busy} variant="outline">{t("Search")}</Button>
                <label>{t("Status")}
                    <select className={selectClass} disabled={busy} value={filters.status}
                        onChange={(e) => visit({ status: e.target.value as Filters["status"] })}>
                        <option value="all">{t("All")}</option>
                        {Object.entries(states).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                        <option value="archived">{t("Archived")}</option>
                    </select>
                </label>
                <label>{t("Sort by")}
                    <select className={selectClass} disabled={busy} value={filters.sort}
                        onChange={(e) => visit({ sort: e.target.value as Filters["sort"] })}>
                        <option value="ordered_at">{t("Ordered at (UTC)")}</option>
                        <option value="po_no">{t("Order number")}</option>
                        <option value="currency_code">{t("Currency")}</option>
                        <option value="status">{t("Status")}</option>
                    </select>
                </label>
                <Button type="button" variant="outline" disabled={busy} aria-label={filters.dir === "asc" ? t("Descending") : t("Ascending")}
                    onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? <ArrowUp /> : <ArrowDown />}
                </Button>
            </form>
            {!orders.data.length ? (
                <div className="grid justify-items-center gap-2 rounded-xl border border-dashed py-12 text-muted-foreground">
                    <ClipboardList />{t("No purchase orders found.")}
                </div>
            ) : (
                <ul className="divide-y rounded-xl border">
                    {orders.data.map((order) => {
                        const draft = order.status === "draft";
                        return <li key={order.id} className="flex flex-wrap items-center justify-between gap-4 p-4">
                            <div className="min-w-0 space-y-1 wrap-anywhere">
                                <div className="flex flex-wrap items-center gap-2">
                                    <strong><bdi>{order.po_no}</bdi></strong>
                                    <span className="rounded-md bg-muted px-2 py-1 text-xs">{archived ? t("Archived") : states[order.status]}</span>
                                </div>
                                <p className="text-sm"><bdi>{order.supplier ?? t("No supplier")}</bdi> · <bdi>{order.currency_code}</bdi></p>
                                <p className="text-xs text-muted-foreground"><bdi dir="ltr">{order.ordered_at.replace("T", " ")} UTC</bdi></p>
                            </div>
                            <div className="flex min-w-0 flex-wrap items-center gap-2">
                                {confirm?.id === order.id ? <>
                                    <span className="text-sm">{actions[confirm.action]} · <bdi>{order.po_no}</bdi></span>
                                    <Button size="sm" disabled={busy} onClick={() => change(order.id, confirm.action)}>{t("Confirm")}</Button>
                                    <Button size="sm" variant="ghost" disabled={busy} onClick={close}>{t("Cancel")}</Button>
                                </> : archived ? abilities.restore && ask(order.id, "restore") : <>
                                    {abilities.lines && <Button size="sm" variant="outline" disabled={busy}
                                        onClick={() => router.get(`${base}/${order.id}/items`)}>{t("Order items")}</Button>}
                                    {draft && abilities.update && <Button size="sm" disabled={busy} variant="outline"
                                        onClick={() => { close(); setEditor(order); window.scrollTo({ top: 0 }); }}>{t("Edit")}</Button>}
                                    {draft && abilities.approve && (order.has_lines ? ask(order.id, "approve")
                                        : <Button size="sm" disabled aria-describedby="approval-help">{t("Approve")}</Button>)}
                                    {(draft || order.status === "approved") && abilities.cancel && ask(order.id, "cancel")}
                                    {draft && abilities.archive && ask(order.id, "archive")}
                                </>}
                            </div>
                        </li>;
                    })}
                </ul>
            )}
            {abilities.approve && !archived && orders.data.some((row) => row.status === "draft" && !row.has_lines) &&
                <p id="approval-help" className="text-sm text-muted-foreground">{t("Approval requires order lines with positive quantities.")}</p>}
            {orders.last_page > 1 && <nav aria-label={t("Pagination")} className="flex items-center gap-3">
                <Button variant="outline" disabled={busy || !orders.prev_page_url} onClick={() => orders.prev_page_url && router.get(orders.prev_page_url, {}, options)}>{t("Previous")}</Button>
                <bdi dir="ltr">{orders.current_page} / {orders.last_page}</bdi>
                <Button variant="outline" disabled={busy || !orders.next_page_url} onClick={() => orders.next_page_url && router.get(orders.next_page_url, {}, options)}>{t("Next")}</Button>
            </nav>}
        </div>
    );
}
