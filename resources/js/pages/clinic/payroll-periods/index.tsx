import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Status = "open" | "processing" | "closed";
type Period = { id: number; legal_entity_id: number; legal_entity: { legal_name: string }; start_date: string; end_date: string; payment_due_on: string; status: Status; deleted_at: string | null };
type Entity = { id: number; legal_name: string };
type Filters = { q: string; status: string; sort: "start_date" | "end_date" | "payment_due_on" | "status"; dir: "asc" | "desc" };

const statusLabels: Record<string, string> = { all: "All", open: "Open period", processing: "Processing", closed: "Closed", archived: "Archived" };
const columns: [Filters["sort"] | null, string][] = [[null, "Legal entity"], ["start_date", "Start date"], ["end_date", "End date"], ["payment_due_on", "Payment due on"], ["status", "Status"]];
const dateFields = [["start_date", "Start date"], ["end_date", "End date"], ["payment_due_on", "Payment due on"]] as const;

export default function PayrollPeriods({ clinic, periods, legalEntities, filters, abilities }: { clinic: { id: number; name: string }; periods: Paginated<Period>; legalEntities: Entity[]; filters: Filters; abilities: { view: boolean; create: boolean; update: boolean } }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Period | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const blank = { legal_entity_id: legalEntities[0]?.id ?? 0, start_date: "", end_date: "", payment_due_on: "" };
    const form = useForm(blank);
    const base = `/clinic/${clinic.id}/payroll-periods`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    const openEditor = (period?: Period) => {
        setEditing(period ?? null);
        form.setData(period ? { legal_entity_id: period.legal_entity_id, start_date: period.start_date, end_date: period.end_date, payment_due_on: period.payment_due_on } : blank);
        form.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); setEditing(null); } };
        if (editing) {
            form.put(`${base}/${editing.id}`, options);
        } else {
            form.post(base, options);
        }
    };
    const action = (period: Period, name: string, method: "post" | "delete" = "post") => {
        router.visit(`${base}/${period.id}${name ? `/${name}` : ""}`, {
            method,
            preserveScroll: true,
            onStart: () => { setActionError(""); setLoading(true); },
            onFinish: () => setLoading(false),
            onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
        });
    };
    const close = (period: Period) => {
        if (window.confirm(t("Close this payroll period? A closed period cannot be reopened."))) {
            action(period, "close");
        }
    };

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Payroll periods")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Payroll periods")} description={clinic.name} />
                {abilities.create && <Button onClick={() => openEditor()}>{t("Add payroll period")}</Button>}
            </div>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by legal entity")} placeholder={t("Search by legal entity")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className="h-9 rounded-md border bg-background px-3 text-sm" value={filters.status} aria-label={t("Status")} onChange={(event) => visit({ status: event.target.value })}>
                    {Object.entries(statusLabels).map(([state, label]) => <option key={state} value={state}>{t(label)}</option>)}
                </select>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {periods.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No payroll periods found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {columns.map(([field, label]) => (
                                    <th key={label} className="p-3 text-start" aria-sort={field && filters.sort === field ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
                                        {field ? <button type="button" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button> : t(label)}
                                    </th>
                                ))}
                                {abilities.update && <th className="p-3 text-start">{t("Actions")}</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {periods.data.map((period) => (
                                <tr key={period.id} className="border-t">
                                    <td className="p-3"><bdi>{period.legal_entity?.legal_name}</bdi></td>
                                    {dateFields.map(([field]) => <td key={field} className="p-3"><bdi dir="ltr" className="whitespace-nowrap">{period[field]}</bdi></td>)}
                                    <td className="p-3">{t(statusLabels[period.status])}</td>
                                    {abilities.update && (
                                        <td className="flex flex-wrap gap-2 p-3">
                                            {period.deleted_at && <Button size="sm" variant="outline" onClick={() => action(period, "restore")}>{t("Restore")}</Button>}
                                            {!period.deleted_at && period.status === "open" && (
                                                <>
                                                    <Button size="sm" variant="outline" onClick={() => openEditor(period)}>{t("Edit")}</Button>
                                                    <Button size="sm" variant="ghost" onClick={() => action(period, "start-processing")}>{t("Start processing")}</Button>
                                                    <Button size="sm" variant="ghost" onClick={() => action(period, "", "delete")}>{t("Archive")}</Button>
                                                </>
                                            )}
                                            {!period.deleted_at && period.status === "processing" && (
                                                <>
                                                    <Button size="sm" variant="outline" onClick={() => action(period, "return-to-open")}>{t("Return to open")}</Button>
                                                    <Button size="sm" onClick={() => close(period)}>{t("Close period")}</Button>
                                                </>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(periods.prev_page_url || periods.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!periods.prev_page_url} onClick={() => periods.prev_page_url && router.get(periods.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{periods.current_page} / {periods.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!periods.next_page_url} onClick={() => periods.next_page_url && router.get(periods.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {(abilities.create || (editing && abilities.update)) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{t(editing ? "Edit payroll period" : "Add payroll period")}</h2>
                    {legalEntities.length === 0 && <p role="note">{t("No registered legal entity is available.")}</p>}
                    <label className="block space-y-1 text-sm">
                        {t("Legal entity")}
                        <select className="h-9 w-full rounded-md border bg-background px-3" value={form.data.legal_entity_id} onChange={(event) => form.setData("legal_entity_id", Number(event.target.value))}>
                            {legalEntities.map((entity) => <option key={entity.id} value={entity.id}>{entity.legal_name}</option>)}
                        </select>
                        <InputError message={form.errors.legal_entity_id} />
                    </label>
                    <div className="grid gap-3 sm:grid-cols-3">
                        {dateFields.map(([field, label]) => (
                            <label key={field} className="space-y-1 text-sm">
                                {t(label)}
                                <Input type="date" required value={form.data[field]} onChange={(event) => form.setData(field, event.target.value)} />
                                <InputError message={form.errors[field]} />
                            </label>
                        ))}
                    </div>
                    <div className="flex gap-2">
                        <Button disabled={form.processing || legalEntities.length === 0}>{t("Save")}</Button>
                        <Button type="button" variant="outline" onClick={() => { openEditor(); }}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
        </div>
    );
}
