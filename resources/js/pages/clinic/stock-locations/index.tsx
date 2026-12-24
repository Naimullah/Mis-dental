import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Location = { id: number; code: string; name: string; location_type: string; status: "active" | "inactive"; archived: boolean };
type Filters = { q: string; status: "all" | "active" | "inactive" | "archived"; sort: "code" | "name" | "location_type" | "status"; dir: "asc" | "desc" };
type Props = { errors?: { status?: string }; clinic: { id: number; name: string }; branch: { id: number; name: string }; filters: Filters; locations: Paginated<Location>; abilities: { create: boolean; update: boolean } };

export default function StockLocations({ clinic, branch, filters, locations, abilities, errors }: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Location | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const base = `/clinics/${clinic.id}/branches/${branch.id}/stock-locations`;
    const form = useForm({ code: "", name: "", location_type: "stockroom" });
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveState: true, preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    const open = (item: Location | "new") => { setEditor(item); form.setData({ code: item === "new" ? "" : item.code, name: item === "new" ? "" : item.name, location_type: item === "new" ? "stockroom" : item.location_type }); form.clearErrors(); };
    const save = (event: FormEvent) => { event.preventDefault(); const options = { preserveScroll: true, onSuccess: () => setEditor(null) }; if (editor === "new") form.post(base, options); else if (editor) form.put(`${base}/${editor.id}`, options); };
    const action = (url: string, method: "patch" | "delete" | "post") => { if (method === "patch") router.patch(url, {}, { preserveScroll: true }); else if (method === "delete") router.delete(url, { preserveScroll: true }); else router.post(url, {}, { preserveScroll: true }); };
    return <div dir={direction} className="module-index space-y-6 p-4 md:p-8">
        <Head title={t("Stock locations")} />
        <Heading title={t("Stock locations")} description={`${clinic.name} · ${branch.name}`} />
        <div className="flex flex-wrap items-end gap-3">
            <label className="grid gap-1 text-sm">{t("Search")}<Input value={filters.q} onChange={(e) => visit({ q: e.target.value })} placeholder={t("Code, name, or type")} /></label>
            <label className="grid gap-1 text-sm">{t("Status")}<select className="h-9 rounded-md border bg-background px-3 text-sm" value={filters.status} onChange={(e) => visit({ status: e.target.value as Filters["status"] })}><option value="all">{t("All")}</option><option value="active">{t("Active")}</option><option value="inactive">{t("Inactive")}</option><option value="archived">{t("Archived")}</option></select></label>
            {abilities.create && <Button onClick={() => open("new")}>{t("Add stock location")}</Button>}
            {loading && <span role="status" className="text-sm text-muted-foreground">{t("Loading...")}</span>}
        </div>
        {errors?.status && <p role="alert" className="text-sm text-destructive">{errors.status}</p>}
        {locations.data.length === 0 ? <p className="rounded-md border p-6 text-muted-foreground">{filters.q ? t("No matching stock locations.") : t("No stock locations yet.")}</p> : <div className="overflow-x-auto rounded-md border"><table className="w-full text-start text-sm"><thead className="bg-muted/50"><tr>{([['code', 'Code'], ['name', 'Name'], ['location_type', 'Location type'], ['status', 'Status']] as const).map(([field, label]) => <th key={field} className="p-3 text-start"><button onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)} {filters.sort === field ? (filters.dir === "asc" ? "↑" : "↓") : ""}</button></th>)}{abilities.update && <th className="p-3 text-start">{t("Actions")}</th>}</tr></thead><tbody>{locations.data.map((item) => <tr key={item.id} className="border-t"><td className="p-3"><bdi dir="ltr">{item.code}</bdi></td><td className="p-3">{item.name}</td><td className="p-3">{item.location_type}</td><td className="p-3">{item.archived ? t("Archived") : t(item.status === "active" ? "Active" : "Inactive")}</td>{abilities.update && <td className="flex flex-wrap gap-2 p-3">{item.archived ? <Button variant="outline" onClick={() => action(`${base}/${item.id}/restore`, "post")}>{t("Restore")}</Button> : <><Button variant="outline" onClick={() => open(item)}>{t("Edit")}</Button><Button variant="outline" onClick={() => action(`${base}/${item.id}/${item.status === "active" ? "deactivate" : "activate"}`, "patch")}>{t(item.status === "active" ? "Deactivate" : "Activate")}</Button>{item.status === "inactive" && <Button variant="destructive" onClick={() => action(`${base}/${item.id}`, "delete")}>{t("Archive")}</Button>}</>}</td>}</tr>)}</tbody></table></div>}
        {locations.links && <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">{locations.links.map((link, index) => link.url ? <Link key={index} href={link.url} preserveScroll className={`rounded border px-3 py-1 ${link.active ? "bg-muted" : ""}`} dangerouslySetInnerHTML={{ __html: link.label }} /> : <span key={index} className="px-3 py-1 text-muted-foreground" dangerouslySetInnerHTML={{ __html: link.label }} />)}</nav>}
        {editor && <div role="dialog" aria-modal="true" aria-labelledby="stock-location-title" className="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4"><form onSubmit={save} className="w-full max-w-lg space-y-4 rounded-lg bg-background p-6 shadow-xl"><h2 id="stock-location-title" className="text-lg font-semibold">{t(editor === "new" ? "Add stock location" : "Edit stock location")}</h2>{editor === "new" && <label className="grid gap-1 text-sm">{t("Code")}<Input maxLength={40} value={form.data.code} onChange={(e) => form.setData("code", e.target.value.toUpperCase())} /><InputError message={form.errors.code} /></label>}<label className="grid gap-1 text-sm">{t("Name")}<Input maxLength={180} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} /><InputError message={form.errors.name} /></label><label className="grid gap-1 text-sm">{t("Location type")}<Input maxLength={40} value={form.data.location_type} onChange={(e) => form.setData("location_type", e.target.value)} /><InputError message={form.errors.location_type} /></label><div className="flex justify-end gap-2"><Button type="button" variant="outline" onClick={() => setEditor(null)}>{t("Cancel")}</Button><Button disabled={form.processing}>{form.processing ? t("Saving...") : t("Save")}</Button></div></form></div>}
    </div>;
}
