import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Share = { branch_id: number; share_percent: string; amount: string };
type Expense = { id: number; expense_no: string; title: string; expense_date: string; status: string; archived: boolean; currency_code: string; amount: string; allocated: boolean; hidden: number; shares: Share[]; eligible: number[]; can_edit: boolean };
type Filters = { q: string; branch: number; state: string; sort: "expense_date" | "expense_no"; dir: "asc" | "desc" };

const statusLabels: Record<string, string> = { recorded: "Recorded", approved: "Approved", partly_paid: "Partly paid", paid: "Paid", rejected: "Rejected", void: "Void" };
const stateLabels: Record<string, string> = { all: "All", allocated: "Allocated", unallocated: "Unallocated" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

/** Percentages add as whole units of 0.00001, so 33.33333 three times is not mistaken for 100. */
const units = (value: string) => {
    const match = /^(\d{1,3})(?:\.(\d{1,5}))?$/.exec(value.trim());
    return match ? Number(match[1] || 0) * 100000 + Number((match[2] ?? "").padEnd(5, "0")) : NaN;
};

export default function ExpenseAllocations({ clinic, expenses, branches, filters }: { clinic: { id: number; name: string }; expenses: Paginated<Expense>; branches: { id: number; name: string }[]; filters: Filters }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Expense | null>(null);
    const [values, setValues] = useState<Record<number, string>>({});
    const [loading, setLoading] = useState(false);
    const form = useForm<{ shares: { branch_id: number; share_percent: string }[] }>({ shares: [] });
    const base = `/clinic/${clinic.id}/expense-allocations`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    const branchName = (id: number) => branches.find((row) => row.id === id)?.name ?? `#${id}`;
    const open = (expense: Expense | null) => {
        setEditing(expense);
        setValues(Object.fromEntries((expense?.shares ?? []).map((share) => [share.branch_id, share.share_percent])));
        form.clearErrors();
    };
    const filled = (editing?.eligible ?? []).filter((id) => (values[id] ?? "").trim() !== "");
    const total = filled.reduce((sum, id) => sum + units(values[id]), 0);
    const invalidShare = filled.some((id) => !(units(values[id]) > 0));
    const canSave = !form.processing && !invalidShare && total === 10000000;
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        if (!editing || !canSave) return;
        form.transform(() => ({ shares: filled.map((id) => ({ branch_id: id, share_percent: values[id].trim() })) }));
        form.put(`${base}/${editing.id}`, { preserveScroll: true, onSuccess: () => open(null) });
    };
    const clear = (expense: Expense) => {
        form.clearErrors();
        form.delete(`${base}/${expense.id}`, { preserveScroll: true, onSuccess: () => open(null) });
    };
    const errors = Object.values(form.errors as Record<string, string>);
    const sortable = (field: Filters["sort"], label: string) => (
        <th className="p-2 text-start" aria-sort={filters.sort === field ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
            <button type="button" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button>
        </th>
    );
    const amount = (value: string, currency: string) => <bdi dir="ltr" className="whitespace-nowrap">{value} {currency}</bdi>;

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Expense allocations")} />
            <Heading title={t("Expense allocations")} description={clinic.name} />
            <p role="note" className="text-sm text-muted-foreground">{t("Split a recorded expense between branches. Shares must total 100 and are fixed once the expense is approved.")}</p>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by number or title")} placeholder={t("Search by number or title")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} value={filters.branch} aria-label={t("Branch")} onChange={(event) => visit({ branch: Number(event.target.value) })}>
                    <option value={0}>{t("All branches")}</option>
                    {branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
                </select>
                <select className={selectClass} value={filters.state} aria-label={t("Allocation")} onChange={(event) => visit({ state: event.target.value })}>
                    {Object.entries(stateLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            {expenses.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No expenses found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {sortable("expense_no", "Expense number")}
                                {sortable("expense_date", "Expense date")}
                                <th className="p-2 text-start">{t("Amount")}</th>
                                <th className="p-2 text-start">{t("Allocation")}</th>
                                <th className="p-2 text-start">{t("Actions")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {expenses.data.map((expense) => (
                                <tr key={expense.id} className="border-t align-top">
                                    <td className="p-2">
                                        <bdi dir="ltr" className="whitespace-nowrap">{expense.expense_no}</bdi>
                                        <div className="text-muted-foreground"><bdi>{expense.title}</bdi></div>
                                    </td>
                                    <td className="p-2">
                                        <bdi dir="ltr" className="whitespace-nowrap">{expense.expense_date}</bdi>
                                        <div className="text-muted-foreground">{t(statusLabels[expense.status])}</div>
                                        {expense.archived && <div>{t("Archived")}</div>}
                                    </td>
                                    <td className="p-2">{amount(expense.amount, expense.currency_code)}</td>
                                    <td className="p-2">
                                        {!expense.allocated && <span className="text-muted-foreground">{t("Unallocated")}</span>}
                                        {expense.shares.map((share) => (
                                            <div key={share.branch_id}>
                                                <bdi>{branchName(share.branch_id)}</bdi>: <bdi dir="ltr">{share.share_percent}%</bdi>
                                                <div className="text-muted-foreground">{amount(share.amount, expense.currency_code)}</div>
                                            </div>
                                        ))}
                                        {expense.hidden > 0 && <div className="text-muted-foreground">{t("Other branches are hidden.")}</div>}
                                    </td>
                                    <td className="p-2">
                                        {expense.can_edit && (
                                            <div className="flex flex-wrap gap-2">
                                                <Button size="sm" variant="outline" onClick={() => open(expense)}>{t(expense.allocated ? "Edit" : "Allocate")}</Button>
                                                {expense.allocated && <Button size="sm" variant="ghost" disabled={form.processing} onClick={() => clear(expense)}>{t("Clear")}</Button>}
                                            </div>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {!editing && errors.map((error) => <InputError key={error} message={error} />)}
            {(expenses.prev_page_url || expenses.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!expenses.prev_page_url} onClick={() => expenses.prev_page_url && router.get(expenses.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{expenses.current_page} / {expenses.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!expenses.next_page_url} onClick={() => expenses.next_page_url && router.get(expenses.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {editing && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t("Allocate expense")}: <bdi dir="ltr">{editing.expense_no}</bdi> <bdi>{editing.title}</bdi></h2>
                    {editing.eligible.length === 0 ? (
                        <p role="status" className="text-sm text-muted-foreground">{t("No branch qualifies for this expense.")}</p>
                    ) : (
                        <div className="grid gap-3 sm:grid-cols-2">
                            {editing.eligible.map((id) => (
                                <label key={id} className="block space-y-1 text-sm">
                                    <bdi>{branchName(id)}</bdi> (%)
                                    <Input name={`share-${id}`} dir="ltr" inputMode="decimal" pattern="\d{1,3}(\.\d{1,5})?" value={values[id] ?? ""} onChange={(event) => setValues({ ...values, [id]: event.target.value })} />
                                </label>
                            ))}
                        </div>
                    )}
                    <p className="text-sm">{t("Total")}: <bdi dir="ltr">{Number.isNaN(total) ? "—" : `${total / 100000}%`}</bdi></p>
                    {filled.length > 0 && !canSave && !form.processing && (
                        <InputError role="status" message={invalidShare ? t("Each share must be greater than zero.") : t("The shares must total exactly 100.")} />
                    )}
                    {errors.map((error) => <InputError role="alert" key={error} message={error} />)}
                    <div className="flex gap-2">
                        <Button disabled={!canSave}>{t("Save")}</Button>
                        <Button type="button" variant="outline" onClick={() => open(null)}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
        </div>
    );
}
