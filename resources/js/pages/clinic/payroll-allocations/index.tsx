import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Share = { branch_id: number; share_percent: string; gross: string; net: string };
type Payroll = { id: number; status: string; currency_code: string; employee_no: string; name: string; start_date: string; end_date: string; gross: string; net: string; allocated: boolean; hidden: number; shares: Share[]; eligible: number[]; can_edit: boolean };
type Filters = { q: string; period: number; branch: number; state: string; sort: "start_date" | "employee_no"; dir: "asc" | "desc" };
type Period = { id: number; start_date: string; end_date: string };

const statusLabels: Record<string, string> = { draft: "Draft", approved: "Approved", paid: "Paid", reversed: "Reversed" };
const stateLabels: Record<string, string> = { all: "All", allocated: "Allocated", unallocated: "Unallocated" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

/** Percentages add as whole units of 0.00001, so 33.33333 three times is not mistaken for 100. */
const units = (value: string) => {
    const match = /^(\d{0,3})(?:\.(\d{0,5}))?$/.exec(value.trim());
    return match ? Number(match[1] || 0) * 100000 + Number((match[2] ?? "").padEnd(5, "0")) : NaN;
};

export default function PayrollAllocations({ clinic, payrolls, branches, periods, filters }: { clinic: { id: number; name: string }; payrolls: Paginated<Payroll>; branches: { id: number; name: string }[]; periods: Period[]; filters: Filters }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Payroll | null>(null);
    const [values, setValues] = useState<Record<number, string>>({});
    const [loading, setLoading] = useState(false);
    const form = useForm<{ shares: { branch_id: number; share_percent: string }[] }>({ shares: [] });
    const base = `/clinic/${clinic.id}/payroll-allocations`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    const branchName = (id: number) => branches.find((row) => row.id === id)?.name ?? `#${id}`;
    const open = (payroll: Payroll | null) => {
        setEditing(payroll);
        setValues(Object.fromEntries((payroll?.shares ?? []).map((share) => [share.branch_id, share.share_percent])));
        form.clearErrors();
    };
    const filled = (editing?.eligible ?? []).filter((id) => (values[id] ?? "").trim() !== "");
    const total = filled.reduce((sum, id) => sum + units(values[id]), 0);
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        if (!editing) return;
        form.transform(() => ({ shares: filled.map((id) => ({ branch_id: id, share_percent: values[id].trim() })) }));
        form.put(`${base}/${editing.id}`, { preserveScroll: true, onSuccess: () => open(null) });
    };
    const clear = (payroll: Payroll) => {
        form.clearErrors();
        form.delete(`${base}/${payroll.id}`, { preserveScroll: true, onSuccess: () => open(null) });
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
            <Head title={t("Payroll allocations")} />
            <Heading title={t("Payroll allocations")} description={clinic.name} />
            <p role="note" className="text-sm text-muted-foreground">{t("Split a draft payroll between branches. Shares must total 100 and are fixed once the payroll is approved.")}</p>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by employee")} placeholder={t("Search by employee")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} value={filters.period} aria-label={t("Period")} onChange={(event) => visit({ period: Number(event.target.value) })}>
                    <option value={0}>{t("All periods")}</option>
                    {periods.map((period) => <option key={period.id} value={period.id}>{period.start_date} – {period.end_date}</option>)}
                </select>
                <select className={selectClass} value={filters.branch} aria-label={t("Branch")} onChange={(event) => visit({ branch: Number(event.target.value) })}>
                    <option value={0}>{t("All branches")}</option>
                    {branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
                </select>
                <select className={selectClass} value={filters.state} aria-label={t("Allocation")} onChange={(event) => visit({ state: event.target.value })}>
                    {Object.entries(stateLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            {payrolls.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No payrolls found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {sortable("employee_no", "Employee")}
                                {sortable("start_date", "Period")}
                                <th className="p-2 text-start">{t("Gross")}</th>
                                <th className="p-2 text-start">{t("Allocation")}</th>
                                <th className="p-2 text-start">{t("Actions")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {payrolls.data.map((payroll) => (
                                <tr key={payroll.id} className="border-t align-top">
                                    <td className="p-2">
                                        <bdi>{payroll.name}</bdi>
                                        <div className="text-muted-foreground"><bdi dir="ltr">{payroll.employee_no}</bdi></div>
                                    </td>
                                    <td className="p-2">
                                        <bdi dir="ltr" className="whitespace-nowrap">{payroll.start_date}</bdi>
                                        <div className="text-muted-foreground">{t(statusLabels[payroll.status])}</div>
                                    </td>
                                    <td className="p-2">
                                        {amount(payroll.gross, payroll.currency_code)}
                                        <div className="text-muted-foreground">{t("Net")}: {amount(payroll.net, payroll.currency_code)}</div>
                                    </td>
                                    <td className="p-2">
                                        {!payroll.allocated && <span className="text-muted-foreground">{t("Unallocated")}</span>}
                                        {payroll.shares.map((share) => (
                                            <div key={share.branch_id}>
                                                <bdi>{branchName(share.branch_id)}</bdi>: <bdi dir="ltr">{share.share_percent}%</bdi>
                                                <div className="text-muted-foreground">{amount(share.gross, payroll.currency_code)} · {t("Net")} {amount(share.net, payroll.currency_code)}</div>
                                            </div>
                                        ))}
                                        {payroll.hidden > 0 && <div className="text-muted-foreground">{t("Other branches are hidden.")}</div>}
                                    </td>
                                    <td className="p-2">
                                        {payroll.can_edit && (
                                            <div className="flex flex-wrap gap-2">
                                                <Button size="sm" variant="outline" onClick={() => open(payroll)}>{t(payroll.allocated ? "Edit" : "Allocate")}</Button>
                                                {payroll.allocated && <Button size="sm" variant="ghost" disabled={form.processing} onClick={() => clear(payroll)}>{t("Clear")}</Button>}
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
            {(payrolls.prev_page_url || payrolls.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!payrolls.prev_page_url} onClick={() => payrolls.prev_page_url && router.get(payrolls.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{payrolls.current_page} / {payrolls.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!payrolls.next_page_url} onClick={() => payrolls.next_page_url && router.get(payrolls.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {editing && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t("Allocate payroll")}: <bdi>{editing.name}</bdi> <bdi dir="ltr">{editing.start_date}</bdi></h2>
                    {editing.eligible.length === 0 ? (
                        <p role="status" className="text-sm text-muted-foreground">{t("No branch qualifies for this payroll.")}</p>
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
                    {errors.map((error) => <InputError key={error} message={error} />)}
                    <div className="flex gap-2">
                        <Button disabled={form.processing || total !== 10000000}>{t("Save")}</Button>
                        <Button type="button" variant="outline" onClick={() => open(null)}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
        </div>
    );
}
