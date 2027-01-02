import { Head, router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { useTrans } from "@/lib/i18n";

const states = { accrued: "Accrued", approved: "Approved", paid: "Paid", reversed: "Reversed" };
const actions = { approve: "Approve", pay: "Mark paid", reverse: "Reverse" };
const bases = {
    gross_collected: "Gross collected",
    net_collected: "Net collected",
    service_fee: "Service fee",
};
const selectStyle = "h-9 w-full min-w-0 rounded-md border bg-background px-2 text-sm";
type Action = keyof typeof actions;
type Entry = {
    id: number;
    accrued_on: string;
    first_name: string;
    last_name: string;
    invoice_no: string;
    receipt_no: string;
    procedure_id: number | null;
    contract_id: number;
    payment_allocation_id: number;
    basis_amount: string;
    rate_percent: string;
    earned_amount: string;
    currency_code: string;
    status: keyof typeof states;
};
type Props = {
    url: string;
    branchName: string;
    filters: { q?: string; status?: string; sort?: string; dir?: string; source?: string };
    can: Record<"view" | "create" | "update" | Action, boolean>;
    entries: { data: Entry[]; current_page: number; last_page: number };
    allocations: {
        id: number;
        invoice_no: string;
        receipt_no: string;
        amount: string;
        currency_code: string;
        replaces_id: number | null;
        contract_id: number | null;
    }[];
    contracts: {
        id: number;
        first_name: string;
        last_name: string;
        rate: string;
        currency_code: string;
        commission_basis: keyof typeof bases;
        effective_from: string;
        effective_to: string | null;
    }[];
};

export default function DoctorCommissions({
    url,
    branchName,
    filters,
    can,
    entries,
    allocations,
    contracts,
}: Props) {
    const { t, direction } = useTrans();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [pending, setPending] = useState<{ entry: Entry; action: Action } | null>(null);
    const [selected, setSelected] = useState("");
    const allocation = allocations.find((a) => String(a.id) === selected);
    const title = t("Doctor commissions");
    const options = {
        preserveScroll: true,
        onStart: () => {
            setBusy(true);
            setError("");
        },
        onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? ""),
        onSuccess: () => {
            setPending(null);
            setSelected("");
        },
        onFinish: () => setBusy(false),
    };
    const visit = (changes: Partial<Props["filters"]> & { page?: number }) =>
        router.get(url, { ...filters, ...changes }, options);
    const accrue = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!allocation?.contract_id) return;
        const data = new FormData(event.currentTarget);
        router.post(
            url + "/accrue",
            {
                contract_id: String(data.get("contract_id")),
                payment_allocation_id: allocation.id,
                replaces_id: allocation.replaces_id,
            },
            options,
        );
    };
    const transition = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!pending) return;
        const data = new FormData(event.currentTarget);
        const body: Record<string, string> = {};
        for (const key of ["reason", "evidence"])
            if (data.has(key)) body[key] = String(data.get(key));
        router.post(url + "/" + pending.entry.id + "/" + pending.action, body, options);
    };
    const allowed = (entry: Entry): Action[] => {
        if (!can.update || entry.status === "reversed") return [];
        const list: Action[] = [];
        if (entry.status === "accrued" && can.approve) list.push("approve");
        if (entry.status === "approved" && can.pay) list.push("pay");
        if (can.reverse) list.push("reverse");
        return list;
    };
    if (!can.view)
        return (
            <main dir={direction} role="alert">
                {t("Commission access denied.")}
            </main>
        );
    return (
        <main dir={direction} aria-busy={busy} className="module-index min-w-0 space-y-5">
            <Head title={title} />
            <header>
                <p className="text-sm text-muted-foreground">
                    <bdi>{branchName}</bdi>
                </p>
                <h1 className="text-2xl font-semibold">{title}</h1>
            </header>
            {busy && <p role="status">{t("Loading…")}</p>}
            {error && !pending && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
            {can.create && (
                <section className="space-y-3 rounded-xl border p-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="font-semibold">{t("Accrue commission")}</h2>
                        <form
                            className="flex min-w-0 gap-2"
                            onSubmit={(event) => {
                                event.preventDefault();
                                visit({
                                    source: String(
                                        new FormData(event.currentTarget).get("source") ?? "",
                                    ),
                                });
                            }}
                        >
                            <Input
                                name="source"
                                type="search"
                                dir="auto"
                                maxLength={80}
                                defaultValue={filters.source ?? ""}
                                aria-label={t("Invoice or receipt")}
                                placeholder={t("Invoice or receipt")}
                            />
                            <Button disabled={busy} variant="outline">
                                {t("Find allocation")}
                            </Button>
                        </form>
                    </div>
                    {allocations.some((a) => !a.contract_id) && (
                        <details open className="text-sm">
                            <summary>{t("Charge requires commission review.")}</summary>
                            <ul>
                                {allocations.filter((a) => !a.contract_id).map((a) => (
                                    <li key={a.id}><bdi>#{a.id} · {a.invoice_no} / {a.receipt_no}</bdi></li>
                                ))}
                            </ul>
                        </details>
                    )}
                    {!allocations.some((a) => a.contract_id) ? (
                        <p className="text-muted-foreground text-sm">
                            {t("An available allocation and an approved contract are required.")}
                        </p>
                    ) : (
                        <form
                            onSubmit={accrue}
                            className="grid items-end gap-3 md:grid-cols-[1fr_1fr_auto]"
                        >
                            <label className="grid min-w-0 gap-1 text-sm">
                                {t("Payment allocation")}
                                <select
                                    name="payment_allocation_id"
                                    className={selectStyle}
                                    value={selected}
                                    required
                                    onChange={(e) => setSelected(e.target.value)}
                                >
                                    <option value="">{t("Choose an allocation")}</option>
                                    {allocations.filter((a) => a.contract_id).map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {/* Keeps numbers in order inside a right-to-left list. */}
                                            {`\u2066#${a.id} · ${a.invoice_no} / ${a.receipt_no} · ${a.amount} ${a.currency_code}\u2069`}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="grid min-w-0 gap-1 text-sm">
                                {t("Dentist and contract")}
                                <select
                                    key={selected}
                                    name="contract_id"
                                    required
                                    defaultValue=""
                                    className={selectStyle}
                                >
                                    <option value="">{t("Choose a contract")}</option>
                                    {contracts
                                        .filter(
                                            (c) =>
                                                allocation?.contract_id === c.id,
                                        )
                                        .map((c) => (
                                            <option value={c.id} key={c.id}>
                                                {c.first_name} {c.last_name} · #{c.id} · {c.rate}% ·{" "}
                                                {t(bases[c.commission_basis])} · {c.effective_from}{" "}
                                                – {c.effective_to ?? "…"}
                                            </option>
                                        ))}
                                </select>
                            </label>
                            <Button disabled={busy || !allocation?.contract_id}>
                                {allocation?.replaces_id ? t("Accrue replacement") : t("Accrue")}
                            </Button>
                            {allocation?.replaces_id && (
                                <p className="md:col-span-3 text-sm text-muted-foreground">
                                    {t("Replaces reversed entry")} <bdi dir="ltr">#{allocation.replaces_id}</bdi>
                                </p>
                            )}
                        </form>
                    )}
                </section>
            )}
            <section className="space-y-3">
                <form
                    className="flex flex-wrap gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const data = new FormData(event.currentTarget);
                        visit({
                            q: String(data.get("q") ?? ""),
                            status: String(data.get("status") ?? ""),
                        });
                    }}
                >
                    <Input
                        type="search"
                        className="w-full sm:w-80"
                        name="q"
                        dir="auto"
                        maxLength={80}
                        defaultValue={filters.q ?? ""}
                        placeholder={t("Dentist, invoice or receipt")}
                        aria-label={t("Dentist, invoice or receipt")}
                    />
                    <select
                        name="status"
                        defaultValue={filters.status ?? ""}
                        aria-label={t("Status")}
                        className={selectStyle + " sm:w-44"}
                    >
                        <option value="">{t("All statuses")}</option>
                        {Object.entries(states).map(([key, label]) => (
                            <option key={key} value={key}>
                                {t(label)}
                            </option>
                        ))}
                    </select>
                    <Button variant="outline" disabled={busy}>
                        {t("Search")}
                    </Button>
                </form>
                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50">
                            <tr>
                                {(
                                    [
                                        ["accrued_on", "Accrual date"],
                                        ["", "Dentist and contract"],
                                        ["", "Invoice or receipt"],
                                        ["", "Basis and rate"],
                                        ["earned_amount", "Earned amount"],
                                        ["", "Status"],
                                        ["", "Actions"],
                                    ] as const
                                ).map(([key, label]) => {
                                    const current = (filters.sort ?? "accrued_on") === key;
                                    const desc = (filters.dir ?? "desc") === "desc";
                                    return (
                                        <th
                                            key={label}
                                            scope="col"
                                            className="whitespace-nowrap p-3 text-start"
                                            aria-sort={
                                                current
                                                    ? desc
                                                        ? "descending"
                                                        : "ascending"
                                                    : undefined
                                            }
                                        >
                                            {key ? (
                                                <button
                                                    type="button"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        visit({
                                                            sort: key,
                                                            dir: current && desc ? "asc" : "desc",
                                                        })
                                                    }
                                                >
                                                    {t(label)} {current ? (desc ? "↓" : "↑") : ""}
                                                </button>
                                            ) : (
                                                t(label)
                                            )}
                                        </th>
                                    );
                                })}
                            </tr>
                        </thead>
                        <tbody>
                            {entries.data.map((row) => (
                                <tr key={row.id} className="border-t">
                                    <td className="whitespace-nowrap p-3">
                                        <bdi>{row.accrued_on}</bdi>
                                        <p className="text-xs text-muted-foreground">
                                            <bdi dir="ltr">#{row.id}</bdi>
                                        </p>
                                    </td>
                                    <td className="p-3">
                                        <bdi>
                                            {row.first_name} {row.last_name}
                                        </bdi>
                                        <p className="text-xs text-muted-foreground">
                                            <bdi dir="ltr">#{row.contract_id}</bdi>
                                        </p>
                                    </td>
                                    <td className="p-3">
                                        <bdi dir="ltr" className="whitespace-nowrap">
                                            {row.invoice_no} / {row.receipt_no}
                                        </bdi>
                                        <p className="text-xs text-muted-foreground">
                                            {t("Payment allocation")} <bdi dir="ltr">#{row.payment_allocation_id}</bdi>
                                            {row.procedure_id && (
                                                <>
                                                    {" "}
                                                    · {t("Procedure")} <bdi dir="ltr">#{row.procedure_id}</bdi>
                                                </>
                                            )}
                                        </p>
                                    </td>
                                    <td className="p-3 tabular-nums">
                                        <bdi dir="ltr">
                                            {row.basis_amount} × {row.rate_percent}%
                                        </bdi>
                                    </td>
                                    <td className="whitespace-nowrap p-3 font-semibold tabular-nums">
                                        <bdi dir="ltr">
                                            {row.earned_amount} {row.currency_code}
                                        </bdi>
                                    </td>
                                    <td className="p-3">
                                        <span className="whitespace-nowrap rounded-full bg-muted px-2 py-1 text-xs">
                                            {t(states[row.status])}
                                        </span>
                                    </td>
                                    <td className="p-3">
                                        <div className="flex gap-2">
                                            {allowed(row).map((action) => (
                                                <Button
                                                    key={action}
                                                    type="button"
                                                    size="sm"
                                                    disabled={busy}
                                                    variant={
                                                        action === "reverse" ? "outline" : "default"
                                                    }
                                                    onClick={() => {
                                                        setError("");
                                                        setPending({ entry: row, action });
                                                    }}
                                                >
                                                    {t(actions[action])}
                                                </Button>
                                            ))}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                            {!entries.data.length && (
                                <tr>
                                    <td
                                        className="p-6 text-center text-muted-foreground"
                                        colSpan={7}
                                    >
                                        {t("No commission entries found.")}
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
                <div className="module-pagination flex items-center justify-end gap-3">
                    <Button
                        variant="outline"
                        disabled={busy || entries.current_page <= 1}
                        onClick={() => visit({ page: entries.current_page - 1 })}
                    >
                        {t("Previous")}
                    </Button>
                    <span>
                        {entries.current_page} / {entries.last_page}
                    </span>
                    <Button
                        variant="outline"
                        disabled={busy || entries.current_page >= entries.last_page}
                        onClick={() => visit({ page: entries.current_page + 1 })}
                    >
                        {t("Next")}
                    </Button>
                </div>
            </section>
            {pending && (
                <Dialog
                    open
                    onOpenChange={(open) => {
                        if (!open && !busy) {
                            setPending(null);
                            setError("");
                        }
                    }}
                >
                    <DialogContent dir={direction}>
                        <DialogHeader>
                            <DialogTitle>
                                {t(actions[pending.action])} · <bdi dir="ltr">#{pending.entry.id}</bdi>
                            </DialogTitle>
                            <DialogDescription>
                                <bdi>
                                    {pending.entry.first_name} {pending.entry.last_name}
                                </bdi>{" "}
                                ·{" "}
                                <bdi dir="ltr">
                                    {pending.entry.earned_amount} {pending.entry.currency_code}
                                </bdi>
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={transition} className="space-y-4">
                            {pending.action === "reverse" && (
                                <label className="grid gap-1">
                                    {t("Reversal reason")}
                                    <Input name="reason" maxLength={500} required dir="auto" />
                                </label>
                            )}
                            {(pending.action === "pay" || pending.entry.status === "paid") && (
                                <label className="grid gap-1">
                                    {pending.action === "pay"
                                        ? t("Payment reference")
                                        : t("Recovery reference")}
                                    <Input name="evidence" required maxLength={200} dir="auto" />
                                </label>
                            )}
                            {error && (
                                <p role="alert" className="text-destructive">
                                    {error}
                                </p>
                            )}
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => {
                                        setError("");
                                        setPending(null);
                                    }}
                                >
                                    {t("Cancel")}
                                </Button>
                                <Button
                                    disabled={busy}
                                    variant={
                                        pending.action === "reverse" ? "destructive" : "default"
                                    }
                                >
                                    {t(actions[pending.action])}
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            )}
        </main>
    );
}
