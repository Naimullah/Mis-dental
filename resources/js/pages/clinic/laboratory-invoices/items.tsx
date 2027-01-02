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

type Case = { id: number; case_no: string; work_type: string; branch: string; billed_elsewhere: boolean };
type Item = {
    id: number;
    case_id: number;
    case_no: string;
    work_type: string;
    branch: string;
    billed_elsewhere: boolean;
    description: string | null;
    quantity: string;
    unit_cost: string;
    line_total: string;
};
type Props = {
    clinic: { id: number; name: string };
    invoice: {
        id: number;
        invoice_no: string;
        laboratory: string | null;
        status: string;
        currency_code: string;
        total_amount: string;
        lines_total: string;
        minor_units: number;
    };
    filters: { q: string };
    items: Paginated<Item>;
    cases: Case[];
    abilities: { create: boolean; update: boolean };
};

/** A stored 4-decimal value without its noise zeros, padded to the given decimals. No floats. */
export function decimalText(value: string, places = 0): string {
    const [whole, fraction = ""] = value.split(".");
    const kept = fraction.replace(/0+$/, "").padEnd(places, "0");

    return kept ? `${whole}.${kept}` : whole;
}

export default function LaboratoryInvoiceItems({ clinic, invoice, filters, items, cases, abilities }: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Item | "new" | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const invoicesUrl = `/clinic/${clinic.id}/laboratory-invoices`;
    const base = `${invoicesUrl}/${invoice.id}/items`;
    const places = invoice.minor_units;
    const money = (value: string) => <bdi dir="ltr">{decimalText(value, places)} {invoice.currency_code}</bdi>;
    const matches = decimalText(invoice.lines_total, places) === decimalText(invoice.total_amount, places);
    const options = {
        preserveScroll: true,
        onStart: () => {
            setError("");
            setLoading(true);
        },
        onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? ""),
        onFinish: () => setLoading(false),
    };
    const visit = (changes: { q?: string; page?: number }) => router.get(base, { ...filters, ...changes }, options);

    function remove(row: Item) {
        if (!window.confirm(t(":action — :name?", { action: t("Remove line"), name: row.case_no }))) return;
        router.delete(`${base}/${row.id}`, options);
    }

    return (
        <div dir={direction} className="module-index min-w-0 space-y-5 p-4 md:p-6" aria-busy={loading}>
            <Head title={t("Invoice lines")} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading title={`${t("Invoice lines")} · ${invoice.invoice_no}`} description={`${clinic.name} · ${invoice.laboratory ?? "—"}`} />
                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" asChild><Link href={invoicesUrl}>{t("Laboratory invoices")}</Link></Button>
                    {abilities.create && <Button onClick={() => setEditor("new")}>{t("Add line")}</Button>}
                </div>
            </div>
            {invoice.status !== "draft" && <p className="text-sm text-muted-foreground">{t("Lines can change only while the invoice is a draft.")}</p>}
            <dl className="flex flex-wrap gap-x-8 gap-y-2 text-sm">
                <div className="flex gap-2"><dt className="text-muted-foreground">{t("Total amount")}</dt><dd className="font-medium">{money(invoice.total_amount)}</dd></div>
                <div className="flex gap-2"><dt className="text-muted-foreground">{t("Sum of lines")}</dt><dd className="font-medium">{money(invoice.lines_total)}</dd></div>
            </dl>
            {invoice.status === "draft" && !matches && <p className="text-sm text-destructive">{t("The invoice can be approved only when the lines add up to its total.")}</p>}
            <form
                className="flex min-w-0 flex-wrap gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    const q = new FormData(event.currentTarget).get("q");
                    visit({ q: typeof q === "string" ? q : "" });
                }}
            >
                <Input className="min-w-0 flex-1 sm:max-w-sm" name="q" type="search" dir="auto" key={filters.q} maxLength={40} defaultValue={filters.q} placeholder={t("Search by case number")} aria-label={t("Search by case number")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                {filters.q && <Button type="button" variant="ghost" onClick={() => visit({ q: "" })}>{t("Clear filters")}</Button>}
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
            {!items.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filters.q ? t("No matching lines.") : t("No lines yet.")}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {["Case number", "Work type", "Description", "Quantity", "Unit cost", "Line total", ...(abilities.update ? ["Actions"] : [])].map((label) => (
                                    <th key={label} scope="col" className="p-3 text-start font-medium">{t(label)}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {items.data.map((row) => (
                                <tr key={row.id} className="align-top">
                                    <th scope="row" className="p-3 text-start font-medium whitespace-nowrap">
                                        <bdi dir="ltr" className="font-mono">{row.case_no}</bdi>
                                        <bdi className="block text-xs font-normal text-muted-foreground">{row.branch}</bdi>
                                        {row.billed_elsewhere && <span className="block text-xs font-normal text-amber-700">{t("Also on another invoice")}</span>}
                                    </th>
                                    <td className="min-w-32 p-3 break-words"><bdi>{row.work_type}</bdi></td>
                                    <td className="max-w-80 min-w-40 p-3 break-words whitespace-pre-line" dir="auto">{row.description}</td>
                                    <td className="p-3 whitespace-nowrap"><bdi dir="ltr">{decimalText(row.quantity)}</bdi></td>
                                    <td className="p-3 whitespace-nowrap">{money(row.unit_cost)}</td>
                                    <td className="p-3 whitespace-nowrap">{money(row.line_total)}</td>
                                    {abilities.update && (
                                        <td className="p-2">
                                            <div className="flex flex-wrap gap-1">
                                                <Button variant="outline" size="sm" disabled={loading} onClick={() => setEditor(row)}>{t("Edit")}</Button>
                                                <Button variant="ghost" size="sm" disabled={loading} onClick={() => remove(row)}>{t("Remove line")}</Button>
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {items.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button variant="outline" disabled={loading || items.current_page <= 1} onClick={() => visit({ page: items.current_page - 1 })}>{t("Previous")}</Button>
                    <span>{t("Page :page of :pages", { page: items.current_page, pages: items.last_page })}</span>
                    <Button variant="outline" disabled={loading || items.current_page >= items.last_page} onClick={() => visit({ page: items.current_page + 1 })}>{t("Next")}</Button>
                </div>
            )}
            {editor && <ItemForm row={editor === "new" ? null : editor} base={base} cases={cases} places={places} close={() => setEditor(null)} />}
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

function ItemForm({ row, base, cases, places, close }: { row: Item | null; base: string; cases: Case[]; places: number; close: () => void }) {
    const { t, direction } = useTrans();
    const form = useForm({
        case_id: row ? String(row.case_id) : "",
        description: row?.description ?? "",
        quantity: row ? decimalText(row.quantity) : "1",
        unit_cost: row ? decimalText(row.unit_cost, places) : "",
    });
    // A refused state change comes back on "invoice", which is not a form field.
    const errors = form.errors as Record<string, string | undefined>;
    const set = (field: keyof typeof form.data) => (event: { target: { value: string } }) => form.setData(field, event.target.value);

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (row) form.put(`${base}/${row.id}`, options);
        else form.post(base, options);
    }

    return (
        <Dialog open onOpenChange={(open) => { if (!open && !form.processing) close(); }}>
            <DialogContent dir={direction} className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{row ? t("Edit line") : t("Add line")}</DialogTitle>
                    <DialogDescription>{t("Enter the invoice exactly as the laboratory wrote it.")}</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <InputError message={errors.invoice} />
                    <Field label={t("Case number")} error={errors.case_id}>
                        <select name="case_id" className="h-9 w-full rounded-md border bg-background px-3 text-sm" required value={form.data.case_id} onChange={set("case_id")}>
                            <option value="">{cases.length ? t("Choose a case") : t("No case has been sent to this laboratory.")}</option>
                            {cases.map((entry) => (
                                <option key={entry.id} value={entry.id}>
                                    {[entry.case_no, entry.work_type, entry.branch, ...(entry.billed_elsewhere ? [t("Also on another invoice")] : [])].join(" · ")}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <Field label={t("Description")} error={errors.description}>
                        <textarea name="description" dir="auto" rows={3} maxLength={2000} className="w-full rounded-md border bg-background px-3 py-2 text-sm" value={form.data.description} onChange={set("description")} />
                    </Field>
                    <Field label={t("Quantity")} error={errors.quantity}>
                        <Input name="quantity" dir="ltr" inputMode="decimal" required value={form.data.quantity} onChange={set("quantity")} />
                    </Field>
                    <Field label={t("Unit cost")} error={errors.unit_cost}>
                        <Input name="unit_cost" dir="ltr" inputMode="decimal" required value={form.data.unit_cost} onChange={set("unit_cost")} />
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
