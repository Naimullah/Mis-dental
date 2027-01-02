import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent, ReactNode } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const selectClass = "h-9 w-full rounded-md border bg-background px-3 text-sm";

type Item = {
    id: number;
    lab_service_id: number;
    service_code: string;
    service_name: string;
    restorable: boolean;
    description: string | null;
    quantity: string;
    quoted_unit_cost: string;
    currency_code: string;
    total: string;
};
type Service = { id: number; code: string; name: string; default_price: string | number; currency_code: string };
type Props = {
    branch: { id: number; name: string };
    case: { id: number; case_no: string; status: string; laboratory: string | null };
    casesUrl: string;
    base: string;
    filters: { q: string; show: string };
    items: Paginated<Item>;
    totals: { currency_code: string; total: string }[];
    services: Service[];
    currencies: { code: string; selectable: boolean }[];
    editable: "lines" | "cost" | null;
    abilities: { create: boolean; update: boolean };
};

/** Trailing zeros of a stored decimal are noise: 1.0000 is 1, 100.5000 is 100.5. */
export function trimDecimal(value: string | number): string {
    const text = String(value);
    return text.includes(".") ? text.replace(/0+$/, "").replace(/\.$/, "") : text;
}

export default function LaboratoryCaseItems({ branch, case: record, casesUrl, base, filters, items, totals, services, currencies, editable, abilities }: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Item | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const options = {
        preserveScroll: true,
        onStart: () => {
            setError("");
            setLoading(true);
        },
        onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? ""),
        onFinish: () => setLoading(false),
    };
    const visit = (changes: Partial<Props["filters"]> & { page?: number }) => router.get(base, { ...filters, ...changes }, options);
    const removed = filters.show === "removed";

    function remove(row: Item) {
        if (!window.confirm(t(":action — :name?", { action: t("Remove line"), name: row.service_name }))) return;
        router.delete(`${base}/${row.id}`, options);
    }

    return (
        <div dir={direction} className="module-index min-w-0 space-y-5 p-4 md:p-6" aria-busy={loading}>
            <Head title={t("Case lines")} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading title={`${t("Case lines")} · ${record.case_no}`} description={`${branch.name} · ${record.laboratory ?? "—"}`} />
                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" asChild><Link href={casesUrl}>{t("Laboratory cases")}</Link></Button>
                    {abilities.create && editable === "lines" && <Button onClick={() => setEditor("new")}>{t("Add line")}</Button>}
                </div>
            </div>
            {editable === "cost" && <p className="text-sm text-muted-foreground">{t("This case has been sent. Only the unit cost and currency can change.")}</p>}
            {editable === null && <p className="text-sm text-muted-foreground">{t("The lines of this case can no longer be changed.")}</p>}
            <div className="module-filters flex flex-wrap items-center gap-2">
                <form
                    className="flex min-w-0 flex-1 gap-2 sm:min-w-80"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const q = new FormData(event.currentTarget).get("q");
                        visit({ q: typeof q === "string" ? q : "" });
                    }}
                >
                    <Input name="q" type="search" dir="auto" key={filters.q} maxLength={100} defaultValue={filters.q} placeholder={t("Search by service or description")} aria-label={t("Search by service or description")} />
                    <Button type="submit" variant="outline">{t("Search")}</Button>
                </form>
                <select className="h-9 rounded-md border bg-background px-3 text-sm" value={filters.show} aria-label={t("Lines shown")} onChange={(e) => visit({ show: e.target.value })}>
                    <option value="current">{t("Current lines")}</option>
                    <option value="removed">{t("Removed lines")}</option>
                </select>
                {filters.q && <Button variant="ghost" onClick={() => visit({ q: "" })}>{t("Clear filters")}</Button>}
            </div>
            {loading && <p role="status">{t("Loading…")}</p>}
            {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
            {!items.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filters.q ? t("No matching lines.") : removed ? t("No removed lines.") : t("No lines yet.")}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {["Service", "Description", "Quantity", "Unit cost", "Line total", "Actions"].map((label) => (
                                    <th key={label} scope="col" className="p-3 text-start font-medium">{t(label)}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {items.data.map((row) => (
                                <tr key={row.id} className="align-top">
                                    <th scope="row" className="max-w-60 min-w-36 p-3 text-start font-medium break-words">
                                        <bdi>{row.service_name}</bdi>
                                        <bdi dir="ltr" className="block font-mono text-xs font-normal text-muted-foreground">{row.service_code}</bdi>
                                    </th>
                                    <td className="max-w-80 min-w-40 p-3 break-words whitespace-pre-line" dir="auto">{row.description}</td>
                                    <td className="p-3 whitespace-nowrap"><bdi dir="ltr">{trimDecimal(row.quantity)}</bdi></td>
                                    <td className="p-3 whitespace-nowrap"><bdi dir="ltr">{trimDecimal(row.quoted_unit_cost)} {row.currency_code}</bdi></td>
                                    <td className="p-3 whitespace-nowrap"><bdi dir="ltr">{row.total} {row.currency_code}</bdi></td>
                                    <td className="p-2">
                                        <div className="flex flex-wrap gap-1">
                                            {abilities.update && !removed && editable !== null && <Button variant="outline" size="sm" disabled={loading} onClick={() => setEditor(row)}>{t("Edit")}</Button>}
                                            {abilities.update && !removed && editable === "lines" && <Button variant="ghost" size="sm" disabled={loading} onClick={() => remove(row)}>{t("Remove line")}</Button>}
                                            {abilities.update && removed && editable === "lines" && row.restorable && <Button variant="ghost" size="sm" disabled={loading} onClick={() => router.post(`${base}/${row.id}/restore`, {}, options)}>{t("Restore")}</Button>}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {totals.length > 0 && (
                <p className="text-sm font-medium">
                    {t("Case total")}: {totals.map((entry) => <bdi key={entry.currency_code} dir="ltr" className="me-3">{entry.total} {entry.currency_code}</bdi>)}
                </p>
            )}
            <p className="text-xs text-muted-foreground">{t("Costs are what the laboratory charges the clinic, not the patient.")}</p>
            {items.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button variant="outline" disabled={loading || items.current_page <= 1} onClick={() => visit({ page: items.current_page - 1 })}>{t("Previous")}</Button>
                    <span>{t("Page :page of :pages", { page: items.current_page, pages: items.last_page })}</span>
                    <Button variant="outline" disabled={loading || items.current_page >= items.last_page} onClick={() => visit({ page: items.current_page + 1 })}>{t("Next")}</Button>
                </div>
            )}
            {editor && <ItemForm row={editor === "new" ? null : editor} base={base} services={services} currencies={currencies} costOnly={editable === "cost"} close={() => setEditor(null)} />}
        </div>
    );
}

function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
    return (
        <label className="block space-y-1 text-sm">
            <span>{label}</span>
            {children}
            <InputError message={error} />
        </label>
    );
}

function ItemForm({ row, base, services, currencies, costOnly, close }: { row: Item | null; base: string; costOnly: boolean; close: () => void } & Pick<Props, "services" | "currencies">) {
    const { t, direction } = useTrans();
    const form = useForm({
        lab_service_id: row ? String(row.lab_service_id) : "",
        description: row?.description ?? "",
        quantity: row ? trimDecimal(row.quantity) : "1",
        quoted_unit_cost: row ? trimDecimal(row.quoted_unit_cost) : "",
        currency_code: row?.currency_code ?? "",
    });
    const errors = form.errors as Record<string, string | undefined>;
    const set = (field: keyof typeof form.data) => (event: { target: { value: string } }) => form.setData(field, event.target.value);
    // A newly chosen service brings its current price and currency; both can still be changed.
    const choose = (id: string) => {
        const service = services.find((entry) => String(entry.id) === id);
        form.setData((data) => ({ ...data, lab_service_id: id, ...(service ? { quoted_unit_cost: trimDecimal(service.default_price), currency_code: service.currency_code } : {}) }));
    };

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        form.transform((data) => (costOnly ? { quoted_unit_cost: data.quoted_unit_cost, currency_code: data.currency_code } : data));
        if (row) form.put(`${base}/${row.id}`, options);
        else form.post(base, options);
    }

    return (
        <Dialog open onOpenChange={(open) => { if (!open && !form.processing) close(); }}>
            <DialogContent dir={direction} className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{row ? t("Edit line") : t("Add line")}</DialogTitle>
                    <DialogDescription>{t("Costs are what the laboratory charges the clinic, not the patient.")}</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <InputError message={errors.status} />
                    {!costOnly && (
                        <>
                            <Field label={t("Service")} error={errors.lab_service_id}>
                                <select name="lab_service_id" className={selectClass} required value={form.data.lab_service_id} onChange={(e) => choose(e.target.value)}>
                                    <option value="">{services.length ? t("Choose a service") : t("This laboratory has no active services.")}</option>
                                    {row && !services.some((entry) => entry.id === row.lab_service_id) && <option value={row.lab_service_id}>{row.service_name} ({row.service_code})</option>}
                                    {services.map((entry) => <option key={entry.id} value={entry.id}>{entry.name} ({entry.code})</option>)}
                                </select>
                            </Field>
                            <Field label={t("Description")} error={errors.description}>
                                <textarea name="description" dir="auto" rows={3} maxLength={2000} className="w-full rounded-md border bg-background px-3 py-2 text-sm" value={form.data.description} onChange={set("description")} />
                            </Field>
                            <Field label={t("Quantity")} error={errors.quantity}>
                                <Input name="quantity" dir="ltr" inputMode="decimal" required value={form.data.quantity} onChange={set("quantity")} />
                            </Field>
                        </>
                    )}
                    <Field label={t("Unit cost")} error={errors.quoted_unit_cost}>
                        <Input name="quoted_unit_cost" dir="ltr" inputMode="decimal" required value={form.data.quoted_unit_cost} onChange={set("quoted_unit_cost")} />
                    </Field>
                    <Field label={t("Currency")} error={errors.currency_code}>
                        <select name="currency_code" dir="ltr" className={selectClass} required value={form.data.currency_code} onChange={set("currency_code")}>
                            <option value="">—</option>
                            {currencies.filter((entry) => entry.selectable || entry.code === row?.currency_code).map((entry) => <option key={entry.code} value={entry.code}>{entry.code}</option>)}
                        </select>
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" disabled={form.processing} onClick={close}>{t("Cancel")}</Button>
                        <Button disabled={form.processing}>{t("Save")}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
