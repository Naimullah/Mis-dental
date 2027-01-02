import { Head, router } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import Heading from "@/components/heading";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

export const severities = { mild: "Mild", moderate: "Moderate", severe: "Severe" };
export const states = { recorded: "Recorded", withdrawn: "Withdrawn" };
type Severity = keyof typeof severities;
type Status = keyof typeof states;
export type Row = {
    id: number;
    examination_id: number;
    patient_id: number;
    patient_no: string | null;
    tooth_id: number | null;
    surface_codes?: string[];
    finding_code: string;
    severity: Severity;
    status: Status;
    recorded_at: string;
};
type Detail = Row & {
    notes: string | null;
    examination_status: "draft" | "signed" | "amended";
    withdrawn_at: string | null;
    abilities: { update: boolean; withdraw: boolean };
};
type Tooth = { id: number; tooth_code: string; tooth_name: string };
type Code = { code: string; english_name: string };
type Choices = {
    surfaces?: { id: number; code: string; name: string }[];
    examinations: { id: number; patient_no: string | null; status: string; examined_at: string }[];
    teeth: Tooth[];
    codes: Code[];
};
export type Props = {
    base: string;
    branchName: string;
    findings: Paginated<Row>;
    canCreate: boolean;
    teeth: Tooth[];
    codes: Code[];
    filters: Record<string, string | number>;
};
const field = "mt-1 block w-full min-w-0 rounded-md border bg-background p-2 text-sm";
const utc = (value: string) => value.slice(0, 19).replace("T", " ");

async function api<T>(
    url: string,
    method = "GET",
    data?: object,
    signal?: AbortSignal,
): Promise<T> {
    const token = document.cookie
        .split("; ")
        .find((v) => v.startsWith("XSRF-TOKEN="))
        ?.slice(11);
    const response = await fetch(url, {
        method,
        signal,
        cache: "no-store",
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-XSRF-TOKEN": decodeURIComponent(token ?? ""),
        },
        ...(method !== "GET" && data ? { body: JSON.stringify(data) } : {}),
    });
    if (!response.ok) {
        if ([401, 403, 404, 419].includes(response.status)) throw new Error("Access denied");
        if (response.status === 422) {
            const body = await response.json();
            throw new Error(
                Object.values(body.errors ?? {})
                    .flat()
                    .join(" ") || "Check the finding fields.",
            );
        }
        throw new Error("Could not complete the finding request.");
    }
    return response.json();
}

function toothLabel(id: number | null, teeth: Tooth[], whole: string) {
    if (id === null) return whole;
    const tooth = teeth.find((item) => item.id === id);
    return tooth ? tooth.tooth_code + " · " + tooth.tooth_name : "#" + id;
}

function FindingPanel({
    base,
    teeth,
    codes,
    id,
    refresh,
    close,
    deny,
}: { id: number | null; refresh: () => void; close: () => void; deny: () => void } & Pick<
    Props,
    "base" | "teeth" | "codes"
>) {
    const { t, direction } = useTrans();
    const [record, setRecord] = useState<Detail | null>(null);
    const [mode, setMode] = useState<"read" | "form">(id === null ? "form" : "read");
    const [busy, setBusy] = useState(id !== null);
    const [error, setError] = useState("");
    const [term, setTerm] = useState("");
    const [choices, setChoices] = useState<Choices | null>(null);
    const [tooth, setTooth] = useState("");
    const [looking, setLooking] = useState(false);
    const active = useRef(true);
    function fail(e: unknown) {
        if (!active.current || (e instanceof DOMException && e.name === "AbortError")) return;
        if (e instanceof Error && e.message === "Access denied") {
            deny();
            return;
        }
        setError(t(e instanceof Error ? e.message : "Could not complete the finding request."));
    }
    useEffect(() => {
        active.current = true;
        const controller = new AbortController();
        if (id !== null)
            api<Detail>(base + "/" + id, "GET", undefined, controller.signal)
                .then(setRecord)
                .catch(fail)
                .finally(() => {
                    if (!controller.signal.aborted) setBusy(false);
                });
        return () => {
            active.current = false;
            controller.abort();
        };
    }, [id, base]);
    useEffect(() => {
        if (id !== null) return;
        const controller = new AbortController();
        setLooking(true);
        const timer = setTimeout(() => {
            api<Choices>(
                base + "/options?q=" + encodeURIComponent(term),
                "GET",
                undefined,
                controller.signal,
            )
                .then(setChoices)
                .catch(fail)
                .finally(() => {
                    if (!controller.signal.aborted) setLooking(false);
                });
        }, 150);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [id, term, base]);
    async function submit(action: "save" | "withdraw", form?: HTMLFormElement) {
        if (busy) return;
        if (
            action === "withdraw" &&
            !window.confirm(t("Withdraw this finding? It stays in the record as withdrawn."))
        )
            return;
        setBusy(true);
        setError("");
        const fields = form ? new FormData(form) : new FormData();
        const surfaces = fields.getAll("surface_ids").map(Number);
        fields.delete("surface_ids");
        const values: Record<string, FormDataEntryValue | number[]> = Object.fromEntries(fields);
        if (surfaces.length) values.surface_ids = surfaces;
        if (values.tooth_id === "") delete values.tooth_id;
        const target = record?.id ?? id;
        try {
            const saved = await api<{ id: number }>(
                base +
                    (target === null ? "" : "/" + target) +
                    (action === "withdraw" ? "/withdraw" : ""),
                action === "withdraw" ? "PATCH" : target === null ? "POST" : "PUT",
                values,
            );
            if (!active.current) return;
            refresh();
            setRecord(await api<Detail>(base + "/" + saved.id));
            setMode("read");
        } catch (e) {
            fail(e);
        } finally {
            setBusy(false);
        }
    }
    const codeName = (code: string) =>
        codes.find((item) => item.code === code)?.english_name ?? code;
    const usable = choices?.codes ?? [];
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) close();
            }}
        >
            <DialogContent dir={direction} className="max-h-[92dvh] overflow-y-auto sm:max-w-xl">
                <DialogTitle>
                    {t(
                        mode === "form" && record
                            ? "Edit finding"
                            : !record && id === null
                              ? "New finding"
                              : "Finding details",
                    )}
                </DialogTitle>
                <DialogDescription>
                    {record ? (
                        <>
                            <bdi>{record.patient_no}</bdi> · {t(states[record.status])} ·{" "}
                            <bdi>{utc(record.recorded_at)} UTC</bdi>
                        </>
                    ) : (
                        t("Record a finding of an examination.")
                    )}
                </DialogDescription>
                {busy && <p role="status">{t("Loading...")}</p>}
                {error && (
                    <p role="alert" className="text-destructive wrap-anywhere">
                        {error}
                    </p>
                )}
                {mode === "read" && record && (
                    <>
                        <dl className="grid gap-2 text-sm">
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Tooth")}</dt>
                                <dd>
                                    <bdi>
                                        {toothLabel(record.tooth_id, teeth, t("Whole mouth"))}
                                        {record.surface_codes?.length ? " · " + record.surface_codes.join(" / ") : ""}
                                    </bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    {t("Finding code")}
                                </dt>
                                <dd>
                                    <bdi>{codeName(record.finding_code)}</bdi>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Severity")}</dt>
                                <dd>{t(severities[record.severity])}</dd>
                            </div>
                            <div>
                                <dt className="text-xs text-muted-foreground">{t("Notes")}</dt>
                                <dd dir="auto" className="whitespace-pre-wrap wrap-anywhere">
                                    {record.notes ?? "—"}
                                </dd>
                            </div>
                        </dl>
                        {record.withdrawn_at && (
                            <p className="text-sm">
                                {t("Withdrawn")} · <bdi>{utc(record.withdrawn_at)} UTC</bdi>
                            </p>
                        )}
                        {record.status === "recorded" &&
                            !record.abilities.update &&
                            record.examination_status !== "draft" && (
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        "The examination is signed, so this finding can only be withdrawn.",
                                    )}
                                </p>
                            )}
                        <div className="flex flex-wrap justify-end gap-2">
                            {record.abilities.update && (
                                <Button
                                    disabled={busy}
                                    variant="outline"
                                    onClick={() => setMode("form")}
                                >
                                    {t("Edit finding")}
                                </Button>
                            )}
                            {record.abilities.withdraw && (
                                <Button
                                    disabled={busy}
                                    variant="destructive"
                                    onClick={() => submit("withdraw")}
                                >
                                    {t("Withdraw")}
                                </Button>
                            )}
                        </div>
                    </>
                )}
                {mode === "form" && (
                    <form
                        className="grid min-w-0 gap-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void submit("save", e.currentTarget);
                        }}
                    >
                        {!record && (
                            <>
                                <label>
                                    {t("Search by patient number")}
                                    <input
                                        type="search"
                                        className={field}
                                        value={term}
                                        maxLength={100}
                                        onChange={(e) => setTerm(e.target.value)}
                                    />
                                </label>
                                {looking && <p role="status">{t("Loading...")}</p>}
                                <label>
                                    {t("Examination")}
                                    <select className={field} required name="examination_id">
                                        <option value="">—</option>
                                        {(choices?.examinations ?? []).map((x) => (
                                            <option key={x.id} value={x.id}>
                                                {x.patient_no} · {utc(x.examined_at)} UTC
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                {!looking && !choices?.examinations.length && (
                                    <p>{t("No examinations found.")}</p>
                                )}
                                <label>
                                    {t("Tooth")}
                                    <select className={field} name="tooth_id" value={tooth} onChange={(e) => setTooth(e.target.value)}>
                                        <option value="">{t("Whole mouth")}</option>
                                        {(choices?.teeth ?? []).map((x) => (
                                            <option key={x.id} value={x.id}>
                                                {x.tooth_code} · {x.tooth_name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                {tooth && choices?.surfaces?.length ? (
                                    <fieldset key={tooth} className="space-y-2">
                                        <legend>{t("Tooth surfaces")}</legend>
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            {choices.surfaces.map((s) => (
                                                <label key={s.id} className="flex items-center gap-2">
                                                    <input type="checkbox" name="surface_ids" value={s.id} />
                                                    <bdi dir="ltr">{s.code}</bdi> {s.name}
                                                </label>
                                            ))}
                                        </div>
                                    </fieldset>
                                ) : null}
                                <label>
                                    {t("Finding code")}
                                    <select className={field} required name="finding_code">
                                        <option value="">—</option>
                                        {usable.map((x) => (
                                            <option key={x.code} value={x.code}>
                                                {x.english_name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                {choices && !usable.length && (
                                    <p>{t("No reviewed finding codes are available yet.")}</p>
                                )}
                            </>
                        )}
                        <label>
                            {t("Severity")}
                            <select
                                className={field}
                                required
                                name="severity"
                                defaultValue={record?.severity ?? ""}
                            >
                                <option value="">—</option>
                                {Object.entries(severities).map(([value, key]) => (
                                    <option key={value} value={value}>
                                        {t(key)}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label>
                            {t("Notes")}
                            <textarea
                                name="notes"
                                dir="auto"
                                className={field}
                                rows={4}
                                maxLength={2000}
                                defaultValue={record?.notes ?? ""}
                            />
                        </label>
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={busy}
                                onClick={() => {
                                    setError("");
                                    if (record) setMode("read");
                                    else close();
                                }}
                            >
                                {t("Cancel")}
                            </Button>
                            <Button disabled={busy || looking}>{t("Save finding")}</Button>
                        </div>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

export default function DentalFindings({
    base,
    branchName,
    findings: page,
    filters,
    teeth,
    codes,
    canCreate,
}: Props) {
    const { t, direction } = useTrans();
    const [selected, select] = useState<number | null | undefined>(undefined);
    const [busy, setBusy] = useState(false);
    const [denied, setDenied] = useState(false);
    const [error, setError] = useState("");
    function visit(query: Record<string, string | number>) {
        setError("");
        router.get(base, query, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: (errors) => setError(Object.values(errors).join(" ")),
        });
    }
    if (denied)
        return (
            <main className="p-6" dir={direction}>
                <h1 role="alert">{t("Access denied")}</h1>
            </main>
        );
    const codeName = (code: string) =>
        codes.find((item) => item.code === code)?.english_name ?? code;
    return (
        <main dir={direction} className="module-index">
            <Head title={t("Dental findings")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Dental findings")} description={branchName} />
                {canCreate && <Button onClick={() => select(null)}>{t("New finding")}</Button>}
            </div>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    const query: Record<string, string> = {};
                    new FormData(e.currentTarget).forEach((v, k) => {
                        if (v) query[k] = String(v);
                    });
                    visit(query);
                }}
            >
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Search by patient number")}
                    <Input
                        type="search"
                        name="q"

                        defaultValue={filters.q}
                        maxLength={100}
                    />
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Tooth")}
                    <select
                        name="tooth_id"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.tooth_id ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {teeth.map((x) => (
                            <option key={x.id} value={x.id}>
                                {x.tooth_code} · {x.tooth_name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Finding code")}
                    <select
                        name="finding_code"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.finding_code ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {codes.map((x) => (
                            <option key={x.code} value={x.code}>
                                {x.english_name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Severity")}
                    <select
                        name="severity"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.severity ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {Object.entries(severities).map(([value, key]) => (
                            <option key={value} value={value}>
                                {t(key)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Status")}
                    <select
                        name="status"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.status ?? ""}
                    >
                        <option value="">{t("All")}</option>
                        {Object.entries(states).map(([value, key]) => (
                            <option key={value} value={value}>
                                {t(key)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("From")} (UTC)
                    <Input type="date" name="from" defaultValue={filters.from} />
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("To")} (UTC)
                    <Input type="date" name="to" defaultValue={filters.to} />
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Rows per page")}
                    <select
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        name="per_page"
                        defaultValue={page.per_page}
                    >
                        {[10, 25, 50, 100].map((n) => (
                            <option key={n}>{n}</option>
                        ))}
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Sort by")}
                    <select
                        name="sort"
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        defaultValue={filters.sort ?? "recorded_at"}
                    >
                        <option value="recorded_at">{t("Recorded at")}</option>
                        <option value="tooth_id">{t("Tooth")}</option>
                        <option value="finding_code">{t("Finding code")}</option>
                        <option value="severity">{t("Severity")}</option>
                        <option value="status">{t("Status")}</option>
                    </select>
                </label>
                <label className="grid min-w-0 max-w-full gap-1">
                    {t("Order")}
                    <select
                        className="min-w-0 max-w-full rounded border bg-background p-2"
                        name="dir"
                        defaultValue={filters.dir ?? "desc"}
                    >
                        <option value="desc">{t("Descending")}</option>
                        <option value="asc">{t("Ascending")}</option>
                    </select>
                </label>
                <div className="flex gap-2">
                    <Button disabled={busy}>{t("Search")}</Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy}
                        onClick={() => visit({})}
                    >
                        {t("Reset")}
                    </Button>
                </div>
            </form>
            {error && <p role="alert">{error}</p>}
            <section aria-busy={busy} className="overflow-x-auto">
                {busy || !page.data.length ? (
                    <p role="status">{t(busy ? "Loading..." : "No findings found.")}</p>
                ) : (
                    <table className="w-full text-start" aria-label={t("Dental findings")}>
                        <thead>
                            <tr className="border-b">
                                <th scope="col" className="p-3 text-start">
                                    {t("Patient number")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Tooth")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Finding code")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Severity")}
                                </th>
                                <th scope="col" className="p-3 text-start">
                                    {t("Status")}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {page.data.map((row) => (
                                <tr className="border-b hover:bg-muted/40" key={row.id}>
                                    <td className="p-3">
                                        <button
                                            type="button"
                                            className="cursor-pointer text-start underline underline-offset-2"
                                            onClick={() => select(row.id)}
                                            aria-haspopup="dialog"
                                        >
                                            <bdi>{row.patient_no ?? "#" + row.patient_id}</bdi>
                                        </button>
                                    </td>
                                    <td className="p-3">
                                        <bdi>
                                            {toothLabel(row.tooth_id, teeth, t("Whole mouth"))}
                                            {row.surface_codes?.length ? " · " + row.surface_codes.join(" / ") : ""}
                                        </bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{codeName(row.finding_code)}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{t(severities[row.severity])}</bdi>
                                    </td>
                                    <td className="p-3">
                                        <bdi>{t(states[row.status])}</bdi>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </section>
            <nav className="flex flex-wrap items-center gap-4" aria-label={t("Pagination")}>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={busy || page.current_page <= 1}
                    onClick={() => visit({ ...filters, page: page.current_page - 1 })}
                >
                    {t("Previous")}
                </Button>
                <span>
                    {t("Page :page of :pages", { page: page.current_page, pages: page.last_page })}
                </span>
                <Button
                    variant="link"
                    className="px-0 text-base font-normal"
                    disabled={busy || page.current_page >= page.last_page}
                    onClick={() => visit({ ...filters, page: page.current_page + 1 })}
                >
                    {t("Next")}
                </Button>
            </nav>
            {selected !== undefined && (
                <FindingPanel
                    key={base + selected}
                    id={selected}
                    base={base}
                    teeth={teeth}
                    codes={codes}
                    close={() => select(undefined)}
                    deny={() => {
                        select(undefined);
                        setDenied(true);
                    }}
                    refresh={() => router.reload({ only: ["findings"] })}
                />
            )}
        </main>
    );
}
