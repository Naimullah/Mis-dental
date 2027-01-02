import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";

type Contract = {
    id: number;
    dentist_id: number;
    legal_entity_id: number;
    status: "draft" | "approved" | "ended";
    compensation_type: "salary" | "mixed" | "commission";
    commission_basis: string | null;
    commission_percent: string | null;
    base_salary: string | null;
    effective_from: string;
    effective_to: string | null;
    currency_code: string;
    signed_reference: string | null;
    signed_on: string | null;
};
type Props = {
    url: string;
    can: { create: boolean; update: boolean };
    dentists: { id: number; first_name: string; last_name: string; employee_no: string }[];
    entities: { id: number; legal_name: string }[];
    currencies: string[];
    contracts: { data: Contract[]; next_page_url: string | null; prev_page_url: string | null };
};

export default function Contracts({ url, can, dentists, entities, currencies, contracts }: Props) {
    const { t, direction } = useTrans();
    const [current, edit] = useState<Contract | null | undefined>();
    const [kind, setKind] = useState("commission");
    const [approve, setApprove] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);
    const title = t("Dentist compensation contracts");
    const names = new Map(
        dentists.map((d) => [d.id, d.first_name + " " + d.last_name + " · " + d.employee_no]),
    );
    const types = {
        commission: t("Commission"),
        salary: t("Salary"),
        mixed: t("Salary and commission"),
    };
    const bases: Record<string, string> = {
        gross_collected: t("Gross collected"),
        net_collected: t("Net collected"),
        service_fee: t("Service fee"),
    };
    const style = "rounded-md border bg-background p-2 w-full";
    const open = (item: Contract | null) => {
        setErrors([]);
        setKind(item?.compensation_type ?? "commission");
        setApprove(item?.status === "approved");
        edit(item);
    };
    return (
        <main className="module-index" dir={direction} aria-busy={busy}>
            <Head title={title} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={title} />
                {can.create && (
                    <Button disabled={busy} onClick={() => open(null)}>
                        {t("New contract")}
                    </Button>
                )}
            </div>
            {current !== undefined && (
                <form
                    key={current?.id ?? "new"}
                    className="grid gap-4 rounded-lg border p-4 md:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (busy) return;
                        const data = Object.fromEntries(
                            new FormData(event.currentTarget),
                        ) as Record<string, string>;
                        setBusy(true);
                        setErrors([]);
                        router.visit(current ? url + "/" + current.id : url, {
                            method: current ? "put" : "post",
                            data,
                            preserveState: true,
                            preserveScroll: true,
                            onFinish: () => setBusy(false),
                            onSuccess: () => edit(undefined),
                            onError: (issues) => setErrors(Object.values(issues).map(String)),
                        });
                    }}
                >
                    {current?.status === "approved" ? (
                        <strong className="md:col-span-2">
                            {names.get(current.dentist_id)} · #{current.id}
                        </strong>
                    ) : (
                        <>
                            <label>
                                {t("Dentist")}
                                <select
                                    required
                                    className={style}
                                    name="dentist_id"
                                    defaultValue={current?.dentist_id ?? ""}
                                >
                                    <option value="" />
                                    {dentists.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {names.get(d.id)}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label>
                                {t("Legal entity")}
                                <select
                                    required
                                    className={style}
                                    name="legal_entity_id"
                                    defaultValue={current?.legal_entity_id ?? ""}
                                >
                                    <option value="" />
                                    {entities.map((e) => (
                                        <option key={e.id} value={e.id}>
                                            {e.legal_name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label>
                                {t("Compensation type")}
                                <select
                                    className={style}
                                    name="compensation_type"
                                    value={kind}
                                    onChange={(e) => setKind(e.target.value)}
                                >
                                    {Object.entries(types).map(([v, label]) => (
                                        <option key={v} value={v}>
                                            {label}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label>
                                {t("Currency")}
                                <select
                                    required
                                    className={style}
                                    name="currency_code"
                                    defaultValue={current?.currency_code ?? ""}
                                >
                                    <option value="" />
                                    {currencies.map((code) => (
                                        <option key={code}>{code}</option>
                                    ))}
                                </select>
                            </label>
                            {kind !== "commission" && (
                                <label>
                                    {t("Base salary")}
                                    <Input
                                        name="base_salary"
                                        required
                                        inputMode="decimal"
                                        defaultValue={current?.base_salary ?? ""}
                                    />
                                </label>
                            )}
                            {kind !== "salary" && (
                                <>
                                    <label>
                                        {t("Commission basis")}
                                        <select
                                            required
                                            className={style}
                                            name="commission_basis"
                                            defaultValue={current?.commission_basis ?? ""}
                                        >
                                            <option value="" />
                                            {Object.entries(bases).map(([v, label]) => (
                                                <option key={v} value={v}>
                                                    {label}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                    <label>
                                        {t("Commission")} %
                                        <Input
                                            required
                                            inputMode="decimal"
                                            name="commission_percent"
                                            defaultValue={current?.commission_percent ?? ""}
                                        />
                                    </label>
                                </>
                            )}
                            <label>
                                {t("Effective from")}
                                <Input
                                    name="effective_from"
                                    type="date"
                                    required
                                    defaultValue={current?.effective_from}
                                />
                            </label>
                            <label>
                                {t("Effective to")}
                                <Input
                                    name="effective_to"
                                    type="date"
                                    defaultValue={current?.effective_to ?? ""}
                                />
                            </label>
                            <label>
                                {t("Status")}
                                <select
                                    className={style}
                                    name="status"
                                    value={approve ? "approved" : "draft"}
                                    onChange={(e) => setApprove(e.target.value === "approved")}
                                >
                                    <option value="draft">{t("Draft")}</option>
                                    <option value="approved">{t("Approved")}</option>
                                </select>
                            </label>
                        </>
                    )}
                    {approve && (
                        <>
                            <label>
                                {t("Signed contract reference")}
                                <Input required name="signed_reference" maxLength={120} />
                            </label>
                            <label>
                                {t("Signature date")}
                                <Input required name="signed_on" type="date" />
                            </label>
                        </>
                    )}
                    {errors.length > 0 && (
                        <p role="alert" className="text-destructive md:col-span-2">
                            {errors.join(" · ")}
                        </p>
                    )}
                    <div className="flex gap-2 md:col-span-2">
                        <Button disabled={busy}>{t("Save")}</Button>
                        <Button
                            disabled={busy}
                            type="button"
                            variant="outline"
                            onClick={() => edit(undefined)}
                        >
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}
            {contracts.data.map((row) => (
                <article key={row.id} className="space-y-1 rounded-lg border p-4">
                    <h2 className="font-semibold">
                        {names.get(row.dentist_id)} · #{row.id} ·{" "}
                        {entities.find((e) => e.id === row.legal_entity_id)?.legal_name}
                    </h2>
                    <p>
                        {types[row.compensation_type]} ·{" "}
                        {row.status === "draft"
                            ? t("Draft")
                            : row.status === "approved"
                              ? t("Approved")
                              : t("Ended")}{" "}
                        ·{" "}
                        <bdi>
                            {row.effective_from} – {row.effective_to ?? "…"}
                        </bdi>
                    </p>
                    <p>
                        {row.base_salary !== null && (
                            <bdi>
                                {row.base_salary} {row.currency_code}{" "}
                            </bdi>
                        )}
                        {row.commission_basis && (
                            <>
                                {bases[row.commission_basis]}{" "}
                                <bdi>
                                    {row.commission_percent}% · {row.currency_code}
                                </bdi>
                            </>
                        )}
                    </p>
                    {row.signed_reference ? (
                        <p>
                            {t("Signed contract reference")}{" "}
                            <bdi>
                                {row.signed_reference} · {row.signed_on}
                            </bdi>
                        </p>
                    ) : (
                        row.status === "approved" && <p>{t("Signature evidence required")}</p>
                    )}
                    {can.update && !row.signed_reference && row.status !== "ended" && (
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => {
                                open(row);
                                window.scrollTo(0, 0);
                            }}
                        >
                            {t("Edit")}
                        </Button>
                    )}
                </article>
            ))}
            <nav className="flex gap-3">
                {contracts.prev_page_url && (
                    <Link href={contracts.prev_page_url}>{t("Previous")}</Link>
                )}
                {contracts.next_page_url && <Link href={contracts.next_page_url}>{t("Next")}</Link>}
            </nav>
        </main>
    );
}
