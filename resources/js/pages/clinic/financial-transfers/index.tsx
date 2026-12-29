import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Transfer = { id: number; transfer_no: string; from_account_id: number; to_account_id: number; from_name: string; to_name: string; from_amount: string; from_currency_code: string; to_amount: string; to_currency_code: string; exchange_rate_snapshot: string; status: string; transferred_on: string; can_update: boolean; can_post: boolean; can_reverse: boolean };
type Account = { id: number; account_name: string; legal_entity_id: number; currency_code: string; minor_units: number };
type Filters = { q: string; status: string; account: number; from: string; to: string; sort: "transfer_no" | "transferred_at" | "from_amount"; dir: "asc" | "desc" };

const statusLabels: Record<string, string> = { pending: "Pending", posted: "Posted", reversed: "Reversed" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

// Keep both legs in ten-thousandths and round half up to each currency before division.
function roundedAmount(input: string, decimals: number): bigint | null {
    const match = /^(\d{1,15})(?:\.(\d{1,4}))?$/.exec(input.trim());
    if (!match || !Number.isInteger(decimals) || decimals < 0 || decimals > 4) return null;
    const units = BigInt(match[1] + (match[2] ?? "").padEnd(4, "0"));
    const step = 10n ** BigInt(4 - decimals);
    const rounded = ((units + step / 2n) / step) * step;
    return rounded > 0n && rounded < 10n ** 19n ? rounded : null;
}

function ratePreview(sent: bigint | null, received: bigint | null): string | null {
    if (sent === null || received === null) return null;
    const scale = 10n ** 10n;
    const rate = (received * scale + sent / 2n) / sent;
    if (rate === 0n || rate >= scale * scale) return null;
    const fraction = (rate % scale).toString().padStart(10, "0").replace(/0+$/, "");
    return (rate / scale).toString() + (fraction ? "." + fraction : "");
}

export default function FinancialTransfers({ clinic, transfers, accounts, createAccounts, updateAccounts, filters }: { clinic: { id: number; name: string }; transfers: Paginated<Transfer>; accounts: { id: number; account_name: string }[]; createAccounts: Account[]; updateAccounts: Account[]; filters: Filters }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Transfer | null>(null);
    const [asking, setAsking] = useState<{ transfer: Transfer; move: "cancel" | "reverse" } | null>(null);
    const [reason, setReason] = useState("");
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const blank = () => ({ from_account_id: 0, to_account_id: 0, from_amount: "", to_amount: "", transferred_on: "", idempotency_key: crypto.randomUUID() as string });
    const form = useForm(blank);
    const base = `/clinic/${clinic.id}/financial-transfers`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    const openEditor = (transfer?: Transfer) => {
        setEditing(transfer ?? null);
        setAsking(null);
        setActionError("");
        form.setData(transfer ? { from_account_id: transfer.from_account_id, to_account_id: transfer.to_account_id, from_amount: transfer.from_amount, to_amount: transfer.to_amount, transferred_on: transfer.transferred_on, idempotency_key: "" } : blank());
        form.clearErrors();
    };

    const options = editing ? updateAccounts : createAccounts;
    const source = options.find((row) => row.id === form.data.from_account_id);
    const targets = options.filter((row) => row.id !== source?.id && (!source || row.legal_entity_id === source.legal_entity_id));
    const target = targets.find((row) => row.id === form.data.to_account_id);
    const twoCurrencies = !!source && !!target && source.currency_code !== target.currency_code;
    const rate = twoCurrencies
        ? ratePreview(roundedAmount(form.data.from_amount, source.minor_units), roundedAmount(form.data.to_amount, target.minor_units))
        : null;

    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setActionError("");
        const callbacks = { preserveScroll: true, onSuccess: () => openEditor(), onError: (errors: Record<string, string>) => setActionError(errors.transfer ?? errors.idempotency_key ?? "") };
        form.transform((data) => ({
            from_account_id: data.from_account_id, to_account_id: data.to_account_id, from_amount: data.from_amount, transferred_on: data.transferred_on,
            // One currency: the amount received is the amount sent, so it is not sent separately.
            ...(twoCurrencies ? { to_amount: data.to_amount } : {}),
            ...(editing ? {} : { idempotency_key: data.idempotency_key }),
        }));
        if (editing) form.put(`${base}/${editing.id}`, callbacks);
        else form.post(base, callbacks);
    };
    const act = (transfer: Transfer, move: "post" | "cancel" | "reverse", data: Record<string, string> = {}) => {
        router.post(`${base}/${transfer.id}/${move}`, data, {
            preserveScroll: true,
            onStart: () => { setActionError(""); setLoading(true); },
            onFinish: () => setLoading(false),
            onSuccess: () => { setAsking(null); setReason(""); },
            onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
        });
    };
    const askReason = (transfer: Transfer, move: "cancel" | "reverse") => { openEditor(); setAsking({ transfer, move }); setReason(""); };
    const money = (amount: string, currency: string) => <bdi dir="ltr" className="whitespace-nowrap">{amount.replace(/(\.\d{2}\d*?)0+$/, "$1")} {currency}</bdi>;
    const sortable = (field: Filters["sort"], label: string) => (
        <th className="p-2 text-start" aria-sort={filters.sort === field ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
            <button type="button" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button>
        </th>
    );
    const accountSelect = (name: "from_account_id" | "to_account_id", label: string, rows: Account[]) => (
        <label className="block space-y-1 text-sm">
            {t(label)}
            <select name={name} className={`w-full ${selectClass}`} required value={rows.some((row) => row.id === form.data[name]) ? form.data[name] : ""} onChange={(event) => form.setData(name, Number(event.target.value))}>
                <option value="">{t("Select an account")}</option>
                {rows.map((row) => <option key={row.id} value={row.id}>{row.account_name} ({row.currency_code})</option>)}
            </select>
            <InputError message={form.errors[name]} />
        </label>
    );

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Financial transfers")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Financial transfers")} description={clinic.name} />
                {createAccounts.length > 1 && <Button onClick={() => openEditor()}>{t("Add transfer")}</Button>}
            </div>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="ltr" defaultValue={filters.q} aria-label={t("Search by number")} placeholder={t("Search by number")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} value={filters.account} aria-label={t("Account")} onChange={(event) => visit({ account: Number(event.target.value) })}>
                    <option value={0}>{t("All accounts")}</option>
                    {accounts.map((row) => <option key={row.id} value={row.id}>{row.account_name}</option>)}
                </select>
                <select className={selectClass} value={filters.status} aria-label={t("Status")} onChange={(event) => visit({ status: event.target.value })}>
                    <option value="all">{t("All")}</option>
                    {Object.entries(statusLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
                <Input name="from" type="date" dir="ltr" className="w-auto" defaultValue={filters.from} aria-label={t("From date")} onChange={(event) => visit({ from: event.target.value })} />
                <Input name="to" type="date" dir="ltr" className="w-auto" defaultValue={filters.to} aria-label={t("To date")} onChange={(event) => visit({ to: event.target.value })} />
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {transfers.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No transfers found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {sortable("transfer_no", "Number")}
                                {sortable("transferred_at", "Date")}
                                <th className="p-2 text-start">{t("From account")}</th>
                                <th className="p-2 text-start">{t("To account")}</th>
                                {sortable("from_amount", "Amount sent")}
                                <th className="p-2 text-start">{t("Amount received")}</th>
                                <th className="p-2 text-start">{t("Status")}</th>
                                <th className="p-2 text-start">{t("Actions")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {transfers.data.map((transfer) => (
                                <tr key={transfer.id} className="border-t align-top">
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{transfer.transfer_no}</bdi></td>
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{transfer.transferred_on}</bdi></td>
                                    <td className="p-2"><bdi>{transfer.from_name}</bdi></td>
                                    <td className="p-2"><bdi>{transfer.to_name}</bdi></td>
                                    <td className="p-2">{money(transfer.from_amount, transfer.from_currency_code)}</td>
                                    <td className="p-2">
                                        {money(transfer.to_amount, transfer.to_currency_code)}
                                        {transfer.from_currency_code !== transfer.to_currency_code && (
                                            <div className="text-muted-foreground">{t("Rate")}: <bdi dir="ltr">{transfer.exchange_rate_snapshot.replace(/\.?0+$/, "")}</bdi></div>
                                        )}
                                    </td>
                                    <td className="p-2">{t(statusLabels[transfer.status])}</td>
                                    <td className="p-2">
                                        <div className="flex flex-wrap gap-2">
                                            {transfer.status === "pending" && transfer.can_update && <Button size="sm" variant="outline" onClick={() => openEditor(transfer)}>{t("Edit")}</Button>}
                                            {transfer.status === "pending" && transfer.can_post && <Button size="sm" disabled={loading} onClick={() => act(transfer, "post")}>{t("Post")}</Button>}
                                            {transfer.status === "pending" && transfer.can_reverse && <Button size="sm" variant="ghost" onClick={() => askReason(transfer, "cancel")}>{t("Cancel transfer")}</Button>}
                                            {transfer.status === "posted" && transfer.can_reverse && <Button size="sm" variant="outline" onClick={() => askReason(transfer, "reverse")}>{t("Reverse")}</Button>}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(transfers.prev_page_url || transfers.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!transfers.prev_page_url} onClick={() => transfers.prev_page_url && router.get(transfers.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{transfers.current_page} / {transfers.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!transfers.next_page_url} onClick={() => transfers.next_page_url && router.get(transfers.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {asking && (
                <form className="space-y-3 rounded-lg border p-4" onSubmit={(event) => { event.preventDefault(); act(asking.transfer, asking.move, { reason }); }}>
                    <h2 className="font-semibold">{t(asking.move === "cancel" ? "Cancel transfer" : "Reverse")} <bdi dir="ltr">{asking.transfer.transfer_no}</bdi></h2>
                    <label className="block space-y-1 text-sm">
                        {t("Reason")}
                        <Input name="reason" dir="auto" required maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} />
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={loading}>{t(asking.move === "cancel" ? "Cancel transfer" : "Reverse")}</Button>
                        <Button type="button" variant="outline" onClick={() => setAsking(null)}>{t("Close")}</Button>
                    </div>
                </form>
            )}
            {!asking && (editing || createAccounts.length > 1) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{editing ? <>{t("Edit transfer")} <bdi dir="ltr">{editing.transfer_no}</bdi></> : t("Add transfer")}</h2>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {accountSelect("from_account_id", "From account", options)}
                        {accountSelect("to_account_id", "To account", targets)}
                        <label className="block space-y-1 text-sm">
                            {t("Amount sent")} {source && <bdi dir="ltr">{source.currency_code}</bdi>}
                            <Input name="from_amount" inputMode="decimal" dir="ltr" required value={form.data.from_amount} onChange={(event) => form.setData("from_amount", event.target.value)} />
                            <InputError message={form.errors.from_amount} />
                        </label>
                        {twoCurrencies && (
                            <label className="block space-y-1 text-sm">
                                {t("Amount received")} <bdi dir="ltr">{target.currency_code}</bdi>
                                <Input name="to_amount" inputMode="decimal" dir="ltr" required value={form.data.to_amount} onChange={(event) => form.setData("to_amount", event.target.value)} />
                                <InputError message={form.errors.to_amount} />
                                {rate !== null && <span className="block text-muted-foreground">{t("Rate")}: <bdi dir="ltr">{rate}</bdi></span>}
                            </label>
                        )}
                        <label className="block space-y-1 text-sm">
                            {t("Date")}
                            <Input name="transferred_on" type="date" dir="ltr" required value={form.data.transferred_on} onChange={(event) => form.setData("transferred_on", event.target.value)} />
                            <InputError message={form.errors.transferred_on} />
                        </label>
                    </div>
                    <div className="flex gap-2">
                        <Button disabled={form.processing}>{t("Save")}</Button>
                        {editing && <Button type="button" variant="outline" onClick={() => openEditor()}>{t("Cancel")}</Button>}
                    </div>
                </form>
            )}
        </div>
    );
}
