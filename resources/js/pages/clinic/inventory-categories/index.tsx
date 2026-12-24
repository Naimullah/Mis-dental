import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Category = { id: number; code: string; name: string; display_name: string; translations: Record<string, string>; is_active: boolean; deleted_at: string | null };
type Locale = { code: string; native_name: string };
type Filters = { q: string; status: "all" | "active" | "inactive" | "archived"; sort: "code" | "name" | "is_active"; dir: "asc" | "desc" };
type Props = { clinic: { id: number; name: string }; locales: Locale[]; categories: Paginated<Category>; filters: Filters; abilities: { view: boolean; create: boolean; update: boolean } };

export default function InventoryCategories({ clinic, locales, categories, filters, abilities }: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Category | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const form = useForm({ code: "", name: "", translations: {} as Record<string, string> });
    const errors = form.errors as Partial<Record<string, string>>;
    const names = (category?: Category) => Object.fromEntries(locales.map(({ code }) => [code, category?.translations[code] ?? ""]));
    const url = `/clinic/${clinic.id}/inventory-categories`;
    const visit = (changes: Partial<Filters>) => router.get(url, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    const edit = (category?: Category) => {
        setEditor(category ?? "new");
        form.setData({ code: category?.code ?? "", name: category?.name ?? "", translations: names(category) });
        form.clearErrors();
    };
    const save = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); setEditor(null); } };
        editor && editor !== "new" ? form.put(`${url}/${editor.id}`, options) : form.post(url, options);
    };
    const action = (category: Category, suffix: string, method: "post" | "patch" | "delete", data?: Record<string, boolean>) => {
        router.visit(`${url}/${category.id}${suffix}`, {
            method,
            data,
            preserveScroll: true,
            onStart: () => setActionError(""),
            onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
        });
    };

    return <div dir={direction} aria-busy={loading} className="module-index space-y-5">
        <Head title={t("Inventory categories")} />
        <div className="flex flex-wrap items-start justify-between gap-3">
            <Heading title={t("Inventory categories")} description={clinic.name} />
            {abilities.create && <Button onClick={() => edit()}>{t("Add inventory category")}</Button>}
        </div>
        {!abilities.create && !abilities.update && <p role="note" className="text-sm text-muted-foreground">{t("You can view inventory categories but cannot change them.")}</p>}
        <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
            <Input key={filters.q} name="q" type="search" dir="auto" maxLength={100} defaultValue={filters.q} aria-label={t("Search by code or name")} placeholder={t("Search by code or name")} />
            <Button type="submit" variant="outline">{t("Search")}</Button>
            <select className="h-9 rounded-md border bg-background px-3 text-sm" value={filters.status} aria-label={t("Status")} onChange={(event) => visit({ status: event.target.value as Filters["status"] })}>
                {(["all", "active", "inactive", "archived"] as const).map((value) => <option key={value} value={value}>{t(value === "all" ? "All" : value[0].toUpperCase() + value.slice(1))}</option>)}
            </select>
        </form>
        {loading && <p role="status">{t("Loading…")}</p>}
        <InputError message={actionError} />
        {categories.data.length === 0 ? <p role="status" className="text-sm text-muted-foreground">{t("No inventory categories found.")}</p> : <div className="overflow-x-auto"><table className="w-full text-sm"><thead className="bg-muted/50"><tr>
            {([ ["code", "Code"], ["name", "Name"], ["is_active", "Status"] ] as const).map(([field, label]) => <th key={field} scope="col" className="p-3 text-start" aria-sort={filters.sort === field ? filters.dir === "asc" ? "ascending" : "descending" : "none"}><button type="button" className="hover:underline" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)} {filters.sort === field ? filters.dir === "asc" ? "↑" : "↓" : ""}</button></th>)}
            {abilities.update && <th scope="col" className="p-3 text-start">{t("Actions")}</th>}
        </tr></thead><tbody>{categories.data.map((category) => <tr key={category.id} className="border-t">
            <td className="p-3"><bdi dir="ltr">{category.code}</bdi></td><td className="p-3"><bdi>{category.display_name}</bdi></td>
            <td className="p-3">{t(category.deleted_at ? "Archived" : category.is_active ? "Active" : "Inactive")}</td>
            {abilities.update && <td className="flex flex-wrap gap-2 p-3">{category.deleted_at ? <Button size="sm" variant="outline" onClick={() => action(category, "/restore", "post")}>{t("Restore")}</Button> : <>
                <Button size="sm" variant="outline" onClick={() => edit(category)}>{t("Edit")}</Button>
                <Button size="sm" variant="ghost" onClick={() => action(category, "/status", "patch", { is_active: !category.is_active })}>{t(category.is_active ? "Deactivate" : "Activate")}</Button>
                <Button size="sm" variant="ghost" onClick={() => { if (window.confirm(t("Archive this category? It can be restored."))) action(category, "", "delete"); }}>{t("Archive")}</Button>
            </>}</td>}
        </tr>)}</tbody></table></div>}
        {(categories.prev_page_url || categories.next_page_url) && <nav aria-label={t("Pagination")} className="flex items-center gap-3"><Button size="sm" variant="outline" disabled={!categories.prev_page_url} onClick={() => categories.prev_page_url && router.get(categories.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button><span>{categories.current_page} / {categories.last_page}</span><Button size="sm" variant="outline" disabled={!categories.next_page_url} onClick={() => categories.next_page_url && router.get(categories.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button></nav>}
        {(editor && (abilities.create || abilities.update)) && <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
            <h2 className="font-semibold">{t(editor === "new" ? "Add inventory category" : "Edit inventory category")}</h2>
            <label className="block space-y-1 text-sm">{t("Code")}<Input value={form.data.code} maxLength={40} onChange={(event) => form.setData("code", event.target.value)} /><InputError message={form.errors.code} /></label>
            <label className="block space-y-1 text-sm">{t("Name")}<Input value={form.data.name} maxLength={180} onChange={(event) => form.setData("name", event.target.value)} /><InputError message={form.errors.name} /></label>
            <fieldset className="space-y-3">
                <legend className="text-sm font-medium">{t("Names in other languages")}</legend>
                <p className="text-sm text-muted-foreground">{t("Leave a name empty to use the default language.")}</p>
                {locales.map((locale) => <label key={locale.code} className="block space-y-1 text-sm">
                    <bdi>{locale.native_name}</bdi>
                    <Input lang={locale.code} dir={/^(fa|ps|ar|ur)\b/.test(locale.code) ? "rtl" : "ltr"} maxLength={160} value={form.data.translations[locale.code] ?? ""} onChange={(event) => form.setData("translations", { ...form.data.translations, [locale.code]: event.target.value })} />
                    <InputError message={errors[`translations.${locale.code}`]} />
                </label>)}
                <InputError message={errors.translations} />
            </fieldset>
            <div className="flex gap-2"><Button disabled={form.processing}>{t("Save")}</Button><Button type="button" variant="outline" onClick={() => setEditor(null)}>{t("Cancel")}</Button></div>
        </form>}
    </div>;
}
