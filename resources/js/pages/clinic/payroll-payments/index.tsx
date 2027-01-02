import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Payment = { id: number; payment_no: string; financial_account_id: number; currency_code: string; status: string; paid_on: string; employee_no: string; first_name: string; last_name: string; start_date: string; end_date: string; legal_entity_id: number; amount?: string };
type Payable = { id: number; currency_code: string; net: string; remaining?: string; employee_no: string; first_name: string; last_name: string; start_date: string; end_date: string; legal_entity_id: number };
type Account = { id: number; account_name: string; currency_code: string; legal_entity_id: number; is_active: boolean | number };
type Period = { id: number; start_date: string; end_date: string };
type Filters = { q: string; status: string; period: number; account: number; sort: "payment_no" | "paid_at"; dir: "asc" | "desc" };
type Abilities = Record<"view" | "view_sensitive" | "create" | "update" | "post" | "reverse", boolean>;
type Move = { payment: Payment; name: "cancel" | "post" | "reverse" };

const statusLabels: Record<string, string> = { pending: "Pending", posted: "Posted", reversed: "Reversed" };
const moveLabels = { cancel: "Cancel payment", post: "Post", reverse: "Reverse" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

/** A fresh key for each new payment form; randomUUID needs a secure page, so fall back for plain http. */
const newKey = () => (typeof crypto.randomUUID === "function" ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`);
const money = (value: string | undefined) => value?.replace(/(\.\d\d)00$/, "$1");

export default function PayrollPayments({ clinic, payments, payable, accounts, periods, filters, abilities }: { clinic: { id: number; name: string }; payments: Paginated<Payment>; payable: Payable[]; accounts: Account[]; periods: Period[]; filters: Filters; abilities: Abilities }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Payment | null>(null);
    const [move, setMove] = useState<Move | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const blank = () => ({ payroll_id: 0, financial_account_id: 0, paid_on: "", installment_amount: "", idempotency_key: newKey() });
    const form = useForm(blank);
    const moveForm = useForm({ reason: "", reference: "" });
    const base = `/clinic/${clinic.id}/payroll-payments`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    const firstError = (errors: Record<string, string>) => setActionError(errors.payment ?? errors.idempotency_key ?? "");

    const openEditor = (payment?: Payment) => {
        setEditing(payment ?? null);
        setMove(null);
        setActionError("");
        form.setData(payment ? { installment_amount: "", payroll_id: 0, financial_account_id: payment.financial_account_id, paid_on: payment.paid_on, idempotency_key: "" } : blank());
        form.clearErrors();
    };
    const openMove = (payment: Payment, name: Move["name"]) => {
        setMove({ payment, name });
        setActionError("");
        moveForm.setData({ reason: "", reference: "" });
        moveForm.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setActionError("");
        const options = { preserveScroll: true, onSuccess: () => openEditor(), onError: firstError };
        form.transform((data) => (editing ? { financial_account_id: data.financial_account_id, paid_on: data.paid_on } : data));
        if (editing) form.put(`${base}/${editing.id}`, options);
        else form.post(base, options);
    };
    const confirmMove = (event: React.FormEvent) => {
        event.preventDefault();
        if (!move) return;
        setActionError("");
        moveForm.post(`${base}/${move.payment.id}/${move.name}`, { preserveScroll: true, onSuccess: () => setMove(null), onError: firstError });
    };

    const accountName = (id: number) => accounts.find((row) => row.id === id)?.account_name ?? `#${id}`;
    const name = (row: { first_name: string; last_name: string }) => `${row.first_name} ${row.last_name}`;
    const chosen = editing ?? payable.find((row) => row.id === form.data.payroll_id);
    const accountOptions = chosen ? accounts.filter((row) => Boolean(row.is_active) && row.currency_code === chosen.currency_code && row.legal_entity_id === chosen.legal_entity_id) : [];
    const sortable = (field: Filters["sort"], label: string) => (
        <th className="p-2 text-start" aria-sort={filters.sort === field ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
            <button type="button" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button>
        </th>
    );

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Salary payments")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Salary payments")} description={clinic.name} />
                {abilities.create && <Button onClick={() => openEditor()}>{t("Add salary payment")}</Button>}
            </div>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by payment number or employee")} placeholder={t("Search by payment number or employee")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} value={filters.period} aria-label={t("Period")} onChange={(event) => visit({ period: Number(event.target.value) })}>
                    <option value={0}>{t("All periods")}</option>
                    {periods.map((period) => <option key={period.id} value={period.id}>{period.start_date} – {period.end_date}</option>)}
                </select>
                <select className={selectClass} value={filters.account} aria-label={t("Account")} onChange={(event) => visit({ account: Number(event.target.value) })}>
                    <option value={0}>{t("All accounts")}</option>
                    {accounts.map((account) => <option key={account.id} value={account.id}>{account.account_name}</option>)}
                </select>
                <select className={selectClass} value={filters.status} aria-label={t("Status")} onChange={(event) => visit({ status: event.target.value })}>
                    <option value="all">{t("All")}</option>
                    {Object.entries(statusLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {payments.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No salary payments found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {sortable("payment_no", "Number")}
                                {sortable("paid_at", "Payment date")}
                                <th className="p-2 text-start">{t("Employee")}</th>
                                <th className="p-2 text-start">{t("Account")}</th>
                                {abilities.view_sensitive && <th className="p-2 text-start">{t("Amount")}</th>}
                                <th className="p-2 text-start">{t("Status")}</th>
                                <th className="p-2 text-start">{t("Actions")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {payments.data.map((payment) => (
                                <tr key={payment.id} className="border-t align-top">
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{payment.payment_no}</bdi></td>
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{payment.paid_on}</bdi></td>
                                    <td className="p-2">
                                        <bdi>{name(payment)}</bdi> <bdi dir="ltr" className="whitespace-nowrap text-muted-foreground">{payment.employee_no}</bdi>
                                        <div className="text-muted-foreground"><bdi dir="ltr">{payment.start_date} – {payment.end_date}</bdi></div>
                                    </td>
                                    <td className="p-2"><bdi>{accountName(payment.financial_account_id)}</bdi></td>
                                    {abilities.view_sensitive && <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{money(payment.amount)} {payment.currency_code}</bdi></td>}
                                    <td className="p-2">{t(statusLabels[payment.status])}</td>
                                    <td className="p-2">
                                        <div className="flex flex-wrap gap-2">
                                            {payment.status === "pending" && abilities.update && <Button size="sm" variant="outline" onClick={() => openEditor(payment)}>{t("Edit")}</Button>}
                                            {payment.status === "pending" && abilities.post && <Button size="sm" onClick={() => openMove(payment, "post")}>{t("Post")}</Button>}
                                            {payment.status === "pending" && abilities.reverse && <Button size="sm" variant="ghost" onClick={() => openMove(payment, "cancel")}>{t("Cancel payment")}</Button>}
                                            {payment.status === "posted" && abilities.reverse && <Button size="sm" variant="ghost" onClick={() => openMove(payment, "reverse")}>{t("Reverse")}</Button>}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(payments.prev_page_url || payments.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!payments.prev_page_url} onClick={() => payments.prev_page_url && router.get(payments.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{payments.current_page} / {payments.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!payments.next_page_url} onClick={() => payments.next_page_url && router.get(payments.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {move && (
                <form onSubmit={confirmMove} aria-label={t(moveLabels[move.name])} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t(moveLabels[move.name])}: <bdi dir="ltr">{move.payment.payment_no}</bdi> <bdi>{name(move.payment)}</bdi></h2>
                    {move.name === "post" && <p role="note">{t("Posting reduces the account balance. The final installment settles payroll. Journal reconciliation is separate.")}</p>}
                    {move.name !== "post" && (
                        <label className="block space-y-1 text-sm">
                            {t("Reason")}
                            <Input name="reason" dir="auto" required maxLength={500} value={moveForm.data.reason} onChange={(event) => moveForm.setData("reason", event.target.value)} />
                            <InputError message={moveForm.errors.reason} />
                        </label>
                    )}
                    {move.name === "reverse" && (
                        <label className="block space-y-1 text-sm">
                            {t("Payment reference")}
                            <Input name="reference" dir="auto" required maxLength={100} value={moveForm.data.reference} onChange={(event) => moveForm.setData("reference", event.target.value)} />
                            <InputError message={moveForm.errors.reference} />
                        </label>
                    )}
                    <div className="flex gap-2">
                        <Button disabled={moveForm.processing}>{t("Confirm")}</Button>
                        <Button type="button" variant="outline" onClick={() => setMove(null)}>{t("Close")}</Button>
                    </div>
                </form>
            )}
            {!move && (editing || abilities.create) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{editing ? <>{t("Edit salary payment")} <bdi dir="ltr">{editing.payment_no}</bdi></> : t("Add salary payment")}</h2>
                    <p role="note" className="text-sm text-muted-foreground">{t("Leave the installment blank to pay the remaining balance.")}</p>
                    {!editing && payable.length === 0 && <p role="note">{t("No approved payroll is waiting for payment.")}</p>}
                    <div className="grid gap-3 sm:grid-cols-2">
                        {!editing && (
                            <label className="block space-y-1 text-sm">
                                {t("Payroll")}
                                <select name="payroll_id" className={`w-full ${selectClass}`} required value={form.data.payroll_id || ""} onChange={(event) => form.setData({ ...form.data, payroll_id: Number(event.target.value), installment_amount: "", financial_account_id: 0 })}>
                                    <option value="">{t("Select a payroll")}</option>
                                    {payable.map((row) => <option key={row.id} value={row.id}>{`${row.employee_no} ${name(row)} · ${row.start_date} · ${money(row.remaining ?? row.net)} ${row.currency_code}`}</option>)}
                                </select>
                                <InputError message={form.errors.payroll_id} />
                            </label>
                        )}
                        {!editing && (
                            <label className="block space-y-1 text-sm">
                                {t("Installment amount")}
                                <Input name="installment_amount" type="text" inputMode="decimal" dir="ltr"
                                    value={form.data.installment_amount}
                                    onChange={(event) => form.setData("installment_amount", event.target.value)} />
                                <InputError message={form.errors.installment_amount} />
                            </label>
                        )}
                        <label className="block space-y-1 text-sm">
                            {t("Account")}
                            <select name="financial_account_id" className={`w-full ${selectClass}`} required value={form.data.financial_account_id || ""} onChange={(event) => form.setData("financial_account_id", Number(event.target.value))}>
                                <option value="">{t("Select an account")}</option>
                                {accountOptions.map((account) => <option key={account.id} value={account.id}>{account.account_name}</option>)}
                            </select>
                            <InputError message={form.errors.financial_account_id} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Payment date")}
                            <Input name="paid_on" type="date" dir="ltr" required value={form.data.paid_on} onChange={(event) => form.setData("paid_on", event.target.value)} />
                            <InputError message={form.errors.paid_on} />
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
