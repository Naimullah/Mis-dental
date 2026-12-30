import { router } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

export type InvoiceDiscount = {
    id: number;
    discount_type: "percentage" | "fixed";
    discount_value: string;
    applied_amount_snapshot: string;
    reason: string | null;
    status: "requested" | "approved" | "rejected";
    deleted_at: string | null;
    /** The signed-in user asked for it, so may not approve it. */
    own: boolean;
};

export type InvoiceDiscountsProps = {
    url: string;
    draft: boolean;
    currency: string;
    minorUnits: number;
    discounts: InvoiceDiscount[] | null;
    abilities: Record<"view" | "create" | "update" | "approve", boolean>;
};

const EMPTY = { discount_type: "percentage", discount_value: "", reason: "" };

const STATUS_LABELS = { requested: "Requested", approved: "Approved", rejected: "Rejected" };

/** A stored decimal without its padding zeros: "10.0000" becomes "10". */
const plain = (value: string) =>
    value.includes(".") ? value.replace(/0+$/, "").replace(/\.$/, "") : value;

/**
 * The invoice-level discount of the open invoice, one button per action. Only a draft can be changed. The amount is
 * computed by the server. An archived request stays listed so it can be restored.
 */
export default function InvoiceDiscounts({
    url,
    draft,
    currency,
    minorUnits,
    discounts,
    abilities,
}: InvoiceDiscountsProps) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<InvoiceDiscount | "new" | null>(null);
    const [data, setData] = useState(EMPTY);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    if (!abilities.view) {
        return (
            <p className="text-sm text-muted-foreground">
                {t("You do not have access to invoice discounts.")}
            </p>
        );
    }
    if (discounts === null) {
        return null;
    }

    const money = (value: string) => `${Number(value).toFixed(minorUnits)} ${currency}`;
    const live = discounts.some((row) => row.deleted_at === null && row.status !== "rejected");
    const set = (field: keyof typeof EMPTY, value: string) =>
        setData((previous) => ({ ...previous, [field]: value }));
    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => {
            setErrors({});
            setBusy(true);
        },
        onError: (failed: Record<string, string>) => setErrors(failed),
        onFinish: () => setBusy(false),
    };

    function open(row: InvoiceDiscount | "new") {
        setErrors({});
        setData(
            row === "new"
                ? EMPTY
                : {
                      discount_type: row.discount_type,
                      discount_value: plain(row.discount_value),
                      reason: row.reason ?? "",
                  },
        );
        setEditing(row);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const done = { ...options, onSuccess: () => setEditing(null) };

        if (editing === "new") {
            router.post(url, data, done);
        } else if (editing) {
            router.put(`${url}/${editing.id}`, data, done);
        }
    }

    function act(row: InvoiceDiscount, action: string, question?: string) {
        if (!question || window.confirm(t(question))) {
            setEditing(null);
            router.patch(`${url}/${row.id}/${action}`, {}, options);
        }
    }

    const button = (label: string, onClick: () => void, disabled = false) => (
        <Button type="button" size="sm" variant="outline" disabled={busy || disabled} onClick={onClick}>
            {t(label)}
        </Button>
    );

    return (
        <section className="space-y-2" aria-label={t("Invoice discount")} aria-busy={busy}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="font-semibold">{t("Invoice discount")}</h3>
                {draft && abilities.create && !live && editing === null && (
                    <Button type="button" variant="outline" onClick={() => open("new")}>
                        {t("Request discount")}
                    </Button>
                )}
            </div>

            {editing !== null && draft && (
                <form onSubmit={save} className="space-y-2 rounded border p-3" autoComplete="off">
                    <label className="grid gap-1">
                        {t("Discount type")}
                        <select
                            name="discount_type"
                            className="rounded border bg-background p-2"
                            value={data.discount_type}
                            onChange={(event) => set("discount_type", event.target.value)}
                        >
                            <option value="percentage">{t("Percentage")}</option>
                            <option value="fixed">{t("Fixed amount")}</option>
                        </select>
                        <InputError message={errors.discount_type} />
                    </label>
                    <label className="grid gap-1">
                        {t("Discount value")}
                        <Input
                            name="discount_value"
                            dir="ltr"
                            inputMode="decimal"
                            value={data.discount_value}
                            onChange={(event) => set("discount_value", event.target.value)}
                        />
                        <InputError message={errors.discount_value} />
                    </label>
                    <label className="grid gap-1">
                        {t("Reason")}
                        <Input
                            name="reason"
                            dir="auto"
                            maxLength={500}
                            value={data.reason}
                            onChange={(event) => set("reason", event.target.value)}
                        />
                        <InputError message={errors.reason} />
                    </label>
                    <div className="flex gap-2">
                        <Button type="submit" disabled={busy}>
                            {editing === "new" ? t("Send request") : t("Update")}
                        </Button>
                        <Button type="button" variant="outline" onClick={() => setEditing(null)}>
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}

            <InputError message={errors.discount ?? errors.invoice ?? errors.request} />
            {busy && <p role="status">{t("Loading...")}</p>}

            {discounts.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("No discount on this invoice.")}</p>
            ) : (
                <ul className="space-y-2">
                    {discounts.map((row) => (
                        <li key={row.id} className="space-y-1 rounded border p-2">
                            <p>
                                <bdi dir="ltr">
                                    {row.discount_type === "percentage"
                                        ? `${plain(row.discount_value)}%`
                                        : money(row.discount_value)}
                                </bdi>
                                {" · "}
                                <bdi dir="ltr">{money(row.applied_amount_snapshot)}</bdi>
                                {" · "}
                                {t(STATUS_LABELS[row.status])}
                                {row.deleted_at !== null && ` · ${t("Archived")}`}
                            </p>
                            {row.reason && (
                                <bdi dir="auto" className="block text-sm text-muted-foreground">
                                    {row.reason}
                                </bdi>
                            )}
                            {draft && (
                                <div className="flex flex-wrap gap-2">
                                    {row.deleted_at !== null ? (
                                        abilities.update && button("Restore", () => act(row, "restore"), live)
                                    ) : (
                                        <>
                                            {row.status === "requested" && abilities.update && button("Edit", () => open(row))}
                                            {row.status === "requested" && abilities.approve && (
                                                <>
                                                    {button("Approve", () => act(row, "approve", "Approve this discount?"), row.own)}
                                                    {button("Reject", () => act(row, "reject", "Reject this discount?"))}
                                                </>
                                            )}
                                            {row.status === "approved" &&
                                                abilities.approve &&
                                                button("Revoke", () => act(row, "revoke", "Revoke this approval?"))}
                                            {row.status !== "approved" &&
                                                abilities.update &&
                                                button("Archive", () => act(row, "archive", "Archive this discount?"))}
                                        </>
                                    )}
                                </div>
                            )}
                            {draft && row.own && row.status === "requested" && row.deleted_at === null && abilities.approve && (
                                <p className="text-sm text-muted-foreground">
                                    {t("You cannot approve your own discount request.")}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
