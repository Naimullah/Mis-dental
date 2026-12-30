import { Head, router } from "@inertiajs/react";
import { ArrowDown, ArrowUp, ClipboardCheck, Info, Plus, Search } from "lucide-react";
import { useState } from "react";
import Heading from "@/components/heading";
import StockActions, { type MovementAccess } from "@/components/stock-actions";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Transaction = {
    id: number;
    transaction_no: string;
    reversed_by?: number | null;
    transaction_type: "adjustment";
    posted_at: string | null;
    posted_by: number | null;
};
type Filters = {
    q: string;
    status: "draft" | "posted" | "all";
    sort: "id" | "transaction_no" | "posted_at";
    dir: "asc" | "desc";
};
type Props = {
    movement?: MovementAccess;
    clinic: { id: number; name: string };
    branch: { id: number; name: string };
    transactions: Paginated<Transaction>;
    filters: Filters;
    abilities: Record<"view" | "create" | "update" | "post" | "reverse", boolean>;
};
const selectClass = "block h-9 w-full min-w-0 max-w-full rounded-md border bg-background px-2 text-sm";

export default function StockTransactions({ movement, clinic, branch, transactions, filters, abilities }: Props) {
    const { t, direction } = useTrans();
    const base = `/clinics/${clinic.id}/branches/${branch.id}/stock-transactions`;
    const [editor, setEditor] = useState<Transaction | "new" | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const editing = editor && editor !== "new" ? editor : null;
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
        const transaction_no = String(form.get("transaction_no"));
        if (editing) router.put(`${base}/${editing.id}`, { transaction_no }, options);
        else router.post(base, { transaction_no }, options);
    };
    return (
        <div dir={direction} aria-busy={busy} className="module-index">
            <Head title={t("Stock transactions")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Stock transactions")} description={`${clinic.name} · ${branch.name}`} />
                {abilities.create && !editor &&
                    <Button disabled={busy} onClick={() => setEditor("new")}><Plus />{t("New adjustment")}</Button>}
            </div>
            <p id="stock-help" className="flex items-start gap-2 text-sm text-muted-foreground">
                <Info className="mt-0.5 size-4 shrink-0" />
                <span>{t("Drafts do not change stock.")} {t("Review the lines before posting.")}</span>
            </p>
            {busy && <p role="status">{t("Loading…")}</p>}
            {Object.keys(errors).length > 0 && <ul role="alert" className="text-sm text-destructive">
                {Object.entries(errors).map(([field, message]) => <li key={field}>{message}</li>)}
            </ul>}
            {editor && (
                <form key={editing?.id ?? "new"} onSubmit={save} className="space-y-4 rounded-xl border p-4">
                    <h3 className="font-semibold">{editing ? t("Edit draft") : t("New adjustment")}</h3>
                    <fieldset disabled={busy} className="min-w-0 max-w-md text-sm">
                        <label>{t("Transaction number")}
                            <Input name="transaction_no" maxLength={40} dir="ltr" required autoComplete="off"
                                defaultValue={editing?.transaction_no} aria-invalid={!!errors.transaction_no} />
                        </label>
                    </fieldset>
                    <p className="text-sm text-muted-foreground">{t("Drafts cannot be deleted. You can correct the transaction number.")}</p>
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
                <label className="min-w-0 grow">{t("Find by transaction number")}
                    <Input name="q" type="search" maxLength={100} disabled={busy} defaultValue={filters.q} />
                </label>
                <Button type="submit" variant="outline" disabled={busy}><Search />{t("Search")}</Button>
                <label>{t("Status")}
                    <select className={selectClass} value={filters.status} disabled={busy}
                        onChange={(e) => visit({ status: e.target.value as Filters["status"] })}>
                        <option value="all">{t("All statuses")}</option>
                        <option value="draft">{t("Draft")}</option>
                        <option value="posted">{t("Posted")}</option>
                    </select>
                </label>
                <label className="min-w-0">{t("Sort by")}
                    <select className={selectClass} value={filters.sort} disabled={busy}
                        onChange={(e) => visit({ sort: e.target.value as Filters["sort"] })}>
                        <option value="id">{t("Transaction ID")}</option>
                        <option value="transaction_no">{t("Transaction number")}</option>
                        <option value="posted_at">{t("Posted at")}</option>
                    </select>
                </label>
                <Button type="button" variant="outline" disabled={busy} aria-label={filters.dir === "asc" ? t("Descending") : t("Ascending")}
                    onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? <ArrowUp /> : <ArrowDown />}
                </Button>
            </form>
            {!transactions.data.length ? <div className="flex flex-col items-center gap-3 rounded-xl border border-dashed p-8 text-center">
                <ClipboardCheck className="size-7 text-muted-foreground" />
                <p>{t("No stock transactions found.")}</p>
            </div> : <ul className="divide-y rounded-xl border">
                {transactions.data.map((row) => <li key={row.id} className="flex flex-wrap items-center justify-between gap-4 p-4">
                    <div className="min-w-0 space-y-1 text-sm wrap-anywhere">
                        <div className="flex flex-wrap items-center gap-2">
                            <strong className="min-w-0"><bdi>{row.transaction_no}</bdi></strong>
                            <span className="rounded-full bg-muted px-2 py-1 text-xs font-medium">
                                {row.posted_at ? t("Posted") : t("Draft")}
                            </span>
                        </div>
                        <p>{t("Stock adjustment")}</p>
                        {row.posted_at && <p>{t("Posted at")} <bdi dir="ltr">{row.posted_at}</bdi> · {t("Posted by")} <bdi>#{row.posted_by}</bdi></p>}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {!row.posted_at && abilities.update && <Button variant="outline" size="sm" disabled={busy}
                            onClick={() => { setErrors({}); setEditor(row); window.scrollTo({ top: 0 }); }}>{t("Edit")}</Button>}
                        {movement?.view && <Button variant="outline" size="sm" disabled={busy}
                            onClick={() => router.get(base + "/" + row.id + "/lines")}>{t("Lines")}</Button>}
                        {row.reversed_by && movement?.view && <Button variant="outline" size="sm" disabled={busy}
                            onClick={() => router.get(base + "/" + row.reversed_by + "/lines")}>{t("Reversal lines")}</Button>}
                        {!row.posted_at && abilities.post && <StockActions busy={busy} action="post" enabled={!!movement?.post}
                            submit={() => router.patch(base + "/" + row.id + "/post", {}, options)} />}
                        {row.posted_at && !row.reversed_by && abilities.reverse && <StockActions busy={busy} action="reverse" enabled={!!movement?.reverse}
                            submit={(reason) => router.patch(base + "/" + row.id + "/reverse", { reason }, options)} />}
                    </div>
                </li>)}
            </ul>}
            {transactions.last_page > 1 && <nav aria-label={t("Pagination")} className="flex flex-wrap items-center gap-3">
                <Button variant="outline" disabled={busy || !transactions.prev_page_url} onClick={() => transactions.prev_page_url && router.get(transactions.prev_page_url, {}, options)}>{t("Previous")}</Button>
                <bdi dir="ltr">{transactions.current_page} / {transactions.last_page}</bdi>
                <Button variant="outline" disabled={busy || !transactions.next_page_url} onClick={() => transactions.next_page_url && router.get(transactions.next_page_url, {}, options)}>{t("Next")}</Button>
            </nav>}
        </div>
    );
}
