import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Entry = { id: number; journal_no: string; accounting_date: string; currency_code: string; branch_id: number | null; description: string | null; status: string; legal_entity: string | null };
type Line = { id: number; account_id: number; financial_account_id: number | null; branch_id: number | null; debit: string; credit: string; description: string | null; account: string | null; financial_account: string | null; branch: string | null };
type Totals = { debit: string; credit: string; difference: string; count: number };
type Option = { id: number; label: string };
type Money = Option & { branch_id: number | null };
type Can = { create: boolean; update: boolean; post: boolean };

const statusLabels: Record<string, string> = { draft: "Draft", posted: "Posted", reversed: "Reversed" };
const selectClass = "h-9 w-full rounded-md border bg-background px-3 text-sm";
// Zero shows as an empty box, so that only one side of a line is filled.
const amount = (value: string) => (Number(value) === 0 ? "" : value.replace(/\.?0+$/, ""));

export default function JournalEntryLines({ clinic, entry, lines, totals, filters, accounts, financialAccounts, branches, can }: { clinic: { id: number; name: string }; entry: Entry; lines: Paginated<Line>; totals: Totals; filters: { q: string }; accounts: Option[]; financialAccounts: Money[]; branches: { id: number; name: string }[]; can: Can }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Line | null>(null);
    const [removing, setRemoving] = useState<Line | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const blank = () => ({ account_id: 0, financial_account_id: null as number | null, branch_id: entry.branch_id, debit: "", credit: "", description: "" });
    const form = useForm(blank());
    const entries = `/clinic/${clinic.id}/journal-entries`;
    const base = `${entries}/${entry.id}/lines`;
    const balanced = totals.count >= 2 && Number(totals.difference) === 0;
    // A financial account of one branch is offered only on a line of that branch.
    const moneyOptions = financialAccounts.filter((row) => row.branch_id === null || row.branch_id === form.data.branch_id);

    const openEditor = (line?: Line) => {
        setEditing(line ?? null);
        setRemoving(null);
        setActionError("");
        form.setData(line ? { account_id: line.account_id, financial_account_id: line.financial_account_id, branch_id: line.branch_id, debit: amount(line.debit), credit: amount(line.credit), description: line.description ?? "" } : blank());
        form.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setActionError("");
        const options = { preserveScroll: true, onSuccess: () => openEditor(), onError: (errors: Record<string, string>) => setActionError(errors.entry ?? "") };
        if (editing) form.put(`${base}/${editing.id}`, options);
        else form.post(base, options);
    };
    const events = {
        preserveScroll: true,
        onStart: () => { setActionError(""); setLoading(true); },
        onFinish: () => setLoading(false),
        onSuccess: () => openEditor(),
        onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
    };

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Journal lines")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={`${t("Journal lines")} ${entry.journal_no}`} description={clinic.name} />
                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" onClick={() => router.get(entries)}>{t("Journal entries")}</Button>
                    {can.post && <Button disabled={!balanced || loading} onClick={() => router.post(`${entries}/${entry.id}/post`, {}, events)}>{t("Post")}</Button>}
                </div>
            </div>
            <p className="text-sm text-muted-foreground">
                <bdi dir="ltr">{entry.accounting_date}</bdi> · <bdi dir="ltr">{entry.currency_code}</bdi> · <bdi>{entry.legal_entity}</bdi> · {t(statusLabels[entry.status])}
                {entry.description && <> · <bdi>{entry.description}</bdi></>}
            </p>
            <dl className="flex flex-wrap gap-6 rounded-lg border p-4 text-sm">
                <div><dt className="text-muted-foreground">{t("Total debit")}</dt><dd dir="ltr">{totals.debit}</dd></div>
                <div><dt className="text-muted-foreground">{t("Total credit")}</dt><dd dir="ltr">{totals.credit}</dd></div>
                <div><dt className="text-muted-foreground">{t("Difference")}</dt><dd dir="ltr">{totals.difference}</dd></div>
            </dl>
            {entry.status === "draft" && !balanced && <p role="note" className="text-sm text-muted-foreground">{t("An entry is posted only with at least two lines and equal debit and credit totals.")}</p>}
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); router.get(base, { q: typeof q === "string" ? q : "" }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by account or description")} placeholder={t("Search by account or description")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {lines.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No journal lines found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {["Account", "Branch", "Debit", "Credit", "Description", "Actions"].map((label) => <th key={label} className="p-2 text-start">{t(label)}</th>)}
                            </tr>
                        </thead>
                        <tbody>
                            {lines.data.map((line) => (
                                <tr key={line.id} className="border-t align-top">
                                    <td className="p-2">
                                        <bdi>{line.account ?? `#${line.account_id}`}</bdi>
                                        {line.financial_account && <div className="text-muted-foreground"><bdi>{line.financial_account}</bdi></div>}
                                    </td>
                                    <td className="p-2"><bdi>{line.branch ?? t("No branch")}</bdi></td>
                                    <td className="p-2" dir="ltr">{amount(line.debit)}</td>
                                    <td className="p-2" dir="ltr">{amount(line.credit)}</td>
                                    <td className="p-2"><bdi>{line.description}</bdi></td>
                                    <td className="p-2">
                                        {can.update && (
                                            <div className="flex flex-wrap gap-2">
                                                <Button size="sm" variant="outline" onClick={() => openEditor(line)}>{t("Edit")}</Button>
                                                <Button size="sm" variant="ghost" onClick={() => { openEditor(); setRemoving(line); }}>{t("Remove")}</Button>
                                            </div>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(lines.prev_page_url || lines.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!lines.prev_page_url} onClick={() => lines.prev_page_url && router.get(lines.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{lines.current_page} / {lines.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!lines.next_page_url} onClick={() => lines.next_page_url && router.get(lines.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {removing && (
                <div role="alertdialog" aria-label={t("Remove line")} className="space-y-3 rounded-lg border p-4">
                    <p className="text-sm">{t("Remove this line from the draft?")} <bdi>{removing.account}</bdi></p>
                    <div className="flex gap-2">
                        <Button variant="destructive" disabled={loading} onClick={() => router.delete(`${base}/${removing.id}`, events)}>{t("Remove line")}</Button>
                        <Button variant="outline" onClick={() => setRemoving(null)}>{t("Cancel")}</Button>
                    </div>
                </div>
            )}
            {!removing && (editing ? can.update : can.create) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{editing ? t("Edit line") : t("Add line")}</h2>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="block space-y-1 text-sm">
                            {t("Account")}
                            <select name="account_id" className={selectClass} required value={form.data.account_id || ""} onChange={(event) => form.setData("account_id", Number(event.target.value))}>
                                <option value="">{t("Select an account")}</option>
                                {accounts.map((row) => <option key={row.id} value={row.id}>{row.label}</option>)}
                            </select>
                            <InputError message={form.errors.account_id} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Branch")}
                            <select name="branch_id" className={selectClass} disabled={entry.branch_id !== null} value={form.data.branch_id ?? ""} onChange={(event) => form.setData({ ...form.data, branch_id: event.target.value === "" ? null : Number(event.target.value), financial_account_id: null })}>
                                {entry.branch_id === null && <option value="">{t("No branch")}</option>}
                                {branches.map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}
                            </select>
                            <InputError message={form.errors.branch_id} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Financial account")}
                            <select name="financial_account_id" className={selectClass} value={form.data.financial_account_id ?? ""} onChange={(event) => form.setData("financial_account_id", event.target.value === "" ? null : Number(event.target.value))}>
                                <option value="">{t("None")}</option>
                                {moneyOptions.map((row) => <option key={row.id} value={row.id}>{row.label}</option>)}
                            </select>
                            <InputError message={form.errors.financial_account_id} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Description")}
                            <Input name="description" dir="auto" maxLength={1000} value={form.data.description} onChange={(event) => form.setData("description", event.target.value)} />
                            <InputError message={form.errors.description} />
                        </label>
                        {(["debit", "credit"] as const).map((side) => (
                            <label key={side} className="block space-y-1 text-sm">
                                {t(side === "debit" ? "Debit" : "Credit")}
                                <Input name={side} dir="ltr" inputMode="decimal" pattern="\d{1,11}(\.\d{1,4})?" value={form.data[side]} onChange={(event) => form.setData({ ...form.data, [side]: event.target.value, [side === "debit" ? "credit" : "debit"]: "" })} />
                                <InputError message={form.errors[side]} />
                            </label>
                        ))}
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
