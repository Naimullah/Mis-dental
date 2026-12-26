import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Status = "draft" | "approved" | "paid" | "reversed";
type Payroll = { id: number; status: Status; currency_code: string; employee_no: string; first_name: string; last_name: string; start_date: string; end_date: string; gross_snapshot?: string; deduction_snapshot?: string; net_snapshot?: string };
type Period = { id: number; start_date: string; end_date: string; status: string; legal_name: string };
type Employee = { id: number; employee_no: string; first_name: string; last_name: string };
type Filters = { q: string; status: string; period: number; sort: "start_date" | "employee_no" | "status"; dir: "asc" | "desc" };
type Abilities = Record<"view" | "view_sensitive" | "create" | "update" | "approve" | "pay" | "reverse", boolean>;
type Move = { payroll: Payroll; name: "pay" | "void" | "reverse" };

const statusLabels: Record<string, string> = { all: "All", draft: "Draft", approved: "Approved", paid: "Paid", reversed: "Reversed" };
const amounts = [["gross_snapshot", "Gross pay"], ["deduction_snapshot", "Deduction"], ["net_snapshot", "Net pay"]] as const;
const moveLabels = { pay: "Mark paid", void: "Void", reverse: "Reverse" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

export default function Payrolls({ clinic, payrolls, periods, employees, filters, abilities }: { clinic: { id: number; name: string }; payrolls: Paginated<Payroll>; periods: Period[]; employees: Employee[]; filters: Filters; abilities: Abilities }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Payroll | null>(null);
    const [move, setMove] = useState<Move | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const processing = periods.filter((period) => period.status === "processing");
    const form = useForm({ period_id: processing[0]?.id ?? 0, employee_id: 0, deduction_snapshot: "" });
    const moveForm = useForm({ reason: "", reference: "" });
    const base = `/clinic/${clinic.id}/payrolls`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    const openEditor = (payroll?: Payroll) => {
        setEditing(payroll ?? null);
        setMove(null);
        form.setData({ period_id: processing[0]?.id ?? 0, employee_id: 0, deduction_snapshot: payroll?.deduction_snapshot ?? "" });
        form.clearErrors();
    };
    const openMove = (payroll: Payroll, name: Move["name"]) => {
        setMove({ payroll, name });
        setActionError("");
        moveForm.setData({ reason: "", reference: "" });
        moveForm.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); setEditing(null); }, onError: (errors: Record<string, string>) => setActionError(errors.payroll ?? errors.period_id ?? "") };
        setActionError("");
        if (editing) {
            form.transform((data) => ({ deduction_snapshot: data.deduction_snapshot }));
            form.put(`${base}/${editing.id}`, options);
        } else {
            form.transform((data) => data);
            form.post(base, options);
        }
    };
    const approve = (payroll: Payroll) => {
        router.visit(`${base}/${payroll.id}/approve`, {
            method: "post",
            preserveScroll: true,
            onStart: () => { setActionError(""); setLoading(true); },
            onFinish: () => setLoading(false),
            onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
        });
    };
    const confirmMove = (event: React.FormEvent) => {
        event.preventDefault();
        if (!move) return;
        moveForm.post(`${base}/${move.payroll.id}/${move.name}`, {
            preserveScroll: true,
            onSuccess: () => setMove(null),
            onError: (errors: Record<string, string>) => setActionError(errors.payroll ?? ""),
        });
    };
    const name = (row: { first_name: string; last_name: string }) => `${row.first_name} ${row.last_name}`;
    const canAct = abilities.update || abilities.approve || abilities.pay || abilities.reverse;

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Payrolls")} />
            <div className="flex flex-wrap items-start justify-between gap-2">
                <Heading title={t("Payrolls")} description={clinic.name} />
                {abilities.create && <Button onClick={() => openEditor()}>{t("Add payroll")}</Button>}
            </div>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by employee name or number")} placeholder={t("Search by employee name or number")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} value={filters.period} aria-label={t("Period")} onChange={(event) => visit({ period: Number(event.target.value) })}>
                    <option value={0}>{t("All periods")}</option>
                    {periods.map((period) => <option key={period.id} value={period.id}>{`${period.start_date} – ${period.end_date} · ${period.legal_name}`}</option>)}
                </select>
                <select className={selectClass} value={filters.status} aria-label={t("Status")} onChange={(event) => visit({ status: event.target.value })}>
                    {Object.entries(statusLabels).map(([state, label]) => <option key={state} value={state}>{t(label)}</option>)}
                </select>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {payrolls.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No payrolls found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {([["employee_no", "Employee"], ["start_date", "Period"]] as const).map(([field, label]) => (
                                    <th key={field} className="p-2 text-start" aria-sort={filters.sort === field ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
                                        <button type="button" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button>
                                    </th>
                                ))}
                                {abilities.view_sensitive && amounts.map(([field, label]) => <th key={field} className="p-2 text-start">{t(label)}</th>)}
                                <th className="p-2 text-start" aria-sort={filters.sort === "status" ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
                                    <button type="button" onClick={() => visit({ sort: "status", dir: filters.sort === "status" && filters.dir === "asc" ? "desc" : "asc" })}>{t("Status")}</button>
                                </th>
                                {canAct && <th className="p-2 text-start">{t("Actions")}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {payrolls.data.map((payroll) => (
                                <tr key={payroll.id} className="border-t">
                                    <td className="p-2"><bdi className="block">{name(payroll)}</bdi><bdi dir="ltr" className="whitespace-nowrap text-muted-foreground">{payroll.employee_no}</bdi></td>
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{payroll.start_date}</bdi> <bdi dir="ltr" className="whitespace-nowrap">{payroll.end_date}</bdi></td>
                                    {abilities.view_sensitive && amounts.map(([field]) => <td key={field} className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{payroll[field]?.replace(/(\.\d\d)00$/, "$1")} {payroll.currency_code}</bdi></td>)}
                                    <td className="p-2">{t(statusLabels[payroll.status])}</td>
                                    {canAct && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-2">
                                                {payroll.status === "draft" && abilities.update && <Button size="sm" variant="outline" onClick={() => openEditor(payroll)}>{t("Edit")}</Button>}
                                                {payroll.status === "draft" && abilities.approve && <Button size="sm" onClick={() => approve(payroll)}>{t("Approve")}</Button>}
                                                {payroll.status === "draft" && abilities.reverse && <Button size="sm" variant="ghost" onClick={() => openMove(payroll, "void")}>{t("Void")}</Button>}
                                                {payroll.status === "approved" && abilities.pay && <Button size="sm" onClick={() => openMove(payroll, "pay")}>{t("Mark paid")}</Button>}
                                                {(payroll.status === "approved" || payroll.status === "paid") && abilities.reverse && <Button size="sm" variant="ghost" onClick={() => openMove(payroll, "reverse")}>{t("Reverse")}</Button>}
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(payrolls.prev_page_url || payrolls.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!payrolls.prev_page_url} onClick={() => payrolls.prev_page_url && router.get(payrolls.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{payrolls.current_page} / {payrolls.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!payrolls.next_page_url} onClick={() => payrolls.next_page_url && router.get(payrolls.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {move && (
                <form onSubmit={confirmMove} aria-label={t(moveLabels[move.name])} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t(moveLabels[move.name])}: <bdi>{name(move.payroll)}</bdi></h2>
                    {move.name === "pay" && <p role="note">{t("Marking paid records the reference only. No money is moved.")}</p>}
                    {move.name !== "pay" && (
                        <label className="block space-y-1 text-sm">
                            {t("Reason")}
                            <Input name="reason" dir="auto" required maxLength={500} value={moveForm.data.reason} onChange={(event) => moveForm.setData("reason", event.target.value)} />
                            <InputError message={moveForm.errors.reason} />
                        </label>
                    )}
                    {(move.name === "pay" || (move.name === "reverse" && move.payroll.status === "paid")) && (
                        <label className="block space-y-1 text-sm">
                            {t("Payment reference")}
                            <Input name="reference" dir="auto" required maxLength={100} value={moveForm.data.reference} onChange={(event) => moveForm.setData("reference", event.target.value)} />
                            <InputError message={moveForm.errors.reference} />
                        </label>
                    )}
                    <div className="flex gap-2">
                        <Button disabled={moveForm.processing}>{t("Confirm")}</Button>
                        <Button type="button" variant="outline" onClick={() => setMove(null)}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            {!move && ((abilities.create && !editing) || (editing && abilities.update)) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t(editing ? "Edit payroll" : "Add payroll")}{editing && <>: <bdi>{name(editing)}</bdi></>}</h2>
                    <p role="note" className="text-sm text-muted-foreground">{t("Gross pay comes from the approved salary structure. Salaries are not prorated.")}</p>
                    {!editing && processing.length === 0 && <p role="note">{t("No payroll period is being processed.")}</p>}
                    {!editing && (
                        <div className="grid gap-2 sm:grid-cols-2">
                            <label className="block space-y-1 text-sm">
                                {t("Period")}
                                <select className={`w-full ${selectClass}`} required value={form.data.period_id || ""} onChange={(event) => form.setData("period_id", Number(event.target.value))}>
                                    <option value="">{t("Select a period")}</option>
                                    {processing.map((period) => <option key={period.id} value={period.id}>{`${period.start_date} – ${period.end_date} · ${period.legal_name}`}</option>)}
                                </select>
                                <InputError message={form.errors.period_id} />
                            </label>
                            <label className="block space-y-1 text-sm">
                                {t("Employee")}
                                <select className={`w-full ${selectClass}`} required value={form.data.employee_id || ""} onChange={(event) => form.setData("employee_id", Number(event.target.value))}>
                                    <option value="">{t("Select an employee")}</option>
                                    {employees.map((employee) => <option key={employee.id} value={employee.id}>{`${employee.employee_no} · ${name(employee)}`}</option>)}
                                </select>
                                <InputError message={form.errors.employee_id} />
                            </label>
                        </div>
                    )}
                    <label className="block space-y-1 text-sm">
                        {t("Deduction")}
                        <Input name="deduction_snapshot" dir="ltr" inputMode="decimal" placeholder="0" value={form.data.deduction_snapshot} onChange={(event) => form.setData("deduction_snapshot", event.target.value)} />
                        <InputError message={form.errors.deduction_snapshot} />
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={form.processing || (!editing && processing.length === 0)}>{t("Save")}</Button>
                        {editing && <Button type="button" variant="outline" onClick={() => openEditor()}>{t("Cancel")}</Button>}
                    </div>
                </form>
            )}
        </div>
    );
}
