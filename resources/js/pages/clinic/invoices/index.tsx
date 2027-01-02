import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import Heading from "@/components/heading";
import InvoiceDiscounts from "@/components/invoice-discounts";
import type { InvoiceDiscountsProps } from "@/components/invoice-discounts";
import InputError from "@/components/input-error";
import InvoiceLines from "@/components/invoice-lines";
import type { InvoiceLinesProps } from "@/components/invoice-lines";
import ModuleTable from "@/components/module-table";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type PatientRef = { id: number; patient_no: string; first_name: string; last_name: string | null };

export type InvoiceRow = {
    id: number;
    patient: PatientRef;
    invoice_no: string | null;
    issue_date: string | null;
    due_date: string | null;
    currency_code: string;
    status: string;
    grand_total_snapshot: string;
};

export type InvoiceDetail = InvoiceRow & {
    subtotal_snapshot: string;
    discount_total_snapshot: string;
    tax_total_snapshot: string;
    notes: string | null;
    events: {
        id: number;
        from_status: string | null;
        to_status: string;
        occurred_at: string;
        reason: string | null;
    }[];
};

type Props = {
    branch: { id: number; name: string; currency_code: string | null };
    invoices: Paginated<InvoiceRow>;
    filters: {
        q?: string;
        status?: string;
        currency_code?: string;
        from?: string;
        to?: string;
        sort?: string;
        dir?: string;
        per_page?: number;
    };
    statuses: string[];
    currencies: string[];
    minorUnits: Record<string, number>;
    selected: InvoiceDetail | null;
    patients: { id: number; patient_no: string; name: string }[];
    patientQuery: string;
    canCreate: boolean;
    abilities: Record<"create" | "update" | "issue" | "void", boolean>;
    base: string;
} & Partial<
    Pick<InvoiceLinesProps, "lines" | "lineQuery" | "procedures" | "taxCodes" | "toothOptions" | "toothAbilities"> & {
        lineAbilities: InvoiceLinesProps["abilities"];
        discounts: InvoiceDiscountsProps["discounts"];
        discountAbilities: InvoiceDiscountsProps["abilities"];
        linesLocked: boolean;
    }
>;

type Editor = { mode: "create" } | { mode: "edit"; invoice: InvoiceDetail };

const STATUS_LABELS: Record<string, string> = {
    draft: "Draft",
    issued: "Issued",
    partly_paid: "Partly paid",
    paid: "Paid",
    void: "Void",
    credited: "Credited",
};

/** Calendar dates arrive as a date or a midnight timestamp; only the day is shown, never shifted by a time zone. */
const day = (value: string | null) => value?.slice(0, 10) ?? "";

const patientName = (patient: PatientRef) =>
    `${patient.first_name} ${patient.last_name ?? ""}`.trim();

/**
 * Invoices of one branch. A draft takes a patient, currency, due date and notes; totals come from invoice lines, so
 * they are never typed here. Each state change has its own button. Nothing is deleted, printed or exported. Names and
 * notes are shown as entered (dir="auto"); numbers, codes and dates stay left to right.
 */
export default function Invoices({
    branch,
    invoices,
    filters,
    statuses,
    currencies,
    minorUnits,
    selected,
    patients,
    patientQuery,
    canCreate,
    abilities,
    base,
    lines = null,
    lineQuery = "",
    procedures = [],
    taxCodes = [],
    lineAbilities,
    toothOptions,
    toothAbilities,
    discounts = null,
    discountAbilities,
    linesLocked = false,
}: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Editor | null>(null);
    const [voiding, setVoiding] = useState<number | null>(null);
    const [reason, setReason] = useState("");
    const [term, setTerm] = useState(patientQuery);
    const [loading, setLoading] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const form = useForm({ patient_id: "", currency_code: "", due_date: "", notes: "" });
    const select = "rounded border bg-background p-2";
    const statusLabel = (status: string) => t(STATUS_LABELS[status] ?? status);
    const money = (value: string, currency: string) =>
        `${Number(value).toFixed(minorUnits[currency] ?? 2)} ${currency}`;
    const defaultCurrency =
        branch.currency_code && currencies.includes(branch.currency_code)
            ? branch.currency_code
            : (currencies[0] ?? "");
    const current = () =>
        Object.fromEntries(
            Object.entries({ ...filters, page: invoices.current_page }).filter(
                ([, value]) => value !== undefined && value !== "",
            ),
        ) as Record<string, string | number>;

    function visit(query: Record<string, string | number | undefined>) {
        router.get(base, query, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    }

    function search(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(event.currentTarget).entries()) as Record<
            string,
            string
        >;
        visit(Object.fromEntries(Object.entries(values).filter(([, value]) => value !== "")));
    }

    function findPatients() {
        router.reload({ only: ["patients", "patientQuery"], data: { patient_q: term } });
    }

    function open(next: Editor) {
        form.clearErrors();
        setErrors({});
        setVoiding(null);
        const invoice = next.mode === "edit" ? next.invoice : null;
        form.setData({
            patient_id: "",
            currency_code: invoice?.currency_code ?? defaultCurrency,
            due_date: day(invoice?.due_date ?? null),
            notes: invoice?.notes ?? "",
        });
        setEditor(next);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => setEditor(null) };

        if (editor?.mode === "edit") {
            // Patient and currency are fixed after creation, so they are never sent on update.
            form.transform(
                (data) => ({ due_date: data.due_date, notes: data.notes }) as typeof data,
            );
            form.put(`${base}/${editor.invoice.id}`, options);
        } else {
            form.transform((data) => data);
            form.post(base, options);
        }
    }

    const actionOptions = {
        preserveScroll: true,
        onStart: () => {
            setErrors({});
            setLoading(true);
        },
        onError: (failed: Record<string, string>) => setErrors(failed),
        onFinish: () => setLoading(false),
    };

    function issue(invoice: InvoiceDetail) {
        if (window.confirm(t("Issue this invoice? It cannot be edited afterwards."))) {
            router.post(`${base}/${invoice.id}/issue`, {}, actionOptions);
        }
    }

    function voidInvoice(event: FormEvent, invoice: InvoiceDetail) {
        event.preventDefault();
        router.patch(
            `${base}/${invoice.id}/void`,
            { reason },
            { ...actionOptions, onSuccess: () => setVoiding(null) },
        );
    }

    const formErrors = form.errors as Record<string, string | undefined>;
    const draft = selected?.status === "draft";

    return (
        <main className="module-index" dir={direction} aria-busy={loading}>
            <Head title={t("Invoices")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Invoices")} description={branch.name} />
                {canCreate && editor === null && (
                    <Button onClick={() => open({ mode: "create" })}>{t("New invoice")}</Button>
                )}
            </div>
            {abilities.create && !canCreate && (
                <p className="text-sm text-muted-foreground">
                    {t("This branch has no registered legal entity for invoices.")}
                </p>
            )}

            {editor !== null && (
                <form
                    onSubmit={save}
                    className="space-y-3 rounded border p-3"
                    aria-busy={form.processing}
                    autoComplete="off"
                >
                    {editor.mode === "create" && (
                        <>
                            <div className="flex flex-wrap items-end gap-2">
                                <label className="grid gap-1">
                                    {t("Find patient")}
                                    <Input
                                        name="patient_q"
                                        dir="auto"
                                        maxLength={100}
                                        placeholder={t("Patient number or name")}
                                        value={term}
                                        onChange={(event) => setTerm(event.target.value)}
                                        onKeyDown={(event) => {
                                            if (event.key === "Enter") {
                                                event.preventDefault();
                                                findPatients();
                                            }
                                        }}
                                    />
                                </label>
                                <Button type="button" variant="outline" onClick={findPatients}>
                                    {t("Search")}
                                </Button>
                            </div>
                            <label className="grid gap-1">
                                {t("Patient")}
                                <select
                                    name="patient_id"
                                    className={select}
                                    value={form.data.patient_id}
                                    onChange={(event) =>
                                        form.setData("patient_id", event.target.value)
                                    }
                                >
                                    <option value="">{t("Select a patient")}</option>
                                    {patients.map((patient) => (
                                        <option key={patient.id} value={patient.id}>
                                            {`${patient.patient_no} — ${patient.name}`}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={formErrors.patient_id} />
                            </label>
                            <label className="grid gap-1">
                                {t("Currency")}
                                <select
                                    name="currency_code"
                                    className={select}
                                    dir="ltr"
                                    value={form.data.currency_code}
                                    onChange={(event) =>
                                        form.setData("currency_code", event.target.value)
                                    }
                                >
                                    {currencies.map((code) => (
                                        <option key={code} value={code}>
                                            {code}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={formErrors.currency_code} />
                            </label>
                        </>
                    )}
                    <label className="grid gap-1">
                        {t("Due date")}
                        <Input
                            type="date"
                            name="due_date"
                            dir="ltr"
                            value={form.data.due_date}
                            onChange={(event) => form.setData("due_date", event.target.value)}
                        />
                        <InputError message={formErrors.due_date} />
                    </label>
                    <label className="grid gap-1">
                        {t("Notes")}
                        <textarea
                            name="notes"
                            className={select}
                            dir="auto"
                            rows={3}
                            maxLength={8000}
                            value={form.data.notes}
                            onChange={(event) => form.setData("notes", event.target.value)}
                        />
                        <InputError message={formErrors.notes} />
                    </label>
                    <InputError message={formErrors.invoice ?? formErrors.request} />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {editor.mode === "edit" ? t("Update") : t("Save draft")}
                        </Button>
                        <Button type="button" variant="outline" onClick={() => setEditor(null)}>
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}

            {selected && (
                <section className="space-y-3 rounded border p-3" aria-label={t("Invoice details")}>
                    <h2 className="font-semibold">
                        {selected.invoice_no ? (
                            <bdi dir="ltr">{selected.invoice_no}</bdi>
                        ) : (
                            t("Draft without a number")
                        )}
                        {" · "}
                        {statusLabel(selected.status)}
                    </h2>
                    <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1">
                        <dt>{t("Patient")}</dt>
                        <dd>
                            <bdi dir="ltr">{selected.patient.patient_no}</bdi>{" "}
                            <bdi dir="auto">{patientName(selected.patient)}</bdi>
                        </dd>
                        <dt>{t("Issue date")}</dt>
                        <dd dir="ltr" className="text-start">
                            {day(selected.issue_date) || "—"}
                        </dd>
                        <dt>{t("Due date")}</dt>
                        <dd dir="ltr" className="text-start">
                            {day(selected.due_date) || "—"}
                        </dd>
                        {(
                            [
                                ["Subtotal", selected.subtotal_snapshot],
                                ["Discount", selected.discount_total_snapshot],
                                ["Tax", selected.tax_total_snapshot],
                                ["Total", selected.grand_total_snapshot],
                            ] as const
                        ).map(([label, value]) => (
                            <div key={label} className="contents">
                                <dt>{t(label)}</dt>
                                <dd>
                                    <bdi dir="ltr">{money(value, selected.currency_code)}</bdi>
                                </dd>
                            </div>
                        ))}
                        <dt>{t("Notes")}</dt>
                        <dd dir="auto" className="whitespace-pre-wrap">
                            {selected.notes ?? "—"}
                        </dd>
                    </dl>
                    {lineAbilities && (
                        <InvoiceLines
                            key={selected.id}
                            url={`${base}/${selected.id}/items`}
                            draft={draft && !linesLocked}
                            currency={selected.currency_code}
                            minorUnits={minorUnits[selected.currency_code] ?? 2}
                            lines={lines}
                            lineQuery={lineQuery}
                            procedures={procedures}
                            taxCodes={taxCodes}
                            abilities={lineAbilities}
                            toothOptions={toothOptions}
                            toothAbilities={toothAbilities}
                            onList={(query) => visit({ ...current(), invoice: selected.id, ...query })}
                        />
                    )}
                    {draft && linesLocked && (
                        <p className="text-sm text-muted-foreground">
                            {t("Reject, revoke or archive the invoice discount before changing lines.")}
                        </p>
                    )}
                    {discountAbilities && (
                        <InvoiceDiscounts
                            key={`discounts-${selected.id}`}
                            url={`${base}/${selected.id}/discounts`}
                            draft={draft}
                            currency={selected.currency_code}
                            minorUnits={minorUnits[selected.currency_code] ?? 2}
                            discounts={discounts}
                            abilities={discountAbilities}
                        />
                    )}
                    <h3 className="font-semibold">{t("History")}</h3>
                    <ul className="space-y-1 text-sm">
                        {selected.events.map((event) => (
                            <li key={event.id}>
                                {statusLabel(event.to_status)}{" "}
                                <bdi dir="ltr">
                                    {event.occurred_at.slice(0, 16).replace("T", " ")} UTC
                                </bdi>
                                {event.reason && (
                                    <bdi dir="auto" className="block text-muted-foreground">
                                        {event.reason}
                                    </bdi>
                                )}
                            </li>
                        ))}
                    </ul>
                    {draft && abilities.issue && Number(selected.grand_total_snapshot) <= 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t("An invoice with a zero total cannot be issued.")}
                        </p>
                    )}
                    <InputError
                        message={errors.invoice ?? errors.due_date ?? errors.patient_id ?? errors.currency_code ?? errors.request}
                    />
                    <div className="flex flex-wrap gap-2">
                        {draft && abilities.update && (
                            <Button
                                variant="outline"
                                disabled={loading}
                                onClick={() => open({ mode: "edit", invoice: selected })}
                            >
                                {t("Edit")}
                            </Button>
                        )}
                        {draft && abilities.issue && (
                            <Button
                                disabled={loading || Number(selected.grand_total_snapshot) <= 0}
                                onClick={() => issue(selected)}
                            >
                                {t("Issue invoice")}
                            </Button>
                        )}
                        {(draft || selected.status === "issued") && abilities.void && (
                            <Button
                                variant="outline"
                                disabled={loading}
                                onClick={() => {
                                    setReason("");
                                    setErrors({});
                                    setVoiding(selected.id);
                                }}
                            >
                                {t("Void invoice")}
                            </Button>
                        )}
                        <Button variant="link" disabled={loading} onClick={() => visit(current())}>
                            {t("Close")}
                        </Button>
                    </div>
                    {voiding === selected.id && (
                        <form
                            onSubmit={(event) => voidInvoice(event, selected)}
                            className="space-y-2"
                        >
                            <label className="grid gap-1">
                                {t("Reason for voiding")}
                                <Input
                                    name="reason"
                                    dir="auto"
                                    maxLength={500}
                                    value={reason}
                                    onChange={(event) => setReason(event.target.value)}
                                />
                                <InputError message={errors.reason} />
                            </label>
                            <p className="text-sm text-muted-foreground">
                                {t("A voided invoice keeps its number and cannot be restored.")}
                            </p>
                            <div className="flex gap-2">
                                <Button type="submit" variant="destructive" disabled={loading}>
                                    {t("Confirm void")}
                                </Button>
                                <Button type="button" variant="outline" onClick={() => setVoiding(null)}>
                                    {t("Cancel")}
                                </Button>
                            </div>
                        </form>
                    )}
                </section>
            )}

            <form className="flex flex-wrap items-end gap-3" onSubmit={search} role="search">
                <label className="grid gap-1">
                    {t("Search")}
                    <Input
                        name="q"
                        dir="auto"
                        maxLength={100}
                        defaultValue={filters.q ?? ""}
                        placeholder={t("Invoice number, patient number or name")}
                    />
                </label>
                <label className="grid gap-1">
                    {t("Status")}
                    <select className={select} name="status" defaultValue={filters.status ?? "all"}>
                        <option value="all">{t("All")}</option>
                        {statuses.map((status) => (
                            <option key={status} value={status}>
                                {statusLabel(status)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Currency")}
                    <select
                        className={select}
                        name="currency_code"
                        defaultValue={filters.currency_code ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {currencies.map((code) => (
                            <option key={code} value={code}>
                                {code}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Issued from")}
                    <Input type="date" name="from" dir="ltr" defaultValue={filters.from ?? ""} />
                </label>
                <label className="grid gap-1">
                    {t("Issued to")}
                    <Input type="date" name="to" dir="ltr" defaultValue={filters.to ?? ""} />
                </label>
                <label className="grid gap-1">
                    {t("Sort by")}
                    <select className={select} name="sort" defaultValue={filters.sort ?? "id"}>
                        <option value="id">{t("Date created")}</option>
                        <option value="invoice_no">{t("Invoice number")}</option>
                        <option value="issue_date">{t("Issue date")}</option>
                        <option value="due_date">{t("Due date")}</option>
                        <option value="status">{t("Status")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Order")}
                    <select className={select} name="dir" defaultValue={filters.dir ?? "desc"}>
                        <option value="asc">{t("Ascending")}</option>
                        <option value="desc">{t("Descending")}</option>
                    </select>
                </label>
                <label className="grid gap-1">
                    {t("Rows per page")}
                    <select className={select} name="per_page" defaultValue={invoices.per_page}>
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <Button type="submit" disabled={loading}>
                    {t("Search")}
                </Button>
                <Button type="button" variant="outline" disabled={loading} onClick={() => visit({})}>
                    {t("Reset")}
                </Button>
            </form>

            {loading && <p role="status">{t("Loading...")}</p>}

            {!loading && invoices.data.length === 0 ? (
                <p className="p-8 text-center text-muted-foreground">{t("No invoices found.")}</p>
            ) : (
                <ModuleTable
                    headings={[
                        t("Invoice number"),
                        t("Patient"),
                        t("Issue date"),
                        t("Due date"),
                        t("Total"),
                        t("Status"),
                        t("Actions"),
                    ]}
                >
                    {invoices.data.map((invoice) => (
                        <tr key={invoice.id}>
                            <td>
                                {invoice.invoice_no ? (
                                    <bdi dir="ltr">{invoice.invoice_no}</bdi>
                                ) : (
                                    "—"
                                )}
                            </td>
                            <td>
                                <bdi className="block" dir="auto">
                                    {patientName(invoice.patient)}
                                </bdi>
                                <bdi className="text-sm text-muted-foreground" dir="ltr">
                                    {invoice.patient.patient_no}
                                </bdi>
                            </td>
                            <td>
                                <bdi dir="ltr">{day(invoice.issue_date) || "—"}</bdi>
                            </td>
                            <td>
                                <bdi dir="ltr">{day(invoice.due_date) || "—"}</bdi>
                            </td>
                            <td>
                                <bdi dir="ltr">
                                    {money(invoice.grand_total_snapshot, invoice.currency_code)}
                                </bdi>
                            </td>
                            <td>{statusLabel(invoice.status)}</td>
                            <td>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={loading}
                                    onClick={() => {
                                        setEditor(null);
                                        setVoiding(null);
                                        setErrors({});
                                        visit({ ...current(), invoice: invoice.id });
                                    }}
                                >
                                    {t("Open")}
                                </Button>
                            </td>
                        </tr>
                    ))}
                </ModuleTable>
            )}

            <div className="module-pagination flex flex-wrap items-center gap-4">
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || invoices.current_page <= 1}
                    onClick={() => visit({ ...filters, page: invoices.current_page - 1 })}
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", {
                        page: invoices.current_page,
                        pages: invoices.last_page,
                    })}
                </span>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={loading || invoices.current_page >= invoices.last_page}
                    onClick={() => visit({ ...filters, page: invoices.current_page + 1 })}
                >
                    {t("Next")}
                </Button>
            </div>
        </main>
    );
}
