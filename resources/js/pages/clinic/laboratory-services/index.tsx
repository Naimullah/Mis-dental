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

const sortLabels = { name: "Name", code: "Code", default_price: "Price" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

type Service = {
    id: number;
    laboratory_id: number;
    code: string;
    name: string;
    default_price: string;
    currency_code: string;
    is_active: boolean;
    archived: boolean;
};
type Filters = { q: string; status: string; laboratory: string; currency: string; sort: string; dir: string };
type Props = {
    clinic: { id: number; name: string };
    filters: Filters;
    laboratories: { id: number; name: string; selectable: boolean }[];
    currencies: { code: string; minor_units: number; selectable: boolean }[];
    services: Paginated<Service>;
    abilities: { create: boolean; update: boolean };
};

/** Drop stored zeros down to the currency's decimals; a digit that is not zero is never cut. */
export function formatPrice(price: string, decimals: number): string {
    const [whole, fraction = ""] = price.split(".");
    const kept = fraction.replace(/0+$/, "").padEnd(decimals, "0");
    return kept ? `${whole}.${kept}` : whole;
}

export default function LaboratoryServices({ clinic, filters, laboratories, currencies, services, abilities }: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Service | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const url = `/clinic/${clinic.id}/laboratory-services`;
    const filtered = filters.q || filters.status !== "all" || filters.laboratory || filters.currency;
    const price = (row: Service) => formatPrice(row.default_price, currencies.find((currency) => currency.code === row.currency_code)?.minor_units ?? 4);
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

    function change(row: Service, action: string) {
        if (!window.confirm(t(":action — :name?", { action: t(action), name: row.name }))) return;
        const path = `${url}/${row.id}`;
        if (action === "Archive") router.delete(path, options);
        else if (action === "Restore") router.post(path + "/restore", {}, options);
        else router.patch(path + "/" + action.toLowerCase(), {}, options);
    }

    return (
        <div dir={direction} className="module-index min-w-0 space-y-5 p-4 md:p-6" aria-busy={loading}>
            <Head title={t("Laboratory services")} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading title={t("Laboratory services")} description={t("What each laboratory charges the clinic.")} />
                {abilities.create && <Button onClick={() => setEditor("new")}>{t("Add service")}</Button>}
            </div>
            <div className="flex flex-wrap items-center gap-2">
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
                    {Object.entries({ all: "All", active: "Active", inactive: "Inactive", archived: "Archived" }).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
                <select className={selectClass} value={filters.laboratory} aria-label={t("Laboratory")} onChange={(e) => visit({ laboratory: e.target.value })}>
                    <option value="">{t("All laboratories")}</option>
                    {laboratories.map((laboratory) => <option key={laboratory.id} value={laboratory.id}>{laboratory.name}</option>)}
                </select>
                <select className={selectClass} dir="ltr" value={filters.currency} aria-label={t("Currency")} onChange={(e) => visit({ currency: e.target.value })}>
                    <option value="">{t("Currency")}</option>
                    {currencies.map((currency) => <option key={currency.code} value={currency.code}>{currency.code}</option>)}
                </select>
                <select className={selectClass} value={filters.sort} aria-label={t("Sort by")} onChange={(e) => visit({ sort: e.target.value })}>
                    {Object.entries(sortLabels).map(([field, label]) => <option key={field} value={field}>{t(label)}</option>)}
                </select>
                <Button variant="outline" type="button" onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? t("Ascending") : t("Descending")}
                </Button>
                {filtered && <Button variant="ghost" onClick={() => visit({ q: "", status: "all", laboratory: "", currency: "" })}>{t("Clear filters")}</Button>}
            </div>
            {loading && <p role="status">{t("Loading…")}</p>}
            {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
            {!services.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filtered ? t("No matching services.") : t("No laboratory services yet.")}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {["Code", "Name", "Laboratory", "Price", "Status", ...(abilities.update ? ["Actions"] : [])].map((label) => (
                                    <th key={label} scope="col" className="p-3 text-start font-medium">{t(label)}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {services.data.map((row) => (
                                <tr key={row.id} className="align-top">
                                    <td className="p-3 font-mono whitespace-nowrap"><bdi dir="ltr">{row.code}</bdi></td>
                                    <th scope="row" className="max-w-72 min-w-48 p-3 text-start font-medium break-words"><bdi>{row.name}</bdi></th>
                                    <td className="max-w-60 min-w-32 p-3 break-words"><bdi>{laboratories.find((laboratory) => laboratory.id === row.laboratory_id)?.name ?? "—"}</bdi></td>
                                    <td className="p-3 whitespace-nowrap"><bdi dir="ltr">{price(row)} {row.currency_code}</bdi></td>
                                    <td className="p-3">
                                        <span className="rounded-md bg-muted px-2 py-1 text-xs whitespace-nowrap">{t(row.archived ? "Archived" : row.is_active ? "Active" : "Inactive")}</span>
                                    </td>
                                    {abilities.update && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-1">
                                                {!row.archived && <Button variant="outline" size="sm" disabled={loading} onClick={() => setEditor(row)}>{t("Edit")}</Button>}
                                                {(row.archived ? ["Restore"] : row.is_active ? ["Deactivate"] : ["Activate", "Archive"]).map((action) => (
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
            {services.last_page > 1 && (
                <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button variant="outline" disabled={loading || services.current_page <= 1} onClick={() => visit({ page: services.current_page - 1 })}>{t("Previous")}</Button>
                    <span>{t("Page :page of :pages", { page: services.current_page, pages: services.last_page })}</span>
                    <Button variant="outline" disabled={loading || services.current_page >= services.last_page} onClick={() => visit({ page: services.current_page + 1 })}>{t("Next")}</Button>
                </div>
            )}
            {editor && <ServiceForm row={editor === "new" ? null : editor} price={editor === "new" ? "" : price(editor)} url={url} laboratories={laboratories} currencies={currencies} close={() => setEditor(null)} />}
        </div>
    );
}

function ServiceForm({ row, price, url, laboratories, currencies, close }: { row: Service | null; price: string; url: string; laboratories: Props["laboratories"]; currencies: Props["currencies"]; close: () => void }) {
    const { t, direction } = useTrans();
    const form = useForm({
        code: row?.code ?? "",
        laboratory_id: row ? String(row.laboratory_id) : "",
        name: row?.name ?? "",
        default_price: price,
        currency_code: row?.currency_code ?? "",
    });
    const decimals = currencies.find((currency) => currency.code === form.data.currency_code)?.minor_units;
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (row) {
            form.transform(({ code: _code, laboratory_id: _laboratory, ...details }) => details);
            form.put(`${url}/${row.id}`, options);
        } else form.post(url, options);
    }

    return (
        <Dialog open onOpenChange={(open) => { if (!open && !form.processing) close(); }}>
            <DialogContent dir={direction} className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{row ? t("Edit service") : t("Add service")}</DialogTitle>
                    <DialogDescription>{row?.name ?? t("What each laboratory charges the clinic.")}</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <label className="block space-y-1 text-sm">
                        <span>{t("Laboratory")}</span>
                        <select name="laboratory_id" className={`w-full ${selectClass}`} required disabled={row !== null} value={form.data.laboratory_id} onChange={(e) => form.setData("laboratory_id", e.target.value)}>
                            <option value="">{t("Choose a laboratory")}</option>
                            {laboratories.filter((laboratory) => laboratory.selectable || laboratory.id === row?.laboratory_id).map((laboratory) => <option key={laboratory.id} value={laboratory.id}>{laboratory.name}</option>)}
                        </select>
                        <InputError message={form.errors.laboratory_id} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Code")}</span>
                        <Input name="code" dir="ltr" maxLength={40} required disabled={row !== null} value={form.data.code} onChange={(e) => form.setData("code", e.target.value)} />
                        <InputError message={form.errors.code} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Name")}</span>
                        <Input name="name" dir="auto" maxLength={180} required value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} />
                        <InputError message={form.errors.name} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Currency")}</span>
                        <select name="currency_code" dir="ltr" className={`w-full ${selectClass}`} required value={form.data.currency_code} onChange={(e) => form.setData("currency_code", e.target.value)}>
                            <option value="">{t("Select a currency")}</option>
                            {currencies.filter((currency) => currency.selectable || currency.code === row?.currency_code).map((currency) => <option key={currency.code} value={currency.code}>{currency.code}</option>)}
                        </select>
                        <InputError message={form.errors.currency_code} />
                    </label>
                    <label className="block space-y-1 text-sm">
                        <span>{t("Price")}</span>
                        <Input name="default_price" inputMode="decimal" dir="ltr" required value={form.data.default_price} onChange={(e) => form.setData("default_price", e.target.value)} />
                        {decimals !== undefined && <span className="block text-muted-foreground">{t("Decimal places allowed: :count", { count: decimals })}</span>}
                        <InputError message={form.errors.default_price} />
                    </label>
                    <DialogFooter>
                        <Button type="button" variant="outline" disabled={form.processing} onClick={close}>{t("Cancel")}</Button>
                        <Button disabled={form.processing}>{t("Save")}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
