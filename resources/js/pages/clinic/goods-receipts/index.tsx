import { Head, router } from "@inertiajs/react";
import { ArrowDown, ArrowUp, ClipboardCheck, Info, Plus, Search } from "lucide-react";
import { useState } from "react";
import Heading from "@/components/heading";
import StockActions, { type MovementAccess } from "@/components/stock-actions";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Status = "draft" | "posted" | "reversed";
type Receipt = {
    id: number;
    receipt_no: string;
    po_no: string;
    supplier: string | null;
    status: Status;
    received_at: string | null;
    received_by: number | null;
};
type Filters = {
    q: string;
    status: Status | "all";
    sort: "id" | "receipt_no" | "po_no" | "status" | "received_at";
    dir: "asc" | "desc";
};
type Props = {
    movement?: MovementAccess;
    clinic: { id: number; name: string };
    branch: { id: number; name: string };
    orders: { id: number; po_no: string }[];
    receipts: Paginated<Receipt>;
    filters: Filters;
    abilities: Record<"view" | "create" | "update" | "post" | "reverse", boolean>;
    viewItems?: boolean;
};
const selectClass = "block h-9 w-full min-w-0 max-w-full rounded-md border bg-background px-2 text-sm";
const badge = {
    draft: "bg-muted text-muted-foreground",
    posted: "bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200",
    reversed: "bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200",
};

export default function GoodsReceipts({ movement, clinic, branch, orders, receipts, filters, abilities, viewItems = false }: Props) {
    const { t, direction } = useTrans();
    const base = `/clinics/${clinic.id}/branches/${branch.id}/goods-receipts`;
    const [editor, setEditor] = useState<Receipt | "new" | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const editing = editor && editor !== "new" ? editor : null;
    const statuses = { draft: t("Draft"), posted: t("Posted"), reversed: t("Reversed") };
    const close = () => { setEditor(null); setErrors({}); };
    const options = {
        preserveScroll: true,
        onStart: () => { setBusy(true); setErrors({}); },
        onError: (messages: Record<string, string>) => { setErrors(messages); window.scrollTo({ top: 0 }); },
        onFinish: () => setBusy(false),
        onSuccess: close,
    };
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, options);
    const save = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const receipt_no = String(form.get("receipt_no"));
        if (editing) router.put(`${base}/${editing.id}`, { receipt_no }, options);
        else router.post(base, { receipt_no, purchase_order_id: String(form.get("purchase_order_id")) }, options);
    };
    return (
        <div dir={direction} aria-busy={busy} className="module-index">
            <Head title={t("Goods receipts")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Goods receipts")} description={`${clinic.name} · ${branch.name}`} />
                {abilities.create && !editor && orders.length > 0 &&
                    <Button disabled={busy} onClick={() => setEditor("new")}><Plus />{t("New goods receipt")}</Button>}
            </div>
            {abilities.create && !orders.length && <p className="text-sm">{t("No eligible purchase orders in this branch.")}</p>}
            {(abilities.post || abilities.reverse) && <p id="stock-help" className="flex items-start gap-2 text-sm text-muted-foreground">
                <Info className="mt-0.5 size-4 shrink-0" />{t("Post to receive stock. A reversal removes the received quantities.")}
            </p>}
            {busy && <p role="status">{t("Loading…")}</p>}
            {Object.keys(errors).length > 0 && <ul role="alert" className="text-sm text-destructive">
                {Object.entries(errors).map(([field, message]) => <li key={field}>{message}</li>)}
            </ul>}
            {editor && (
                <form key={editing?.id ?? "new"} onSubmit={save} className="space-y-4 rounded-xl border p-4">
                    <h3 className="font-semibold">{editing ? t("Edit draft") : t("New goods receipt")}</h3>
                    <fieldset disabled={busy} className="grid min-w-0 gap-4 text-sm sm:grid-cols-2">
                        <label className="min-w-0">{t("Purchase order")}
                            {editing ? <strong className="block wrap-anywhere"><bdi>{editing.po_no}</bdi></strong> :
                                <select className={selectClass} name="purchase_order_id" required defaultValue="" aria-invalid={!!errors.purchase_order_id}>
                                    <option value="">{t("Choose a purchase order")}</option>
                                    {orders.map((order) => <option key={order.id} value={order.id}>{order.po_no}</option>)}
                                </select>}
                        </label>
                        <label className="min-w-0">{t("Receipt number")}
                            <Input name="receipt_no" dir="ltr" maxLength={40} required defaultValue={editing?.receipt_no}
                                aria-invalid={!!errors.receipt_no} />
                        </label>
                    </fieldset>
                    {!editing && <p className="text-sm text-muted-foreground">{t("Saving a draft prevents order cancellation. Drafts cannot be deleted and do not change stock.")}</p>}
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" disabled={busy}>{t("Save draft")}</Button>
                        <Button type="button" variant="outline" disabled={busy} onClick={close}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            <form className="flex flex-wrap items-end gap-3 text-sm" onSubmit={(event) => {
                event.preventDefault();
                visit({ q: String(new FormData(event.currentTarget).get("q") || "") });
            }}>
                <label className="grow">{t("Receipt, order or supplier")}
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
                        <option value="id">{t("Receipt ID")}</option>
                        <option value="receipt_no">{t("Receipt number")}</option>
                        <option value="po_no">{t("Order number")}</option>
                        <option value="status">{t("Status")}</option>
                        <option value="received_at">{t("Received at")}</option>
                    </select>
                </label>
                <Button type="button" variant="outline" disabled={busy} aria-label={filters.dir === "asc" ? t("Descending") : t("Ascending")}
                    onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? <ArrowUp /> : <ArrowDown />}
                </Button>
            </form>
            {!receipts.data.length ? <div className="flex flex-col items-center gap-3 rounded-xl border border-dashed p-8 text-center">
                <ClipboardCheck className="size-7 text-muted-foreground" />
                <p>{t("No goods receipts found.")}</p>
            </div> : <ul className="divide-y rounded-xl border">
                {receipts.data.map((row) => <li key={row.id} className="flex flex-wrap items-center justify-between gap-4 p-4">
                    <div className="min-w-0 space-y-1 text-sm wrap-anywhere">
                        <div className="flex flex-wrap items-center gap-2">
                            <strong className="min-w-0"><bdi>{row.receipt_no}</bdi></strong>
                            <span className={`rounded-full px-2 py-1 text-xs font-medium ${badge[row.status]}`}>{statuses[row.status]}</span>
                        </div>
                        <p>{t("Purchase order")} <bdi>{row.po_no}</bdi> · <bdi>{row.supplier ?? t("No supplier")}</bdi></p>
                        {row.received_at && <p>{t("Received at")} <bdi dir="ltr">{row.received_at}</bdi> · {t("Received by")} <bdi>#{row.received_by}</bdi></p>}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {viewItems && <Button variant="outline" size="sm" disabled={busy}
                            onClick={() => router.get(`/clinics/${clinic.id}/branches/${branch.id}/goods-receipts/${row.id}/items`)}>{t("Receipt items")}</Button>}
                        {row.status === "draft" && abilities.update && <Button variant="outline" size="sm" disabled={busy}
                            onClick={() => { setErrors({}); setEditor(row); window.scrollTo({ top: 0 }); }}>{t("Edit")}</Button>}
                        {row.status === "draft" && abilities.post && <StockActions busy={busy} action="post" enabled={!!movement?.post}
                            submit={() => router.patch(base + "/" + row.id + "/post", {}, options)} />}
                        {row.status === "posted" && abilities.reverse && <StockActions busy={busy} action="reverse" enabled={!!movement?.reverse}
                            submit={(reason) => router.patch(base + "/" + row.id + "/reverse", { reason }, options)} />}
                    </div>
                </li>)}
            </ul>}
            {receipts.last_page > 1 && <nav aria-label={t("Pagination")} className="flex flex-wrap items-center gap-3">
                <Button variant="outline" disabled={busy || !receipts.prev_page_url} onClick={() => receipts.prev_page_url && router.get(receipts.prev_page_url, {}, options)}>{t("Previous")}</Button>
                <bdi dir="ltr">{receipts.current_page} / {receipts.last_page}</bdi>
                <Button variant="outline" disabled={busy || !receipts.next_page_url} onClick={() => receipts.next_page_url && router.get(receipts.next_page_url, {}, options)}>{t("Next")}</Button>
            </nav>}
        </div>
    );
}
