import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const states = { active: "Active", inactive: "Inactive" };
const actions = { active: ["Deactivate"], inactive: ["Activate", "Archive"] } as const;
const sortLabels = { name: "Name", code: "Code", country_code: "Country", status: "Status" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

type Laboratory = {
    id: number;
    code: string;
    name: string;
    supplier_id: number | null;
    country_code: string;
    contact_name: string | null;
    address_text: string | null;
    notes: string | null;
    phone_e164?: string | null;
    email?: string | null;
    status: keyof typeof states;
    archived: boolean;
};
type Filters = { q: string; status: string; country: string; supplier: string; sort: string; dir: string };
type Props = {
    clinic: { id: number; name: string };
    filters: Filters;
    countries: { iso2: string; english_name: string }[];
    suppliers: { id: number; name: string; selectable: boolean }[];
    laboratories: Paginated<Laboratory>;
    abilities: { create: boolean; update: boolean };
};

export default function DentalLaboratories({ clinic, filters, countries, suppliers, laboratories, abilities }: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Laboratory | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const url = `/clinic/${clinic.id}/dental-laboratories`;
    const filtered = filters.q || filters.status !== "all" || filters.country || filters.supplier;
    const options = {
        preserveScroll: true,
        onStart: () => {
            setError("");
            setLoading(true);
        },
        onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? ""),
        onFinish: () => setLoading(false),
    };
    const visit = (changes: Partial<Filters> & { page?: number }) => router.get(url, { ...filters, ...changes }, options);

    function change(row: Laboratory, action: string) {
        if (!window.confirm(t(":action — :name?", { action: t(action), name: row.name }))) return;
        const path = `${url}/${row.id}`;
        if (action === "Archive") router.delete(path, options);
        else if (action === "Restore") router.post(path + "/restore", {}, options);
        else router.patch(path + "/" + action.toLowerCase(), {}, options);
    }

    return (
        <div dir={direction} className="module-index min-w-0 space-y-5 p-4 md:p-6" aria-busy={loading}>
            <Head title={t("Dental laboratories")} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading title={t("Dental laboratories")} description={clinic.name} />
                {abilities.create && <Button onClick={() => setEditor("new")}>{t("Add laboratory")}</Button>}
            </div>
            <div className="module-filters flex flex-wrap items-center gap-2">
                <form
                    className="flex min-w-0 flex-1 gap-2 sm:min-w-80"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const q = new FormData(event.currentTarget).get("q");
                        visit({ q: typeof q === "string" ? q : "" });
                    }}
                >
                    <Input name="q" type="search" dir="auto" key={filters.q} maxLength={100} defaultValue={filters.q} placeholder={t("Search by code or name")} aria-label={t("Search by code or name")} />
                    <Button type="submit" variant="outline">{t("Search")}</Button>
                </form>
                <select className={selectClass} value={filters.status} aria-label={t("Status")} onChange={(e) => visit({ status: e.target.value })}>
                    {Object.entries({ all: "All", ...states, archived: "Archived" }).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
                <select className={selectClass} value={filters.country} aria-label={t("Country")} onChange={(e) => visit({ country: e.target.value })}>
                    <option value="">{t("All countries")}</option>
                    {countries.map((country) => <option key={country.iso2} value={country.iso2}>{country.english_name}</option>)}
                </select>
                <select className={selectClass} value={filters.supplier} aria-label={t("Supplier")} onChange={(e) => visit({ supplier: e.target.value })}>
                    <option value="">{t("All suppliers")}</option>
                    {suppliers.map((supplier) => <option key={supplier.id} value={supplier.id}>{supplier.name}</option>)}
                </select>
                <select className={selectClass} value={filters.sort} aria-label={t("Sort by")} onChange={(e) => visit({ sort: e.target.value })}>
                    {Object.entries(sortLabels).map(([field, label]) => <option key={field} value={field}>{t(label)}</option>)}
                </select>
                <Button variant="outline" type="button" onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? t("Ascending") : t("Descending")}
                </Button>
                {filtered && <Button variant="ghost" onClick={() => visit({ q: "", status: "all", country: "", supplier: "" })}>{t("Clear filters")}</Button>}
            </div>
            {loading && <p role="status">{t("Loading…")}</p>}
            {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
            {!laboratories.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filtered ? t("No matching laboratories.") : t("No laboratories yet.")}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {["Code", "Name", "Contact name", ...(abilities.update ? ["Phone", "Email"] : []), "Supplier", "Country", "Status", ...(abilities.update ? ["Actions"] : [])].map((label) => (
                                    <th key={label} scope="col" className="p-3 text-start font-medium">{t(label)}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {laboratories.data.map((row) => (
                                <tr key={row.id} className="align-top">
                                    <td className="p-3 font-mono whitespace-nowrap"><bdi dir="ltr">{row.code}</bdi></td>
                                    <th scope="row" className="max-w-72 min-w-48 p-3 text-start font-medium break-words">
                                        <bdi>{row.name}</bdi>
                                        {row.address_text && <span className="block font-normal whitespace-pre-line text-muted-foreground" dir="auto">{row.address_text}</span>}
                                        {row.notes && <span className="block font-normal whitespace-pre-line text-muted-foreground" dir="auto">{row.notes}</span>}
                                    </th>
                                    <td className="max-w-52 min-w-32 p-3 break-words"><bdi>{row.contact_name || "—"}</bdi></td>
                                    {abilities.update && (
                                        <>
                                            <td className="p-3"><bdi dir="ltr">{row.phone_e164 || "—"}</bdi></td>
                                            <td className="max-w-56 p-3 wrap-anywhere"><bdi dir="ltr">{row.email || "—"}</bdi></td>
                                        </>
                                    )}
                                    <td className="max-w-52 min-w-32 p-3 break-words"><bdi>{suppliers.find((supplier) => supplier.id === row.supplier_id)?.name ?? "—"}</bdi></td>
                                    <td className="p-3">{row.country_code}</td>
                                    <td className="p-3">
                                        <span className="rounded-md bg-muted px-2 py-1 text-xs whitespace-nowrap">{row.archived ? t("Archived") : t(states[row.status])}</span>
                                    </td>
                                    {abilities.update && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-1">
                                                {!row.archived && <Button variant="outline" size="sm" disabled={loading} onClick={() => setEditor(row)}>{t("Edit")}</Button>}
                                                {(row.archived ? ["Restore"] : actions[row.status]).map((action) => (
                                                    <Button key={action} size="sm" variant="ghost" disabled={loading} onClick={() => change(row, action)}>{t(action)}</Button>
                                                ))}
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {laboratories.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button variant="outline" disabled={loading || laboratories.current_page <= 1} onClick={() => visit({ page: laboratories.current_page - 1 })}>{t("Previous")}</Button>
                    <span>{t("Page :page of :pages", { page: laboratories.current_page, pages: laboratories.last_page })}</span>
                    <Button variant="outline" disabled={loading || laboratories.current_page >= laboratories.last_page} onClick={() => visit({ page: laboratories.current_page + 1 })}>{t("Next")}</Button>
                </div>
            )}
            {editor && <LaboratoryForm row={editor === "new" ? null : editor} url={url} countries={countries} suppliers={suppliers} close={() => setEditor(null)} />}
        </div>
    );
}

const inputs = [
    ["code", "Code", "text", 40, true],
    ["name", "Name", "text", 180, true],
    ["contact_name", "Contact name", "text", 160, false],
    ["phone_e164", "Phone", "tel", 16, false],
    ["email", "Email", "email", 254, false],
] as const;
const areas = [
    ["address_text", "Address", 500],
    ["notes", "Notes", 2000],
] as const;

function LaboratoryForm({ row, url, countries, suppliers, close }: { row: Laboratory | null; url: string; countries: Props["countries"]; suppliers: Props["suppliers"]; close: () => void }) {
    const { t, direction } = useTrans();
    const form = useForm({
        code: row?.code ?? "",
        name: row?.name ?? "",
        contact_name: row?.contact_name ?? "",
        phone_e164: row?.phone_e164 ?? "",
        email: row?.email ?? "",
        address_text: row?.address_text ?? "",
        notes: row?.notes ?? "",
        supplier_id: row?.supplier_id ? String(row.supplier_id) : "",
        country_code: row?.country_code ?? "",
    });
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (row) {
            form.transform(({ code: _code, ...details }) => details);
            form.put(`${url}/${row.id}`, options);
        } else form.post(url, options);
    }

    return (
        <Dialog open onOpenChange={(open) => { if (!open && !form.processing) close(); }}>
            <DialogContent dir={direction} className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{row ? t("Edit laboratory") : t("Add laboratory")}</DialogTitle>
                    <DialogDescription>{row?.name ?? t("Dental laboratories")}</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    {inputs.map(([field, label, type, limit, required]) => (
                        <label key={field} className="block space-y-1 text-sm">
                            <span>{t(label)}</span>
                            <Input
                                name={field}
                                type={type}
                                maxLength={limit}
                                required={required}
                                disabled={field === "code" && row !== null}
                                dir={field === "name" || field === "contact_name" ? "auto" : "ltr"}
                                value={form.data[field]}
                                onChange={(e) => form.setData(field, e.target.value)}
                            />
                            <InputError message={form.errors[field]} />
                        </label>
                    ))}
                    <label className="block space-y-1 text-sm">
                        <span>{t("Country")}</span>
                        <select name="country_code" className={`w-full ${selectClass}`} required value={form.data.country_code} onChange={(e) => form.setData("country_code", e.target.value)}>
                            <option value="">{t("Choose a country")}</option>
                            {countries.map((country) => <option key={country.iso2} value={country.iso2}>{country.english_name}</option>)}
                        </select>
                        <InputError message={form.errors.country_code} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Supplier")}</span>
                        <select name="supplier_id" className={`w-full ${selectClass}`} value={form.data.supplier_id} onChange={(e) => form.setData("supplier_id", e.target.value)}>
                            <option value="">{t("No supplier")}</option>
                            {suppliers.filter((supplier) => supplier.selectable || supplier.id === row?.supplier_id).map((supplier) => <option key={supplier.id} value={supplier.id}>{supplier.name}</option>)}
                        </select>
                        <InputError message={form.errors.supplier_id} />
                    </label>
                    {areas.map(([field, label, limit]) => (
                        <label key={field} className="block space-y-1 text-sm">
                            <span>{t(label)}</span>
                            <textarea name={field} dir="auto" rows={3} maxLength={limit} className="w-full rounded-md border bg-background px-3 py-2 text-sm" value={form.data[field]} onChange={(e) => form.setData(field, e.target.value)} />
                            <InputError message={form.errors[field]} />
                        </label>
                    ))}
                    <DialogFooter>
                        <Button type="button" variant="outline" disabled={form.processing} onClick={close}>{t("Cancel")}</Button>
                        <Button disabled={form.processing}>{t("Save")}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
