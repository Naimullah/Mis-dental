import { Head, router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Payment = {
    id: number;
    patient_id: number;
    receipt_no: string;
    amount: string;
    currency_code: string;
    payment_method: string;
    paid_at: string;
    external_reference: string | null;
    status: "pending" | "posted" | "reversed";
    reversal_reason?: string;
};
type Props = {
    branchName: string;
    url: string;
    filters: Record<string, string>;
    can: Record<string, boolean>;
    payments: { data: Payment[]; current_page: number; last_page: number };
    patients: { id: number; patient_no: string; first_name: string; last_name: string }[];
    accounts: { id: number; account_name: string; currency_code: string }[];
    methods: { code: string; english_name: string }[];
    minorUnits?: Record<string, number>;
};

/** Fields that show their own message; any other message goes in the banner. */
const FIELDS = [
    "patient_id",
    "financial_account_id",
    "payment_method",
    "amount",
    "external_reference",
    "reversal_reason",
    "idempotency_key",
];

/** A fresh key for each new payment form; randomUUID needs a secure page, so fall back for plain http. */
function newKey() {
    if (typeof crypto.randomUUID === "function") {
        return crypto.randomUUID();
    }
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) =>
        b.toString(16).padStart(2, "0"),
    ).join("");
}
const select = "h-10 w-full min-w-0 max-w-full rounded-md border bg-background px-3";
export default function PatientPayments({
    branchName,
    url,
    filters,
    can,
    payments,
    patients,
    accounts,
    methods,
    minorUnits = {},
}: Props) {
    const { t, direction } = useTrans();
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [key, setKey] = useState(newKey);
    const [active, setActive] = useState("");
    const money = (value: string, currency: string) =>
        `${Number(value).toFixed(minorUnits[currency] ?? 2)} ${currency}`;
    const banner = Object.entries(errors)
        .filter(([name]) => !FIELDS.includes(name))
        .map(([, message]) => message);
    const statuses = { pending: t("Pending"), posted: t("Posted"), reversed: t("Reversed") };
    const options = {
        onStart: () => {
            setBusy(true);
            setErrors({});
        },
        onFinish: () => setBusy(false),
        onError: (messages: Record<string, string>) => setErrors(messages),
        onSuccess: () => {
            setActive("");
            setErrors({});
        },
    };
    function values(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        return Object.fromEntries(new FormData(e.currentTarget)) as Record<string, string>;
    }
    function visit(data: Record<string, string>) {
        router.get(url, data, { ...options, preserveState: true });
    }
    function post(path: string) {
        if (window.confirm(t("Post this payment? Its details cannot be changed afterwards."))) {
            router.post(path + "/post", {}, options);
        }
    }
    function fields(row?: Payment) {
        return (
            <>
                <label className="grid min-w-0 gap-1">
                    {t("Amount")}
                    <Input
                        dir="ltr"
                        name="amount"
                        inputMode="decimal"
                        required
                        defaultValue={
                            row ? Number(row.amount).toFixed(minorUnits[row.currency_code] ?? 2) : undefined
                        }
                    />
                    <InputError message={errors.amount} />
                </label>
                <label className="grid min-w-0 gap-1">
                    {t("External reference")}
                    <Input
                        name="external_reference"
                        maxLength={40}
                        defaultValue={row?.external_reference ?? ""}
                    />
                    <InputError message={errors.external_reference} />
                </label>
            </>
        );
    }
    return (
        <main
            dir={direction}
            aria-busy={busy}
            className="module-index"
        >
            <Head title={t("Patient payments")} />
            <header>
                <p className="text-sm text-muted-foreground">{branchName}</p>
                <h1 className="text-2xl font-semibold">{t("Patient payments")}</h1>
            </header>
            {busy && <p role="status">{t("Loading…")}</p>}
            {banner.length > 0 && (
                <div
                    role="alert"
                    className="rounded border border-destructive p-3 text-destructive"
                >
                    {banner.join(" · ")}
                </div>
            )}
            {can.create && (
                <section className="min-w-0 space-y-4 rounded-xl border p-3 sm:p-5">
                    <h2 className="font-semibold">{t("New payment")}</h2>
                    <form
                        className="grid min-w-0 grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_auto]"
                        onSubmit={(e) => visit({ ...filters, ...values(e) })}
                    >
                        <Input
                            name="patient_q"
                            aria-label={t("Find patient")}
                            defaultValue={filters.patient_q}
                            placeholder={t("Find patient")}
                        />
                        <Button className="w-full sm:w-auto" variant="outline" disabled={busy}>
                            {t("Find patient")}
                        </Button>
                    </form>
                    <form
                        key={key}
                        className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-3"
                        onSubmit={(e) =>
                            router.post(
                                url,
                                { ...values(e), idempotency_key: key },
                                {
                                    ...options,
                                    onSuccess: () => {
                                        options.onSuccess();
                                        setKey(newKey());
                                    },
                                },
                            )
                        }
                    >
                        <label className="grid min-w-0 gap-1">
                            {t("Patient")}
                            <select className={select} name="patient_id" required defaultValue="">
                                <option value="">—</option>
                                {patients.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.patient_no} · {p.first_name} {p.last_name}
                                    </option>
                                ))}
                            </select>
                            <InputError message={errors.patient_id} />
                        </label>
                        <label className="grid min-w-0 gap-1">
                            {t("Financial account")}
                            <select
                                className={select}
                                name="financial_account_id"
                                required
                                defaultValue=""
                            >
                                <option value="">—</option>
                                {accounts.map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.account_name} · {a.currency_code}
                                    </option>
                                ))}
                            </select>
                            <InputError message={errors.financial_account_id} />
                        </label>
                        <label className="grid min-w-0 gap-1">
                            {t("Payment method")}
                            <select
                                className={select}
                                name="payment_method"
                                required
                                defaultValue=""
                            >
                                <option value="">—</option>
                                {methods.map((m) => (
                                    <option key={m.code} value={m.code}>
                                        {m.english_name}
                                    </option>
                                ))}
                            </select>
                            <InputError message={errors.payment_method} />
                        </label>
                        {fields()}
                        <Button className="w-full sm:w-auto" disabled={busy}>
                            {t("Create payment")}
                        </Button>
                    </form>
                </section>
            )}
            <form
                className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))_auto]"
                onSubmit={(e) => visit(values(e))}
            >
                <Input
                    className="min-w-0"
                    name="q"
                    defaultValue={filters.q}
                    aria-label={t("Receipt or reference")}
                    placeholder={t("Receipt or reference")}
                />
                <select
                    className={select}
                    name="status"
                    aria-label={t("Status")}
                    defaultValue={filters.status}
                >
                    <option value="">{t("All statuses")}</option>
                    {Object.entries(statuses).map(([v, label]) => (
                        <option key={v} value={v}>
                            {label}
                        </option>
                    ))}
                </select>
                <select
                    className={select}
                    name="sort"
                    aria-label={t("Sort")}
                    defaultValue={filters.sort}
                >
                    <option value="paid_at">{t("Paid at")}</option>
                    <option value="receipt_no">{t("Receipt")}</option>
                    <option value="amount">{t("Amount")}</option>
                </select>
                <select
                    className={select}
                    name="dir"
                    aria-label={t("Order")}
                    defaultValue={filters.dir}
                >
                    <option value="desc">{t("Descending")}</option>
                    <option value="asc">{t("Ascending")}</option>
                </select>
                <Button className="w-full sm:w-auto" disabled={busy}>
                    {t("Search")}
                </Button>
            </form>
            {!payments.data.length && (
                <p className="rounded-xl border p-8 text-center">{t("No payments found.")}</p>
            )}
            {payments.data.map((row) => {
                const path = url + "/" + row.id;
                return (
                    <article key={row.id} className="min-w-0 space-y-3 rounded-xl border p-4">
                        <div className="flex min-w-0 flex-wrap items-center justify-between gap-3">
                            <div className="min-w-0">
                                <strong>
                                    <bdi>{row.receipt_no}</bdi>
                                </strong>{" "}
                                · {statuses[row.status]}
                                <p className="text-sm text-muted-foreground">
                                    {t("Patient")} #{row.patient_id} · <bdi>{row.paid_at} UTC</bdi>
                                </p>
                            </div>
                            <div className="min-w-0">
                                <strong dir="ltr">
                                    {money(row.amount, row.currency_code)}
                                </strong>
                                <p>
                                    <bdi dir="auto" className="break-all">
                                        {row.payment_method} {row.external_reference}
                                    </bdi>
                                </p>
                            </div>
                            <div className="flex min-w-0 flex-wrap gap-2">
                                {row.status === "pending" && can.update && (
                                    <Button
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() => setActive("edit" + row.id)}
                                    >
                                        {t("Edit")}
                                    </Button>
                                )}
                                {row.status === "pending" && can.post && (
                                    <Button
                                        disabled={busy}
                                        onClick={() => post(path)}
                                    >
                                        {t("Post payment")}
                                    </Button>
                                )}
                                {row.status === "posted" && can.reverse && (
                                    <Button
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() => setActive("reverse" + row.id)}
                                    >
                                        {t("Reverse payment")}
                                    </Button>
                                )}
                            </div>
                        </div>
                        {row.reversal_reason && (
                            <p className="break-words">
                                {t("Reversal reason")} · {row.reversal_reason}
                            </p>
                        )}
                        {active === "edit" + row.id && (
                            <form
                                className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4"
                                onSubmit={(e) => router.put(path, values(e), options)}
                            >
                                {fields(row)}
                                <Button className="w-full sm:w-auto" disabled={busy}>
                                    {t("Save changes")}
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="w-full sm:w-auto"
                                    onClick={() => setActive("")}
                                >
                                    {t("Cancel")}
                                </Button>
                            </form>
                        )}
                        {active === "reverse" + row.id && (
                            <form
                                className="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_auto_auto]"
                                onSubmit={(e) =>
                                    router.patch(path + "/reverse", values(e), options)
                                }
                            >
                                <label className="grid min-w-0 gap-1">
                                    {t("Reversal reason")}
                                    <Input
                                        autoComplete="off"
                                        name="reversal_reason"
                                        maxLength={2000}
                                        required
                                    />
                                    <InputError message={errors.reversal_reason} />
                                </label>
                                <Button
                                    className="w-full sm:w-auto"
                                    variant="destructive"
                                    disabled={busy}
                                >
                                    {t("Confirm reversal")}
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="w-full sm:w-auto"
                                    onClick={() => setActive("")}
                                >
                                    {t("Cancel")}
                                </Button>
                            </form>
                        )}
                    </article>
                );
            })}
            <footer className="flex flex-wrap items-center justify-between gap-2">
                <Button
                    variant="outline"
                    disabled={busy || payments.current_page === 1}
                    onClick={() => visit({ ...filters, page: String(payments.current_page - 1) })}
                >
                    {t("Previous")}
                </Button>
                <bdi>
                    {payments.current_page} / {payments.last_page}
                </bdi>
                <Button
                    variant="outline"
                    disabled={busy || payments.current_page >= payments.last_page}
                    onClick={() => visit({ ...filters, page: String(payments.current_page + 1) })}
                >
                    {t("Next")}
                </Button>
            </footer>
        </main>
    );
}
