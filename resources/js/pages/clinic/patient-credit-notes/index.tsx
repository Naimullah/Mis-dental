import { Head, router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

const states = { draft: "Draft", approved: "Approved", posted: "Posted", cancelled: "Cancelled" };
type Status = keyof typeof states;
type Note = {
    id: number;
    credit_note_no: string;
    invoice_no: string;
    patient_no: string;
    amount: string;
    currency_code: string;
    reason: string | null;
    status: Status;
    created_at: string;
    own: boolean;
};
type Props = {
    branchName: string;
    url: string;
    filters: Record<string, string>;
    can: { create: boolean; update: boolean; approve: boolean };
    notes: { data: Note[]; current_page: number; last_page: number };
    invoice: {
        id: number;
        invoice_no: string;
        patient_no: string;
        currency_code: string;
        total: string;
        available: string;
    } | null;
};
const select = "h-10 w-full rounded-md border bg-background px-3";
function values(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    return Object.fromEntries(new FormData(event.currentTarget)) as Record<string, string>;
}

export default function PatientCreditNotes({
    branchName,
    url,
    filters,
    can,
    notes,
    invoice,
}: Props) {
    const { direction, t } = useTrans();
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [editing, setEditing] = useState<number | null>(null);
    const [version, setVersion] = useState(0);
    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => {
            setBusy(true);
            setErrors([]);
        },
        onError: (messages: Record<string, string>) => setErrors(Object.values(messages)),
        onFinish: () => setBusy(false),
        onSuccess: () => {
            setEditing(null);
            setVersion((n) => n + 1);
        },
    };
    function visit(changes: Record<string, string>) {
        router.get(url, { ...filters, page: "1", ...changes }, options);
    }
    function move(row: Note, action: "approve" | "post" | "cancel", question: string) {
        if (window.confirm(t(question))) router.patch(`${url}/${row.id}/${action}`, {}, options);
    }
    function fields(amount = "", reason = "") {
        return (
            <>
                <label>
                    {t("Amount")}
                    <Input
                        required
                        name="amount"
                        dir="ltr"
                        inputMode="decimal"
                        defaultValue={amount}
                    />
                </label>
                <label>
                    {t("Reason (optional)")}
                    <Input name="reason" maxLength={500} defaultValue={reason} />
                </label>
            </>
        );
    }

    return (
        <main
            dir={direction}
            aria-busy={busy}
            className="mx-auto w-full max-w-6xl space-y-6 p-4 md:p-8"
        >
            <Head title={t("Credit notes")} />
            <header>
                <p className="text-sm text-muted-foreground">{branchName}</p>
                <h1 className="text-2xl font-semibold">{t("Credit notes")}</h1>
            </header>
            {busy && <p role="status">{t("Loading…")}</p>}
            {errors.length > 0 && (
                <ul
                    role="alert"
                    className="rounded-md border border-destructive p-3 text-destructive"
                >
                    {errors.map((error, index) => (
                        <li key={index}>{error}</li>
                    ))}
                </ul>
            )}
            {can.create && (
                <section className="space-y-4 rounded-xl border p-5">
                    <h2 className="font-semibold">{t("New credit note")}</h2>
                    <form
                        className="flex items-end gap-3"
                        onSubmit={(e) => visit(values(e))}
                    >
                        <label className="grow">
                            {t("Invoice number")}
                            <Input
                                required
                                name="invoice"
                                dir="ltr"
                                maxLength={40}
                                defaultValue={filters.invoice ?? ""}
                            />
                        </label>
                        <Button variant="outline" disabled={busy}>
                            {t("Find invoice")}
                        </Button>
                    </form>
                    {filters.invoice && !invoice && (
                        <p>{t("No invoice with this number can be credited.")}</p>
                    )}
                    {invoice && (
                        <form
                            key={`${invoice.id}-${version}`}
                            className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)_auto]"
                            onSubmit={(e) =>
                                router.post(
                                    url,
                                    { ...values(e), invoice_id: invoice.id },
                                    options,
                                )
                            }
                        >
                            <p className="sm:col-span-2 lg:col-span-3">
                                <bdi>{invoice.invoice_no}</bdi> · <bdi>{invoice.patient_no}</bdi> ·{" "}
                                {t("Invoice total")}:{" "}
                                <bdi>
                                    {invoice.total} {invoice.currency_code}
                                </bdi>{" "}
                                · {t("Can still be credited")}:{" "}
                                <bdi>
                                    {invoice.available} {invoice.currency_code}
                                </bdi>
                            </p>
                            {fields()}
                            <Button disabled={busy}>{t("Create")}</Button>
                        </form>
                    )}
                </section>
            )}
            <form
                className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4"
                onSubmit={(e) => visit(values(e))}
            >
                <label>
                    {t("Credit note, invoice or patient number")}
                    <Input name="q" maxLength={80} defaultValue={filters.q ?? ""} />
                </label>
                <label>
                    {t("Status")}
                    <select name="status" className={select} defaultValue={filters.status ?? ""}>
                        <option value="">{t("All")}</option>
                        {Object.entries(states).map(([value, label]) => (
                            <option key={value} value={value}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                </label>
                <label>
                    {t("Currency")}
                    <Input
                        name="currency"
                        dir="ltr"
                        maxLength={3}
                        placeholder="AFN"
                        defaultValue={filters.currency ?? ""}
                    />
                </label>
                <label>
                    {t("From date")}
                    <Input type="date" name="from" defaultValue={filters.from ?? ""} />
                </label>
                <label>
                    {t("To date")}
                    <Input type="date" name="to" defaultValue={filters.to ?? ""} />
                </label>
                <label>
                    {t("Sort")}
                    <select name="sort" className={select} defaultValue={filters.sort ?? "created_at"}>
                        <option value="created_at">{t("Created at")}</option>
                        <option value="credit_note_no">{t("Credit note number")}</option>
                        <option value="amount">{t("Amount")}</option>
                        <option value="status">{t("Status")}</option>
                    </select>
                </label>
                <label>
                    {t("Order")}
                    <select className={select} name="dir" defaultValue={filters.dir ?? "desc"}>
                        <option value="desc">{t("Descending")}</option>
                        <option value="asc">{t("Ascending")}</option>
                    </select>
                </label>
                <Button disabled={busy} variant="outline">
                    {t("Search")}
                </Button>
            </form>
            {notes.data.length === 0 ? (
                <p className="rounded-xl border p-8 text-center text-muted-foreground">
                    {t("No credit notes found.")}
                </p>
            ) : (
                <div className="divide-y rounded-xl border">
                    {notes.data.map((row) => {
                        const draft = row.status === "draft";
                        const approved = row.status === "approved";
                        return (
                            <article key={row.id} className="space-y-3 p-4">
                                <div className="flex flex-wrap items-center justify-between gap-4">
                                    <div>
                                        <p className="font-semibold">
                                            <bdi>{row.credit_note_no}</bdi> ·{" "}
                                            <bdi>{row.invoice_no}</bdi> · <bdi>{row.patient_no}</bdi>
                                        </p>
                                        <p className="text-sm text-muted-foreground">
                                            {t(states[row.status])} ·{" "}
                                            <time dateTime={row.created_at} dir="ltr">
                                                {new Date(row.created_at).toLocaleString()}
                                            </time>
                                        </p>
                                        {row.reason && <p className="text-sm">{row.reason}</p>}
                                    </div>
                                    <strong dir="ltr" className="tabular-nums">
                                        {row.amount} {row.currency_code}
                                    </strong>
                                    <div className="flex flex-wrap gap-2">
                                        {draft && can.update && editing !== row.id && (
                                            <Button
                                                disabled={busy}
                                                variant="outline"
                                                onClick={() => {
                                                    setEditing(row.id);
                                                    setErrors([]);
                                                }}
                                            >
                                                {t("Edit")}
                                            </Button>
                                        )}
                                        {draft && can.approve && !row.own && (
                                            <Button
                                                disabled={busy}
                                                onClick={() =>
                                                    move(row, "approve", "Approve this credit note?")
                                                }
                                            >
                                                {t("Approve")}
                                            </Button>
                                        )}
                                        {approved && can.approve && (
                                            <Button
                                                disabled={busy}
                                                onClick={() =>
                                                    move(
                                                        row,
                                                        "post",
                                                        "Post this credit note? It cannot be undone.",
                                                    )
                                                }
                                            >
                                                {t("Post")}
                                            </Button>
                                        )}
                                        {((draft && can.update) || (approved && can.approve)) && (
                                            <Button
                                                disabled={busy}
                                                variant="outline"
                                                onClick={() =>
                                                    move(row, "cancel", "Cancel this credit note?")
                                                }
                                            >
                                                {t("Cancel credit note")}
                                            </Button>
                                        )}
                                    </div>
                                </div>
                                {draft && can.update && editing === row.id && (
                                    <form
                                        className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)_auto_auto]"
                                        onSubmit={(e) =>
                                            router.put(`${url}/${row.id}`, values(e), options)
                                        }
                                    >
                                        {fields(row.amount, row.reason ?? "")}
                                        <Button disabled={busy}>{t("Save changes")}</Button>
                                        <Button
                                            type="button"
                                            disabled={busy}
                                            variant="outline"
                                            onClick={() => {
                                                setEditing(null);
                                                setErrors([]);
                                            }}
                                        >
                                            {t("Close")}
                                        </Button>
                                    </form>
                                )}
                            </article>
                        );
                    })}
                </div>
            )}
            {notes.last_page > 1 && (
                <nav className="flex items-center justify-center gap-3" aria-label={t("Pagination")}>
                    <Button
                        variant="outline"
                        disabled={busy || notes.current_page <= 1}
                        onClick={() => visit({ page: String(notes.current_page - 1) })}
                    >
                        {t("Previous")}
                    </Button>
                    <span dir="ltr">
                        {notes.current_page} / {notes.last_page}
                    </span>
                    <Button
                        variant="outline"
                        disabled={busy || notes.current_page >= notes.last_page}
                        onClick={() => visit({ page: String(notes.current_page + 1) })}
                    >
                        {t("Next")}
                    </Button>
                </nav>
            )}
        </main>
    );
}
