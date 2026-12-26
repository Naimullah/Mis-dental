import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Expense = { id: number; branch_id: number | null; category_id: number; title: string; expected_amount: string; currency_code: string; frequency: string; starts_on: string; next_due_on: string; is_active: boolean; archived: boolean; can_update: boolean };
type Branch = { id: number; name: string; currency_code: string };
type Category = { id: number; name: string; is_active: boolean };
type Filters = { q: string; branch: string; category: number; frequency: string; state: string; sort: "title" | "next_due_on"; dir: "asc" | "desc" };
type Access = { view: number[]; create: number[]; update: number[]; viewClinic: boolean; createClinic: boolean; updateClinic: boolean };

const frequencyLabels: Record<string, string> = { weekly: "Weekly", monthly: "Monthly", quarterly: "Quarterly", yearly: "Yearly" };
const stateLabels: Record<string, string> = { all: "All", active: "Active", paused: "Paused", archived: "Archived" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";
const money = (value: string) => value.replace(/(\.\d\d)00$/, "$1");

export default function RecurringExpenses({ clinic, expenses, branches, categories, currencies, defaultCurrency, filters, access }: { clinic: { id: number; name: string }; expenses: Paginated<Expense>; branches: Branch[]; categories: Category[]; currencies: string[]; defaultCurrency: string | null; filters: Filters; access: Access }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Expense | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const canCreate = access.createClinic || access.create.length > 0;
    const blank = () => {
        const branch = access.createClinic ? undefined : branches.find((row) => access.create.includes(row.id));
        return { branch_id: branch?.id ?? (null as number | null), category_id: 0, title: "", expected_amount: "", currency_code: branch?.currency_code ?? defaultCurrency ?? "", frequency: "monthly", starts_on: "", next_due_on: "", is_active: true };
    };
    const form = useForm(blank());
    const base = `/clinic/${clinic.id}/recurring-expenses`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    const openEditor = (expense?: Expense) => {
        setEditing(expense ?? null);
        setActionError("");
        form.setData(expense ? { branch_id: expense.branch_id, category_id: expense.category_id, title: expense.title, expected_amount: money(expense.expected_amount), currency_code: expense.currency_code, frequency: expense.frequency, starts_on: expense.starts_on, next_due_on: expense.next_due_on, is_active: expense.is_active } : blank());
        form.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setActionError("");
        const options = { preserveScroll: true, onSuccess: () => openEditor(), onError: (errors: Record<string, string>) => setActionError(errors.expense ?? "") };
        if (editing) form.put(`${base}/${editing.id}`, options);
        else form.post(base, options);
    };
    const act = (expense: Expense, method: "delete" | "post") => {
        router.visit(method === "delete" ? `${base}/${expense.id}` : `${base}/${expense.id}/restore`, {
            method,
            preserveScroll: true,
            onStart: () => { setActionError(""); setLoading(true); },
            onFinish: () => setLoading(false),
            onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
        });
    };

    const branchName = (id: number | null) => (id === null ? t("Whole clinic") : (branches.find((row) => row.id === id)?.name ?? `#${id}`));
    const categoryName = (id: number) => categories.find((row) => row.id === id)?.name ?? `#${id}`;
    // A template may keep a category or currency that was deactivated later.
    const categoryOptions = categories.filter((row) => row.is_active || row.id === editing?.category_id);
    const currencyOptions = editing && !currencies.includes(editing.currency_code) ? [editing.currency_code, ...currencies] : currencies;
    const formBranches = branches.filter((row) => (editing ? access.update : access.create).includes(row.id));
    const wholeClinicOption = editing ? access.updateClinic : access.createClinic;
    const viewBranches = branches.filter((row) => access.view.includes(row.id));
    const canAct = expenses.data.some((expense) => expense.can_update);
    const sortable = (field: Filters["sort"], label: string) => (
        <th className="p-2 text-start" aria-sort={filters.sort === field ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
            <button type="button" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button>
        </th>
    );

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Recurring expenses")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Recurring expenses")} description={clinic.name} />
                {canCreate && <Button onClick={() => openEditor()}>{t("Add recurring expense")}</Button>}
            </div>
            <p role="note" className="text-sm text-muted-foreground">{t("A template only. It does not record or pay an expense.")}</p>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by title")} placeholder={t("Search by title")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} value={filters.branch} aria-label={t("Branch")} onChange={(event) => visit({ branch: event.target.value })}>
                    <option value="all">{t("All branches")}</option>
                    {access.viewClinic && <option value="clinic">{t("Whole clinic")}</option>}
                    {viewBranches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
                </select>
                <select className={selectClass} value={filters.category} aria-label={t("Category")} onChange={(event) => visit({ category: Number(event.target.value) })}>
                    <option value={0}>{t("All categories")}</option>
                    {categories.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
                </select>
                <select className={selectClass} value={filters.frequency} aria-label={t("Frequency")} onChange={(event) => visit({ frequency: event.target.value })}>
                    <option value="all">{t("All frequencies")}</option>
                    {Object.entries(frequencyLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
                <select className={selectClass} value={filters.state} aria-label={t("Status")} onChange={(event) => visit({ state: event.target.value })}>
                    {Object.entries(stateLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {expenses.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No recurring expenses found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {sortable("title", "Title")}
                                <th className="p-2 text-start">{t("Branch")}</th>
                                <th className="p-2 text-start">{t("Expected amount")}</th>
                                {sortable("next_due_on", "Next due date")}
                                <th className="p-2 text-start">{t("Status")}</th>
                                {canAct && <th className="p-2 text-start">{t("Actions")}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {expenses.data.map((expense) => (
                                <tr key={expense.id} className="border-t">
                                    <td className="p-2">
                                        <bdi>{expense.title}</bdi>
                                        <div className="text-muted-foreground"><bdi>{categoryName(expense.category_id)}</bdi></div>
                                    </td>
                                    <td className="p-2"><bdi>{branchName(expense.branch_id)}</bdi></td>
                                    <td className="p-2">
                                        <bdi dir="ltr" className="whitespace-nowrap">{money(expense.expected_amount)} {expense.currency_code}</bdi>
                                        <div className="text-muted-foreground">{t(frequencyLabels[expense.frequency])}</div>
                                    </td>
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{expense.next_due_on}</bdi></td>
                                    <td className="p-2">{t(stateLabels[expense.archived ? "archived" : expense.is_active ? "active" : "paused"])}</td>
                                    {canAct && (
                                        <td className="p-2">
                                            {expense.can_update && (
                                                <div className="flex flex-wrap gap-2">
                                                    {expense.archived ? (
                                                        <Button size="sm" variant="outline" disabled={loading} onClick={() => act(expense, "post")}>{t("Restore")}</Button>
                                                    ) : (
                                                        <>
                                                            <Button size="sm" variant="outline" onClick={() => openEditor(expense)}>{t("Edit")}</Button>
                                                            <Button size="sm" variant="ghost" disabled={loading} onClick={() => act(expense, "delete")}>{t("Archive")}</Button>
                                                        </>
                                                    )}
                                                </div>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(expenses.prev_page_url || expenses.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!expenses.prev_page_url} onClick={() => expenses.prev_page_url && router.get(expenses.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{expenses.current_page} / {expenses.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!expenses.next_page_url} onClick={() => expenses.next_page_url && router.get(expenses.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {(editing || canCreate) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t(editing ? "Edit recurring expense" : "Add recurring expense")}</h2>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="block space-y-1 text-sm">
                            {t("Title")}
                            <Input name="title" dir="auto" required maxLength={180} value={form.data.title} onChange={(event) => form.setData("title", event.target.value)} />
                            <InputError message={form.errors.title} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Category")}
                            <select name="category_id" className={`w-full ${selectClass}`} required value={form.data.category_id || ""} onChange={(event) => form.setData("category_id", Number(event.target.value))}>
                                <option value="">{t("Select a category")}</option>
                                {categoryOptions.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
                            </select>
                            <InputError message={form.errors.category_id} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Branch")}
                            <select name="branch_id" className={`w-full ${selectClass}`} value={form.data.branch_id ?? ""} onChange={(event) => {
                                const branch = formBranches.find((row) => row.id === Number(event.target.value));
                                form.setData({ ...form.data, branch_id: branch?.id ?? null, currency_code: editing ? form.data.currency_code : (branch?.currency_code ?? defaultCurrency ?? "") });
                            }}>
                                {wholeClinicOption && <option value="">{t("Whole clinic")}</option>}
                                {formBranches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
                            </select>
                            <InputError message={form.errors.branch_id} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Frequency")}
                            <select name="frequency" className={`w-full ${selectClass}`} value={form.data.frequency} onChange={(event) => form.setData("frequency", event.target.value)}>
                                {Object.entries(frequencyLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                            </select>
                            <InputError message={form.errors.frequency} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Expected amount")}
                            <Input name="expected_amount" dir="ltr" inputMode="decimal" required value={form.data.expected_amount} onChange={(event) => form.setData("expected_amount", event.target.value)} />
                            <InputError message={form.errors.expected_amount} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Currency")}
                            <select name="currency_code" dir="ltr" className={`w-full ${selectClass}`} required value={form.data.currency_code} onChange={(event) => form.setData("currency_code", event.target.value)}>
                                {currencyOptions.map((code) => <option key={code} value={code}>{code}</option>)}
                            </select>
                            <InputError message={form.errors.currency_code} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Start date")}
                            <Input name="starts_on" type="date" dir="ltr" required value={form.data.starts_on} onChange={(event) => form.setData({ ...form.data, starts_on: event.target.value, next_due_on: form.data.next_due_on || event.target.value })} />
                            <InputError message={form.errors.starts_on} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Next due date")}
                            <Input name="next_due_on" type="date" dir="ltr" required min={form.data.starts_on || undefined} value={form.data.next_due_on} onChange={(event) => form.setData("next_due_on", event.target.value)} />
                            <InputError message={form.errors.next_due_on} />
                        </label>
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" name="is_active" checked={form.data.is_active} onChange={(event) => form.setData("is_active", event.target.checked)} />
                        {t("Active")}
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={form.processing}>{t("Save")}</Button>
                        {editing && <Button type="button" variant="outline" onClick={() => openEditor()}>{t("Cancel")}</Button>}
                    </div>
                </form>
            )}
        </div>
    );
}
