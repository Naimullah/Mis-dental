import { Head, router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

const states = { requested: "Requested", approved: "Approved", paid: "Paid", rejected: "Rejected" };
type Status = keyof typeof states;
type Refund = {
    id: number;
    refund_no: string;
    receipt_no: string;
    patient_no: string;
    invoice_no: string | null;
    financial_account_id: number;
    account_code: string;
    amount: string;
    currency_code: string;
    reason: string;
    status: Status;
    created_at: string;
    own: boolean;
};
type Account = { id: number; code: string; name: string; currency_code: string };
type Props = {
    branchName: string;
    url: string;
    filters: Record<string, string>;
    can: { create: boolean; update: boolean; approve: boolean; pay: boolean };
    accounts: Account[];
    refunds: { data: Refund[]; current_page: number; last_page: number };
    payment: {
        id: number;
        receipt_no: string;
        patient_no: string;
        currency_code: string;
        amount: string;
        financial_account_id: number;
        free: string;
        invoices: { id: number; invoice_no: string; available: string }[];
    } | null;
};
const select = "h-10 w-full rounded-md border bg-background px-3";
function values(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    return Object.fromEntries(new FormData(event.currentTarget)) as Record<string, string>;
}
/** A fresh key for each new refund form; randomUUID needs a secure page, so fall back for plain http. */
function newKey() {
    if (typeof crypto.randomUUID === "function") {
        return crypto.randomUUID();
    }
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) =>
        b.toString(16).padStart(2, "0"),
    ).join("");
}

export default function PatientRefunds({
    branchName,
    url,
    filters,
    can,
    accounts,
    refunds,
    payment,
}: Props) {
    const { direction, t } = useTrans();
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [editing, setEditing] = useState<number | null>(null);
    const [key, setKey] = useState(newKey);
    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => {
            setBusy(true);
            setErrors([]);
        },
        onError: (messages: Record<string, string>) => setErrors(Object.values(messages)),
        onFinish: () => setBusy(false),
        onSuccess: () => setEditing(null),
    };
    function visit(changes: Record<string, string>) {
        router.get(url, { ...filters, page: "1", ...changes }, options);
    }
    function move(row: Refund, action: "approve" | "reject" | "pay", question: string) {
        if (window.confirm(t(question))) router.patch(`${url}/${row.id}/${action}`, {}, options);
    }
    function fields(currency: string, account: number, amount = "", reason = "") {
        return (
            <>
                <label>
                    {t("Paid from")}
                    <select
                        required
                        name="financial_account_id"
                        className={select}
                        defaultValue={account}
                    >
                        {accounts
                            .filter((item) => item.currency_code === currency)
                            .map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.code} · {item.name}
                                </option>
                            ))}
                    </select>
                </label>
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
                    {t("Reason")}
                    <Input required name="reason" maxLength={500} defaultValue={reason} />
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
            <Head title={t("Patient refunds")} />
            <header>
                <p className="text-sm text-muted-foreground">{branchName}</p>
                <h1 className="text-2xl font-semibold">{t("Patient refunds")}</h1>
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
                    <h2 className="font-semibold">{t("New refund")}</h2>
                    <form className="flex items-end gap-3" onSubmit={(e) => visit(values(e))}>
                        <label className="grow">
                            {t("Receipt number")}
                            <Input
                                required
                                name="receipt"
                                dir="ltr"
                                maxLength={40}
                                defaultValue={filters.receipt ?? ""}
                            />
                        </label>
                        <Button variant="outline" disabled={busy}>
                            {t("Find receipt")}
                        </Button>
                    </form>
                    {filters.receipt && !payment && (
                        <p>{t("No posted payment with this receipt number.")}</p>
                    )}
                    {payment && (
                        <form
                            key={`${payment.id}-${key}`}
                            className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-3"
                            onSubmit={(e) => {
                                const data = values(e);
                                router.post(
                                    url,
                                    {
                                        ...data,
                                        invoice_id: data.invoice_id || null,
                                        payment_id: payment.id,
                                        idempotency_key: key,
                                    },
                                    {
                                        ...options,
                                        onSuccess: () => {
                                            options.onSuccess();
                                            setKey(newKey());
                                        },
                                    },
                                );
                            }}
                        >
                            <p className="sm:col-span-2 lg:col-span-3">
                                <bdi>{payment.receipt_no}</bdi> · <bdi>{payment.patient_no}</bdi> ·{" "}
                                {t("Payment amount")}:{" "}
                                <bdi>
                                    {payment.amount} {payment.currency_code}
                                </bdi>
                            </p>
                            <label className="sm:col-span-2 lg:col-span-3">
                                {t("Money to refund")}
                                <select name="invoice_id" className={select}>
                                    <option value="">
                                        {t("Unallocated money")}: {payment.free}{" "}
                                        {payment.currency_code}
                                    </option>
                                    {payment.invoices.map((item) => (
                                        <option key={item.id} value={item.id}>
                                            {t("Credit on invoice")} {item.invoice_no}:{" "}
                                            {item.available} {payment.currency_code}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            {fields(payment.currency_code, payment.financial_account_id)}
                            <Button disabled={busy}>{t("Request refund")}</Button>
                        </form>
                    )}
                </section>
            )}
            <form
                className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4"
                onSubmit={(e) => visit(values(e))}
            >
                <label>
                    {t("Refund, receipt or patient number")}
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
                        <option value="refund_no">{t("Refund number")}</option>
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
            {refunds.data.length === 0 ? (
                <p className="rounded-xl border p-8 text-center text-muted-foreground">
                    {t("No refunds found.")}
                </p>
            ) : (
                <div className="divide-y rounded-xl border">
                    {refunds.data.map((row) => {
                        const requested = row.status === "requested";
                        const approved = row.status === "approved";
                        const rejectable =
                            (requested && (can.approve || (row.own && can.update))) ||
                            (approved && can.approve);
                        return (
                            <article key={row.id} className="space-y-3 p-4">
                                <div className="flex flex-wrap items-center justify-between gap-4">
                                    <div>
                                        <p className="font-semibold">
                                            <bdi>{row.refund_no}</bdi> · <bdi>{row.receipt_no}</bdi>{" "}
                                            · <bdi>{row.patient_no}</bdi>
                                            {row.invoice_no && (
                                                <>
                                                    {" "}
                                                    · <bdi>{row.invoice_no}</bdi>
                                                </>
                                            )}
                                        </p>
                                        <p className="text-sm text-muted-foreground">
                                            {t(states[row.status])} · <bdi>{row.account_code}</bdi> ·{" "}
                                            <time dateTime={row.created_at} dir="ltr">
                                                {new Date(row.created_at).toLocaleString()}
                                            </time>
                                        </p>
                                        <p className="text-sm">{row.reason}</p>
                                    </div>
                                    <strong dir="ltr" className="tabular-nums">
                                        {row.amount} {row.currency_code}
                                    </strong>
                                    <div className="flex flex-wrap gap-2">
                                        {requested && can.update && editing !== row.id && (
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
                                        {requested && can.approve && !row.own && (
                                            <Button
                                                disabled={busy}
                                                onClick={() =>
                                                    move(row, "approve", "Approve this refund?")
                                                }
                                            >
                                                {t("Approve")}
                                            </Button>
                                        )}
                                        {approved && can.pay && (
                                            <Button
                                                disabled={busy}
                                                onClick={() =>
                                                    move(
                                                        row,
                                                        "pay",
                                                        "Pay this refund? It cannot be undone.",
                                                    )
                                                }
                                            >
                                                {t("Pay")}
                                            </Button>
                                        )}
                                        {rejectable && (
                                            <Button
                                                disabled={busy}
                                                variant="outline"
                                                onClick={() =>
                                                    move(row, "reject", "Reject this refund?")
                                                }
                                            >
                                                {t("Reject")}
                                            </Button>
                                        )}
                                    </div>
                                </div>
                                {requested && can.update && editing === row.id && (
                                    <form
                                        className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[repeat(3,minmax(0,1fr))_auto_auto]"
                                        onSubmit={(e) =>
                                            router.put(`${url}/${row.id}`, values(e), options)
                                        }
                                    >
                                        {fields(
                                            row.currency_code,
                                            row.financial_account_id,
                                            row.amount,
                                            row.reason,
                                        )}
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
            {refunds.last_page > 1 && (
                <nav className="flex items-center justify-center gap-3" aria-label={t("Pagination")}>
                    <Button
                        variant="outline"
                        disabled={busy || refunds.current_page <= 1}
                        onClick={() => visit({ page: String(refunds.current_page - 1) })}
                    >
                        {t("Previous")}
                    </Button>
                    <span dir="ltr">
                        {refunds.current_page} / {refunds.last_page}
                    </span>
                    <Button
                        variant="outline"
                        disabled={busy || refunds.current_page >= refunds.last_page}
                        onClick={() => visit({ page: String(refunds.current_page + 1) })}
                    >
                        {t("Next")}
                    </Button>
                </nav>
            )}
        </main>
    );
}
