import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Item = { id: number; item_type: string; description: string | null; amount: string; commission_entry_id: number | null };
type Payroll = { id: number; status: string; employee_no: string; first_name: string; last_name: string; start_date: string; end_date: string; currency_code: string; gross_snapshot: string; deduction_snapshot: string; net_snapshot: string };
type Commission = { id: number; accrued_on: string; earned_amount: string | number };
type Filters = { q: string; type: string; sort: "id" | "item_type"; dir: "asc" | "desc" };

const typeLabels: Record<string, string> = { allowance: "Allowance", overtime: "Overtime", bonus: "Bonus", commission: "Commission", deduction: "Deduction" };
const statusLabels: Record<string, string> = { draft: "Draft", approved: "Approved", paid: "Paid", reversed: "Reversed" };
const totals = [["gross_snapshot", "Gross pay"], ["deduction_snapshot", "Deduction"], ["net_snapshot", "Net pay"]] as const;
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";
const money = (value: string | number) => String(value).replace(/(\.\d\d)00$/, "$1");

export default function PayrollItems({ clinic, payroll, items, commissions, filters, abilities, editable }: { clinic: { id: number; name: string }; payroll: Payroll; items: Paginated<Item>; commissions: Commission[]; filters: Filters; abilities: Record<"view" | "create" | "update", boolean>; editable: boolean }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Item | null>(null);
    const [removing, setRemoving] = useState<Item | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const form = useForm({ item_type: "allowance", description: "", amount: "", commission_entry_id: 0 });
    const base = `/clinic/${clinic.id}/payrolls/${payroll.id}/items`;
    const commission = form.data.item_type === "commission";
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    const openEditor = (item?: Item) => {
        setEditing(item ?? null);
        setRemoving(null);
        setActionError("");
        form.setData({ item_type: item?.item_type ?? "allowance", description: item?.description ?? "", amount: item && item.item_type !== "commission" ? money(item.amount) : "", commission_entry_id: 0 });
        form.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setActionError("");
        // A commission takes its amount from the entry, which is chosen only when the line is added.
        form.transform((data) => ({
            item_type: data.item_type,
            description: data.description,
            ...(data.item_type === "commission" ? (editing ? {} : { commission_entry_id: data.commission_entry_id }) : { amount: data.amount }),
        }));
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); setEditing(null); }, onError: (errors: Record<string, string>) => setActionError(errors.payroll ?? errors.employee_id ?? "") };
        if (editing) form.put(`${base}/${editing.id}`, options);
        else form.post(base, options);
    };
    const remove = (item: Item) => {
        router.visit(`${base}/${item.id}`, {
            method: "delete",
            preserveScroll: true,
            onStart: () => { setActionError(""); setLoading(true); },
            onFinish: () => setLoading(false),
            onSuccess: () => setRemoving(null),
            onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
        });
    };
    const canEdit = editable && abilities.update;
    // An existing commission line keeps its type; other lines cannot become one.
    const types = Object.entries(typeLabels).filter(([type]) => !editing || (type === "commission") === (editing.item_type === "commission"));

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Payroll lines")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Payroll lines")} description={clinic.name} />
                <Button variant="outline" asChild><Link href={`/clinic/${clinic.id}/payrolls`}>{t("Back to payrolls")}</Link></Button>
            </div>
            <p>
                <bdi>{`${payroll.first_name} ${payroll.last_name}`}</bdi> <bdi dir="ltr">{payroll.employee_no}</bdi> · <bdi dir="ltr" className="whitespace-nowrap">{payroll.start_date}</bdi> <bdi dir="ltr" className="whitespace-nowrap">{payroll.end_date}</bdi> · {t(statusLabels[payroll.status])}
            </p>
            <dl className="flex flex-wrap gap-6 text-sm">
                {totals.map(([field, label]) => (
                    <div key={field}>
                        <dt className="text-muted-foreground">{t(label)}</dt>
                        <dd className="font-semibold"><bdi dir="ltr">{money(payroll[field])} {payroll.currency_code}</bdi></dd>
                    </div>
                ))}
            </dl>
            {!editable && <p role="note" className="text-sm text-muted-foreground">{t("Lines can change only while the payroll is a draft.")}</p>}
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by description")} placeholder={t("Search by description")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} value={filters.type} aria-label={t("Type")} onChange={(event) => visit({ type: event.target.value })}>
                    <option value="all">{t("All")}</option>
                    {Object.entries(typeLabels).map(([type, label]) => <option key={type} value={type}>{t(label)}</option>)}
                </select>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {items.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No payroll lines found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                <th className="p-2 text-start" aria-sort={filters.sort === "item_type" ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
                                    <button type="button" onClick={() => visit({ sort: "item_type", dir: filters.sort === "item_type" && filters.dir === "asc" ? "desc" : "asc" })}>{t("Type")}</button>
                                </th>
                                <th className="p-2 text-start">{t("Description")}</th>
                                <th className="p-2 text-start">{t("Amount")}</th>
                                {canEdit && <th className="p-2 text-start">{t("Actions")}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {items.data.map((item) => (
                                <tr key={item.id} className="border-t">
                                    <td className="p-2">{t(typeLabels[item.item_type])}</td>
                                    <td className="p-2"><bdi>{item.description}</bdi></td>
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{item.item_type === "deduction" ? "−" : "+"}{money(item.amount)} {payroll.currency_code}</bdi></td>
                                    {canEdit && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-2">
                                                {removing?.id === item.id ? (
                                                    <>
                                                        <Button size="sm" variant="destructive" disabled={loading} onClick={() => remove(item)}>{t("Confirm removal")}</Button>
                                                        <Button size="sm" variant="outline" onClick={() => setRemoving(null)}>{t("Cancel")}</Button>
                                                    </>
                                                ) : (
                                                    <>
                                                        <Button size="sm" variant="outline" onClick={() => openEditor(item)}>{t("Edit")}</Button>
                                                        <Button size="sm" variant="ghost" onClick={() => setRemoving(item)}>{t("Remove")}</Button>
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(items.prev_page_url || items.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!items.prev_page_url} onClick={() => items.prev_page_url && router.get(items.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{items.current_page} / {items.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!items.next_page_url} onClick={() => items.next_page_url && router.get(items.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {editable && ((abilities.create && !editing) || (editing && abilities.update)) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t(editing ? "Edit line" : "Add line")}</h2>
                    <label className="block space-y-1 text-sm">
                        {t("Type")}
                        <select name="item_type" className={`w-full ${selectClass}`} value={form.data.item_type} onChange={(event) => form.setData("item_type", event.target.value)}>
                            {types.map(([type, label]) => <option key={type} value={type}>{t(label)}</option>)}
                        </select>
                        <InputError message={form.errors.item_type} />
                    </label>
                    {commission && !editing && (
                        <label className="block space-y-1 text-sm">
                            {t("Commission")}
                            <select name="commission_entry_id" className={`w-full ${selectClass}`} required value={form.data.commission_entry_id || ""} onChange={(event) => form.setData("commission_entry_id", Number(event.target.value))}>
                                <option value="">{t("Select a commission")}</option>
                                {commissions.map((entry) => <option key={entry.id} value={entry.id}>{`#${entry.id} · ${entry.accrued_on} · ${money(Number(entry.earned_amount).toFixed(4))} ${payroll.currency_code}`}</option>)}
                            </select>
                            <InputError message={form.errors.commission_entry_id} />
                        </label>
                    )}
                    {commission && !editing && commissions.length === 0 && <p role="note">{t("No approved commission is available for this employee.")}</p>}
                    {!commission && (
                        <label className="block space-y-1 text-sm">
                            {t("Amount")}
                            <Input name="amount" dir="ltr" inputMode="decimal" required value={form.data.amount} onChange={(event) => form.setData("amount", event.target.value)} />
                            <InputError message={form.errors.amount} />
                        </label>
                    )}
                    <label className="block space-y-1 text-sm">
                        {t(form.data.item_type === "deduction" ? "Reason" : "Description")}
                        <Input name="description" dir="auto" maxLength={500} required={form.data.item_type === "deduction"} value={form.data.description} onChange={(event) => form.setData("description", event.target.value)} />
                        <InputError message={form.errors.description} />
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={form.processing || (commission && !editing && commissions.length === 0)}>{t("Save")}</Button>
                        {editing && <Button type="button" variant="outline" onClick={() => openEditor()}>{t("Cancel")}</Button>}
                    </div>
                </form>
            )}
        </div>
    );
}
