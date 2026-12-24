import { Head, router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Allocation = {
    id: number;
    receipt_no: string;
    invoice_no: string;
    invoice_status: string;
    applied_amount: string;
    currency_code: string;
    applied_at: string;
};
type Props = {
    branchName: string;
    url: string;
    filters: Record<string, string>;
    can: { create: boolean; update: boolean };
    allocations: { data: Allocation[]; current_page: number; last_page: number };
    payments: { id: number; receipt_no: string; currency_code: string; remaining: string }[];
    invoices: { id: number; invoice_no: string; remaining: string }[];
};
const select = "h-10 w-full rounded-md border bg-background px-3";
function values(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    return Object.fromEntries(new FormData(event.currentTarget)) as Record<string, string>;
}

export default function PaymentAllocations({
    branchName,
    url,
    filters,
    can,
    allocations,
    payments,
    invoices,
}: Props) {
    const { direction, t } = useTrans();
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [editing, setEditing] = useState<number | null>(null);
    const [version, setVersion] = useState(0);
    const payment = payments.find((row) => String(row.id) === String(filters.payment));
    const options = {
        preserveScroll: true,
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
        router.get(url, { ...filters, page: "1", ...changes }, { ...options, preserveState: true });
    }
    function amount(value = "") {
        return (
            <label>
                {t("Applied amount")}
                <Input
                    required
                    name="applied_amount"
                    dir="ltr"
                    inputMode="decimal"
                    defaultValue={value}
                />
            </label>
        );
    }

    return (
        <main
            dir={direction}
            aria-busy={busy}
            className="mx-auto w-full max-w-6xl space-y-6 p-4 md:p-8"
        >
            <Head title={t("Payment allocations")} />
            <header>
                <p className="text-sm text-muted-foreground">{branchName}</p>
                <h1 className="text-2xl font-semibold">{t("Payment allocations")}</h1>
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
                    <h2 className="font-semibold">{t("Apply a payment")}</h2>
                    <form
                        className="flex items-end gap-3"
                        onSubmit={(e) => visit({ ...values(e), payment: "", invoice: "" })}
                    >
                        <label className="grow">
                            {t("Find a posted receipt")}
                            <Input
                                name="receipt"
                                maxLength={40}
                                defaultValue={filters.receipt ?? ""}
                            />
                        </label>
                        <Button variant="outline" disabled={busy}>
                            {t("Search")}
                        </Button>
                    </form>
                    <label className="block">
                        {t("Receipt and available amount")}
                        <select
                            className={select}
                            disabled={busy}
                            value={payment?.id ?? ""}
                            onChange={(e) => visit({ payment: e.target.value, invoice: "" })}
                        >
                            <option value="">{t("Select a receipt")}</option>
                            {payments.map((p) => (
                                <option key={p.id} value={p.id} dir="ltr">
                                    {p.receipt_no} · {p.remaining} {p.currency_code}
                                </option>
                            ))}
                        </select>
                    </label>
                    {!payments.length && <p>{t("No available receipts found.")}</p>}
                    {payment && (
                        <>
                            <form
                                key={payment.id}
                                className="flex items-end gap-3"
                                onSubmit={(e) => visit(values(e))}
                            >
                                <label className="grow">
                                    {t("Find a matching invoice")}
                                    <Input
                                        name="invoice"
                                        maxLength={40}
                                        defaultValue={filters.invoice ?? ""}
                                    />
                                </label>
                                <Button disabled={busy} variant="outline">
                                    {t("Search")}
                                </Button>
                            </form>
                            {invoices.length ? (
                                <form
                                    key={version}
                                    className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto]"
                                    onSubmit={(e) =>
                                        router.post(
                                            url,
                                            { ...values(e), payment_id: payment.id },
                                            options,
                                        )
                                    }
                                >
                                    <label>
                                        {t("Invoice and balance")}
                                        <select
                                            required
                                            name="invoice_id"
                                            className={select}
                                            defaultValue=""
                                        >
                                            <option value="">{t("Select an invoice")}</option>
                                            {invoices.map((i) => (
                                                <option key={i.id} value={i.id} dir="ltr">
                                                    {i.invoice_no} · {i.remaining}{" "}
                                                    {payment.currency_code}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                    {amount()}
                                    <Button disabled={busy}>{t("Apply payment")}</Button>
                                </form>
                            ) : (
                                <p>{t("No matching invoices found.")}</p>
                            )}
                        </>
                    )}
                </section>
            )}
            <form
                className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))_auto]"
                onSubmit={(e) => visit(values(e))}
            >
                <label>
                    {t("Receipt or invoice")}
                    <Input name="q" maxLength={80} defaultValue={filters.q ?? ""} />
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
                    {t("Sort")}
                    <select
                        name="sort"
                        className={select}
                        defaultValue={filters.sort ?? "applied_at"}
                    >
                        <option value="applied_at">{t("Applied at")}</option>
                        <option value="applied_amount">{t("Applied amount")}</option>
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
            {allocations.data.length === 0 ? (
                <p className="rounded-xl border p-8 text-center text-muted-foreground">
                    {t("No allocations found.")}
                </p>
            ) : (
                <div className="divide-y rounded-xl border">
                    {allocations.data.map((row) => (
                        <article key={row.id} className="space-y-3 p-4">
                            <div className="flex flex-wrap items-center justify-between gap-4">
                                <div>
                                    <p className="font-semibold">
                                        <bdi>{row.receipt_no}</bdi> · <bdi>{row.invoice_no}</bdi>
                                    </p>
                                    <time
                                        className="text-sm text-muted-foreground"
                                        dateTime={row.applied_at}
                                        dir="ltr"
                                    >
                                        {new Date(row.applied_at).toLocaleString()}
                                    </time>
                                </div>
                                <strong dir="ltr" className="tabular-nums">
                                    {row.applied_amount} {row.currency_code}
                                </strong>
                                {can.update &&
                                    ["issued", "partly_paid", "paid"].includes(
                                        row.invoice_status,
                                    ) &&
                                    editing !== row.id && (
                                        <Button
                                            disabled={busy}
                                            variant="outline"
                                            onClick={() => {
                                                setEditing(row.id);
                                                setErrors([]);
                                            }}
                                        >
                                            {t("Correct amount")}
                                        </Button>
                                    )}
                            </div>
                            {can.update && editing === row.id && (
                                <form
                                    className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)_auto_auto]"
                                    onSubmit={(e) =>
                                        router.put(url + "/" + row.id, values(e), options)
                                    }
                                >
                                    {amount(row.applied_amount)}
                                    <label>
                                        {t("Correction reason")}
                                        <Input name="reason" maxLength={500} required />
                                    </label>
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
                                        {t("Cancel")}
                                    </Button>
                                </form>
                            )}
                        </article>
                    ))}
                </div>
            )}
            {allocations.last_page > 1 && (
                <nav className="flex items-center justify-between gap-3">
                    <Button
                        variant="outline"
                        disabled={busy || allocations.current_page === 1}
                        onClick={() => visit({ page: String(allocations.current_page - 1) })}
                    >
                        {t("Previous")}
                    </Button>
                    <span dir="ltr">
                        {allocations.current_page} / {allocations.last_page}
                    </span>
                    <Button
                        variant="outline"
                        disabled={busy || allocations.current_page >= allocations.last_page}
                        onClick={() => visit({ page: String(allocations.current_page + 1) })}
                    >
                        {t("Next")}
                    </Button>
                </nav>
            )}
        </main>
    );
}
