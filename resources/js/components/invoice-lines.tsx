import { router } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import InputError from "@/components/input-error";
import ModuleTable from "@/components/module-table";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export type InvoiceLine = {
    id: number;
    procedure_id: number | null;
    description_snapshot: string;
    quantity: string;
    unit_price_snapshot: string;
    line_discount_snapshot: string;
    tax_code_id: number | null;
    tax_amount_snapshot: string;
    line_total_snapshot: string;
    tax_code?: { id: number; code: string; rate_percent: string } | null;
    /** Sent only to users who may view line teeth. */
    tooth_ids?: number[];
    tooth_codes?: string[];
};

export type InvoiceLinesProps = {
    url: string;
    draft: boolean;
    currency: string;
    minorUnits: number;
    lines: Paginated<InvoiceLine> | null;
    lineQuery: string;
    procedures: { id: number; description: string; fee: string; performed_at: string }[];
    taxCodes: { id: number; code: string; description: string; rate_percent: string }[];
    abilities: Record<"view" | "create" | "update", boolean>;
    onList: (query: Record<string, string | number | undefined>) => void;
    toothOptions?: {
        id: number;
        tooth_name: string;
        dentition_type: string;
        display_code: string;
    }[];
    toothAbilities?: Record<"view" | "create" | "update", boolean>;
};

const EMPTY = {
    procedure_id: "",
    description_snapshot: "",
    quantity: "1",
    unit_price_snapshot: "",
    line_discount_snapshot: "",
    tax_code_id: "",
};

/** A stored decimal without its padding zeros: "100.0000" becomes "100". */
const plain = (value: string) =>
    value.includes(".") ? value.replace(/0+$/, "").replace(/\.$/, "") : value;

/**
 * The lines of the open invoice. Only a draft can be changed. A billed procedure supplies its own description, quantity
 * and price, so those are not asked for. Tax and totals are computed by the server.
 */
export default function InvoiceLines({
    url,
    draft,
    currency,
    minorUnits,
    lines,
    lineQuery,
    procedures,
    taxCodes,
    abilities,
    onList,
    toothOptions = [],
    toothAbilities = { view: false, create: false, update: false },
}: InvoiceLinesProps) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<InvoiceLine | "new" | null>(null);
    const [data, setData] = useState(EMPTY);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [term, setTerm] = useState(lineQuery);
    const [teeth, setTeeth] = useState<number[]>([]);

    if (!abilities.view || lines === null) {
        return (
            <p className="text-sm text-muted-foreground">
                {t("You do not have access to invoice lines.")}
            </p>
        );
    }

    const select = "rounded border bg-background p-2";
    const money = (value: string) => `${Number(value).toFixed(minorUnits)} ${currency}`;
    const current = editing === "new" || editing === null ? null : editing;
    const billed = current ? current.procedure_id !== null : data.procedure_id !== "";
    // A code that no longer applies stays selectable on its line, so saving cannot drop the tax unnoticed.
    const expired =
        current?.tax_code && !taxCodes.some((code) => code.id === current.tax_code_id)
            ? current.tax_code
            : null;
    // Teeth belong to typed lines only; a billed procedure keeps its own.
    const linked = current?.tooth_ids ?? [];
    const chooser =
        !billed &&
        toothAbilities.view &&
        toothOptions.length > 0 &&
        (toothAbilities.create || (toothAbilities.update && linked.length > 0));
    const toothError =
        errors.tooth_ids ?? Object.entries(errors).find(([key]) => key.startsWith("tooth_ids."))?.[1];
    const toggle = (id: number) =>
        setTeeth((chosen) =>
            chosen.includes(id) ? chosen.filter((tooth) => tooth !== id) : [...chosen, id],
        );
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

    function open(line: InvoiceLine | "new") {
        setErrors({});
        setTeeth(line === "new" ? [] : (line.tooth_ids ?? []));
        setData(
            line === "new"
                ? EMPTY
                : {
                      procedure_id: "",
                      description_snapshot: line.description_snapshot,
                      quantity: plain(line.quantity),
                      unit_price_snapshot: plain(line.unit_price_snapshot),
                      line_discount_snapshot: plain(line.line_discount_snapshot),
                      tax_code_id: line.tax_code_id === null ? "" : String(line.tax_code_id),
                  },
        );
        setEditing(line);
    }

    function save(event: FormEvent) {
        event.preventDefault();
        const money = {
            line_discount_snapshot: data.line_discount_snapshot,
            tax_code_id: data.tax_code_id,
        };
        const typed = {
            description_snapshot: data.description_snapshot,
            quantity: data.quantity,
            unit_price_snapshot: data.unit_price_snapshot,
        };
        const done = { ...options, onSuccess: () => setEditing(null) };
        const chosen = chooser ? { tooth_ids: [...teeth].sort((a, b) => a - b) } : {};

        if (current) {
            router.put(
                `${url}/${current.id}`,
                billed ? money : { ...typed, ...money, ...chosen },
                done,
            );
        } else {
            router.post(
                url,
                billed
                    ? { procedure_id: data.procedure_id, ...money }
                    : { ...typed, ...money, ...chosen },
                done,
            );
        }
    }

    function remove(line: InvoiceLine) {
        if (window.confirm(t("Remove this line?"))) {
            setEditing(null);
            router.delete(`${url}/${line.id}`, options);
        }
    }

    function search(event: FormEvent) {
        event.preventDefault();
        onList({ items_q: term || undefined });
    }

    const changeable = draft && (abilities.update || abilities.create);

    return (
        <section className="space-y-2" aria-label={t("Lines")} aria-busy={busy}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="font-semibold">{t("Lines")}</h3>
                {draft && abilities.create && editing === null && (
                    <Button type="button" variant="outline" onClick={() => open("new")}>
                        {t("Add line")}
                    </Button>
                )}
            </div>

            <form role="search" onSubmit={search} className="flex flex-wrap items-end gap-2">
                <label className="grid gap-1">
                    {t("Search lines")}
                    <Input
                        name="items_q"
                        dir="auto"
                        maxLength={100}
                        value={term}
                        onChange={(event) => setTerm(event.target.value)}
                    />
                </label>
                <Button type="submit" variant="outline">
                    {t("Search")}
                </Button>
            </form>

            {editing !== null && draft && (
                <form onSubmit={save} className="space-y-2 rounded border p-3" autoComplete="off">
                    {editing === "new" && procedures.length > 0 && (
                        <label className="grid gap-1">
                            {t("Billable procedure")}
                            <select
                                name="procedure_id"
                                className={select}
                                value={data.procedure_id}
                                onChange={(event) => set("procedure_id", event.target.value)}
                            >
                                <option value="">{t("None (type the line)")}</option>
                                {procedures.map((procedure) => (
                                    <option key={procedure.id} value={procedure.id}>
                                        {`${procedure.description} — ${money(procedure.fee)} — ${procedure.performed_at.slice(0, 10)}`}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    <InputError message={errors.procedure_id} />
                    {!billed && (
                        <>
                            <label className="grid gap-1">
                                {t("Description")}
                                <Input
                                    name="description_snapshot"
                                    dir="auto"
                                    maxLength={255}
                                    value={data.description_snapshot}
                                    onChange={(event) => set("description_snapshot", event.target.value)}
                                />
                                <InputError message={errors.description_snapshot} />
                            </label>
                            <label className="grid gap-1">
                                {t("Quantity")}
                                <Input
                                    name="quantity"
                                    dir="ltr"
                                    inputMode="decimal"
                                    value={data.quantity}
                                    onChange={(event) => set("quantity", event.target.value)}
                                />
                                <InputError message={errors.quantity} />
                            </label>
                            <label className="grid gap-1">
                                {t("Unit price")}
                                <Input
                                    name="unit_price_snapshot"
                                    dir="ltr"
                                    inputMode="decimal"
                                    value={data.unit_price_snapshot}
                                    onChange={(event) => set("unit_price_snapshot", event.target.value)}
                                />
                                <InputError message={errors.unit_price_snapshot} />
                            </label>
                        </>
                    )}
                    <label className="grid gap-1">
                        {t("Discount")}
                        <Input
                            name="line_discount_snapshot"
                            dir="ltr"
                            inputMode="decimal"
                            value={data.line_discount_snapshot}
                            onChange={(event) => set("line_discount_snapshot", event.target.value)}
                        />
                        <InputError message={errors.line_discount_snapshot} />
                    </label>
                    <label className="grid gap-1">
                        {t("Tax code")}
                        <select
                            name="tax_code_id"
                            className={select}
                            value={data.tax_code_id}
                            onChange={(event) => set("tax_code_id", event.target.value)}
                        >
                            <option value="">{t("No tax")}</option>
                            {expired && (
                                <option value={expired.id}>
                                    {`${expired.code} — ${t("no longer applies")}`}
                                </option>
                            )}
                            {taxCodes.map((code) => (
                                <option key={code.id} value={code.id}>
                                    {`${code.code} — ${plain(code.rate_percent)}%`}
                                </option>
                            ))}
                        </select>
                        <InputError message={errors.tax_code_id} />
                    </label>
                    {chooser && (
                        <fieldset className="grid gap-2">
                            <legend>{t("Teeth")}</legend>
                            {["permanent", "primary"].map((kind) => (
                                <div key={kind} className="flex flex-wrap gap-1">
                                    <span className="w-full text-xs text-muted-foreground">
                                        {t(kind === "permanent" ? "Permanent teeth" : "Primary teeth")}
                                    </span>
                                    {toothOptions
                                        .filter((tooth) => tooth.dentition_type === kind)
                                        .map((tooth) => (
                                            <label
                                                key={tooth.id}
                                                title={tooth.tooth_name}
                                                className="flex items-center gap-1 rounded-md border px-2 py-1"
                                            >
                                                <input
                                                    type="checkbox"
                                                    name="tooth"
                                                    aria-label={`${tooth.display_code} · ${tooth.tooth_name}`}
                                                    value={tooth.id}
                                                    checked={teeth.includes(tooth.id)}
                                                    // Removing a linked tooth and adding one are separate permissions.
                                                    disabled={
                                                        linked.includes(tooth.id)
                                                            ? !toothAbilities.update
                                                            : !toothAbilities.create
                                                    }
                                                    onChange={() => toggle(tooth.id)}
                                                />
                                                <bdi>{tooth.display_code}</bdi>
                                            </label>
                                        ))}
                                </div>
                            ))}
                        </fieldset>
                    )}
                    <InputError message={toothError} />
                    <InputError message={errors.invoice ?? errors.request} />
                    <div className="flex gap-2">
                        <Button type="submit" disabled={busy}>
                            {t("Save line")}
                        </Button>
                        <Button type="button" variant="outline" onClick={() => setEditing(null)}>
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}

            {editing === null && <InputError message={errors.invoice ?? errors.request} />}
            {busy && <p role="status">{t("Loading...")}</p>}

            {lines.data.length === 0 ? (
                <p className="p-4 text-center text-muted-foreground">
                    {t(lineQuery ? "No lines match." : "No lines yet.")}
                </p>
            ) : (
                <ModuleTable
                    headings={[
                        t("Description"),
                        ...(toothAbilities.view ? [t("Teeth")] : []),
                        t("Quantity"),
                        t("Unit price"),
                        t("Discount"),
                        t("Tax"),
                        t("Line total"),
                        ...(changeable ? [t("Actions")] : []),
                    ]}
                >
                    {lines.data.map((line) => (
                        <tr key={line.id}>
                            <td>
                                <bdi className="block" dir="auto">
                                    {line.description_snapshot}
                                </bdi>
                                {line.procedure_id !== null && (
                                    <span className="text-sm text-muted-foreground">
                                        {t("Billed procedure")}
                                    </span>
                                )}
                            </td>
                            {toothAbilities.view && (
                                <td>
                                    <bdi dir="ltr">{line.tooth_codes?.join(", ") || "—"}</bdi>
                                </td>
                            )}
                            <td>
                                <bdi dir="ltr">{plain(line.quantity)}</bdi>
                            </td>
                            <td>
                                <bdi dir="ltr">{money(line.unit_price_snapshot)}</bdi>
                            </td>
                            <td>
                                <bdi dir="ltr">{money(line.line_discount_snapshot)}</bdi>
                            </td>
                            <td>
                                <bdi dir="ltr">{money(line.tax_amount_snapshot)}</bdi>
                                {line.tax_code && (
                                    <bdi className="block text-sm text-muted-foreground" dir="ltr">
                                        {line.tax_code.code}
                                    </bdi>
                                )}
                            </td>
                            <td>
                                <bdi dir="ltr">{money(line.line_total_snapshot)}</bdi>
                            </td>
                            {changeable && (
                                <td>
                                    {abilities.update && (
                                        <div className="flex gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={busy}
                                                onClick={() => open(line)}
                                            >
                                                {t("Edit line")}
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={busy}
                                                onClick={() => remove(line)}
                                            >
                                                {t("Remove")}
                                            </Button>
                                        </div>
                                    )}
                                </td>
                            )}
                        </tr>
                    ))}
                </ModuleTable>
            )}

            {lines.last_page > 1 && (
                <div className="flex flex-wrap items-center gap-4">
                    <Button
                        type="button"
                        variant="link"
                        disabled={lines.current_page <= 1}
                        onClick={() =>
                            onList({ items_q: lineQuery || undefined, items_page: lines.current_page - 1 })
                        }
                    >
                        {t("Previous")}
                    </Button>
                    <span>
                        {t("Page :page of :pages", { page: lines.current_page, pages: lines.last_page })}
                    </span>
                    <Button
                        type="button"
                        variant="link"
                        disabled={lines.current_page >= lines.last_page}
                        onClick={() =>
                            onList({ items_q: lineQuery || undefined, items_page: lines.current_page + 1 })
                        }
                    >
                        {t("Next")}
                    </Button>
                </div>
            )}
        </section>
    );
}
