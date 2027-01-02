import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Period = { id: number; draft_journals?: number; legal_entity_id: number; legal_entity: { legal_name: string }; starts_on: string; ends_on: string | null; status: "open" | "closing" | "closed"; closed_by: number | null; closed_at: string | null; deleted_at: string | null };
type Entity = { id: number; legal_name: string };
type Filters = { q: string; status: string; sort: "starts_on" | "ends_on" | "status"; dir: "asc" | "desc" };

export default function AccountingPeriods({ clinic, periods, legalEntities, filters, abilities }: { clinic: { id: number; name: string }; periods: Paginated<Period>; legalEntities: Entity[]; filters: Filters; abilities: { view: boolean; create: boolean; update: boolean } }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Period | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const form = useForm({ legal_entity_id: legalEntities[0]?.id ?? 0, starts_on: "", ends_on: "" });
    const base = `/clinic/${clinic.id}/accounting-periods`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    const openEditor = (period?: Period) => {
        setEditing(period ?? null);
        form.setData({ legal_entity_id: period?.legal_entity_id ?? legalEntities[0]?.id ?? 0, starts_on: period?.starts_on ?? "", ends_on: period?.ends_on ?? "" });
        form.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        const data = { ...form.data, ends_on: form.data.ends_on || null };
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); setEditing(null); } };
        editing ? form.put(`${base}/${editing.id}`, options) : form.post(base, options);
    };
    const action = (period: Period, name: string, method: "post" | "delete") => {
        const url = `${base}/${period.id}${name ? `/${name}` : ""}`;
        router.visit(url, { method, preserveScroll: true, onStart: () => setActionError(""), onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? "") });
    };
    return <div dir={direction} aria-busy={loading} className="module-index space-y-5">
        <Head title={t("Accounting periods")} />
        <div className="flex flex-wrap items-start justify-between gap-3"><Heading title={t("Accounting periods")} description={clinic.name} />{abilities.create && <Button onClick={() => openEditor()}>{t("Add accounting period")}</Button>}</div>
        <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
            <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by legal entity")} placeholder={t("Search by legal entity")} />
            <Button type="submit" variant="outline">{t("Search")}</Button>
            <select className="h-9 rounded-md border bg-background px-3 text-sm" value={filters.status} aria-label={t("Status")} onChange={(event) => visit({ status: event.target.value })}>
                {["all", "open", "closing", "closed", "archived"].map((state) => <option key={state} value={state}>{t(state === "all" ? "All" : state[0].toUpperCase() + state.slice(1))}</option>)}
            </select>
        </form>
        {loading && <p role="status">{t("Loading…")}</p>}
        <InputError message={actionError} />
        {periods.data.length === 0 ? <p role="status" className="text-sm text-muted-foreground">{t("No accounting periods found.")}</p> : <div className="overflow-x-auto"><table className="w-full text-sm"><thead><tr>{([ ["legal_name", "Legal entity"], ["starts_on", "Starts on"], ["ends_on", "Ends on"], ["status", "Status"] ] as const).map(([field, label]) => <th key={field} className="p-3 text-start"><button type="button" onClick={() => field !== "legal_name" && visit({ sort: field as Filters["sort"], dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button></th>)}{abilities.update && <th className="p-3 text-start">{t("Actions")}</th>}</tr></thead><tbody>{periods.data.map((period) => <tr key={period.id} className="border-t"><td className="p-3">{period.legal_entity?.legal_name}</td><td className="p-3"><bdi dir="ltr">{period.starts_on}</bdi></td><td className="p-3"><bdi dir="ltr">{period.ends_on ?? "—"}</bdi></td><td className="p-3">{t(period.status[0].toUpperCase() + period.status.slice(1))}</td>{abilities.update && <td className="flex flex-wrap gap-2 p-3">
                {!!period.draft_journals && !period.deleted_at && <p role="status" className="w-full font-medium">
                    {t("Draft journals to review")} · {period.draft_journals}
                    {period.status !== "closed" && <> · {t("Review the draft journals before closing.")}</>}
                </p>}
                {period.deleted_at ? <Button size="sm" variant="outline" onClick={() => action(period, "restore", "post")}>{t("Restore")}</Button> : <>
                    {period.status === "open" && <><Button size="sm" variant="outline" onClick={() => openEditor(period)}>{t("Edit")}</Button><Button size="sm" variant="ghost" onClick={() => action(period, "start-closing", "post")}>{t("Start closing")}</Button><Button size="sm" variant="ghost" onClick={() => action(period, "", "delete")}>{t("Archive")}</Button></>}
                    {period.status === "closing" && <Button size="sm" onClick={() => action(period, "close", "post")}>{t("Close period")}</Button>}
                    {period.status === "closed" && <Button size="sm" variant="outline" onClick={() => action(period, "reopen", "post")}>{t("Reopen")}</Button>}
                </>}</td>}</tr>)}</tbody></table></div>}
        {(periods.prev_page_url || periods.next_page_url) && <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2"><Button size="sm" variant="outline" disabled={!periods.prev_page_url} onClick={() => periods.prev_page_url && router.get(periods.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button><span className="self-center text-sm">{periods.current_page} / {periods.last_page}</span><Button size="sm" variant="outline" disabled={!periods.next_page_url} onClick={() => periods.next_page_url && router.get(periods.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button></nav>}
        {(abilities.create || (editing && abilities.update)) && <form onSubmit={save} className="space-y-3 rounded-lg border p-4"><h2 className="font-semibold">{t(editing ? "Edit accounting period" : "Add accounting period")}</h2>{legalEntities.length === 0 && <p role="note">{t("No legal entities found.")}</p>}<label className="block space-y-1 text-sm">{t("Legal entity")}<select className="h-9 w-full rounded-md border bg-background px-3" value={form.data.legal_entity_id} onChange={(event) => form.setData("legal_entity_id", Number(event.target.value))}>{legalEntities.map((entity) => <option key={entity.id} value={entity.id}>{entity.legal_name}</option>)}</select><InputError message={form.errors.legal_entity_id} /></label><div className="grid gap-3 sm:grid-cols-2"><label className="space-y-1 text-sm">{t("Starts on")}<Input type="date" value={form.data.starts_on} onChange={(event) => form.setData("starts_on", event.target.value)} /><InputError message={form.errors.starts_on} /></label><label className="space-y-1 text-sm">{t("Ends on")}<Input type="date" value={form.data.ends_on} onChange={(event) => form.setData("ends_on", event.target.value)} /><InputError message={form.errors.ends_on} /></label></div><div className="flex gap-2"><Button disabled={form.processing || legalEntities.length === 0}>{t("Save")}</Button><Button type="button" variant="outline" onClick={() => setEditing(null)}>{t("Cancel")}</Button></div></form>}
    </div>;
}
