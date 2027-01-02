import { Head, router, useForm } from "@inertiajs/react";
import { useEffect, useState } from "react";
import type { FormEvent, ReactNode } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";
const textClass = "w-full rounded-md border bg-background px-3 py-2 text-sm";
const statusLabels = {
    ordered: "Ordered",
    sent: "Sent",
    received: "Received",
    fitted: "Fitted",
    remake: "Remake",
    cancelled: "Cancelled",
};
const sortLabels = { created_at: "Ordered on", case_no: "Case number", status: "Status", expected_back_at: "Expected back" };
const actionLabels = { send: "Send to laboratory", receive: "Mark received", fit: "Mark fitted", cancel: "Cancel case" };

type Status = keyof typeof statusLabels;
type Action = keyof typeof actionLabels;
type Case = {
    id: number;
    case_no: string;
    patient_id: number;
    patient_no: string;
    patient_name: string;
    patient_closed: boolean;
    dentist_id: number;
    laboratory_id: number;
    plan_item_id: number | null;
    work_type: string;
    material_specification: string | null;
    shade_code: string | null;
    authored_locale_code: string | null;
    status: Status;
    sent_at: string | null;
    received_at: string | null;
    expected_back_at: string | null;
    remake_of: string | null;
    notes?: string | null;
    tooth_ids?: number[];
};
type Tooth = { id: number; code: string; name: string; dentition: string };
type Choice = { id: number; name: string; selectable: boolean };
type Filters = { q: string; status: string; laboratory: string; dentist: string; sort: string; dir: string };
type Props = {
    branch: { id: number; name: string; time_zone: string };
    base: string;
    filters: Filters;
    cases: Paginated<Case>;
    dentists: Choice[];
    laboratories: Choice[];
    locales: { code: string; name: string }[];
    teeth?: Tooth[];
    abilities: {
        create: boolean;
        update: boolean;
        notes: boolean;
        planItems: boolean;
        items?: boolean;
        history?: boolean;
        teeth?: boolean;
        addTeeth?: boolean;
        removeTeeth?: boolean;
    };
};
type Options = { patients: { id: number; patient_no: string; name: string }[]; plan_items: { id: number; name: string }[] };

/** The named buttons a case offers in its state. A closed patient record only lets work arrive or be cancelled. */
export function caseActions(status: Status, closed: boolean): (Action | "edit" | "remake")[] {
    const actions = (
        {
            ordered: ["edit", "send", "cancel"],
            sent: ["edit", "receive", "cancel"],
            received: ["edit", "fit", "remake", "cancel"],
            fitted: ["remake"],
            remake: [],
            cancelled: [],
        } satisfies Record<Status, (Action | "edit" | "remake")[]>
    )[status];
    return closed ? actions.filter((action) => action === "receive" || action === "cancel") : actions;
}

export default function LaboratoryCases({ branch, base, filters, cases, dentists, laboratories, locales, teeth = [], abilities }: Props) {
    const { t, direction } = useTrans();
    const [editor, setEditor] = useState<Case | "new" | null>(null);
    const [remaking, setRemaking] = useState<Case | null>(null);
    const [cancelling, setCancelling] = useState<Case | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState("");
    const filtered = filters.q || filters.status !== "all" || filters.laboratory || filters.dentist;
    const options = {
        preserveScroll: true,
        onStart: () => {
            setError("");
            setLoading(true);
        },
        onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? ""),
        onFinish: () => setLoading(false),
    };
    const visit = (changes: Partial<Filters> & { page?: number }) => router.get(base, { ...filters, ...changes }, options);
    const name = (list: Choice[], id: number) => list.find((entry) => entry.id === id)?.name ?? "—";
    const codes = (ids: number[]) => teeth.filter((tooth) => ids.includes(tooth.id)).map((tooth) => tooth.code).join(", ");

    function act(row: Case, action: Action) {
        // Someone who may write a note gets a form for it; others only confirm.
        if (action === "cancel" && abilities.notes) return setCancelling(row);
        if (!window.confirm(t(":action — :name?", { action: t(actionLabels[action]), name: row.case_no }))) return;
        router.patch(`${base}/${row.id}/${action}`, {}, options);
    }

    return (
        <div dir={direction} className="module-index min-w-0 space-y-5 p-4 md:p-6" aria-busy={loading}>
            <Head title={t("Laboratory cases")} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <Heading title={t("Laboratory cases")} description={`${branch.name} · ${t("Work sent to dental laboratories.")}`} />
                {abilities.create && <Button onClick={() => setEditor("new")}>{t("Create case")}</Button>}
            </div>
            <div className="module-filters flex flex-wrap items-center gap-2">
                <form
                    className="flex min-w-0 flex-1 gap-2 sm:min-w-80"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const q = new FormData(event.currentTarget).get("q");
                        visit({ q: typeof q === "string" ? q : "" });
                    }}
                >
                    <Input name="q" type="search" dir="auto" key={filters.q} maxLength={100} defaultValue={filters.q} placeholder={t("Search by case number or patient")} aria-label={t("Search by case number or patient")} />
                    <Button type="submit" variant="outline">{t("Search")}</Button>
                </form>
                <select className={selectClass} value={filters.status} aria-label={t("Status")} onChange={(e) => visit({ status: e.target.value })}>
                    <option value="all">{t("All")}</option>
                    {Object.entries(statusLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
                <select className={selectClass} value={filters.laboratory} aria-label={t("Laboratory")} onChange={(e) => visit({ laboratory: e.target.value })}>
                    <option value="">{t("All laboratories")}</option>
                    {laboratories.map((laboratory) => <option key={laboratory.id} value={laboratory.id}>{laboratory.name}</option>)}
                </select>
                <select className={selectClass} value={filters.dentist} aria-label={t("Dentist")} onChange={(e) => visit({ dentist: e.target.value })}>
                    <option value="">{t("All dentists")}</option>
                    {dentists.map((dentist) => <option key={dentist.id} value={dentist.id}>{dentist.name}</option>)}
                </select>
                <select className={selectClass} value={filters.sort} aria-label={t("Sort by")} onChange={(e) => visit({ sort: e.target.value })}>
                    {Object.entries(sortLabels).map(([field, label]) => <option key={field} value={field}>{t(label)}</option>)}
                </select>
                <Button variant="outline" type="button" onClick={() => visit({ dir: filters.dir === "asc" ? "desc" : "asc" })}>
                    {filters.dir === "asc" ? t("Ascending") : t("Descending")}
                </Button>
                {filtered && <Button variant="ghost" onClick={() => visit({ q: "", status: "all", laboratory: "", dentist: "" })}>{t("Clear filters")}</Button>}
            </div>
            {loading && <p role="status">{t("Loading…")}</p>}
            {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
            {!cases.data.length ? (
                <p className="rounded-lg border border-dashed p-8 text-center text-muted-foreground">
                    {filtered ? t("No matching cases.") : t("No laboratory cases yet.")}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-start text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr>
                                {["Case number", "Patient", "Work", "Laboratory", "Dates", "Status", "Actions"].map((label) => (
                                    <th key={label} scope="col" className="p-3 text-start font-medium">{t(label)}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {cases.data.map((row) => (
                                <tr key={row.id} className="align-top">
                                    <th scope="row" className="p-3 text-start font-mono font-medium whitespace-nowrap">
                                        <bdi dir="ltr">{row.case_no}</bdi>
                                        {row.remake_of && <span className="block font-sans text-xs font-normal text-muted-foreground">{t("Remake of :case", { case: row.remake_of })}</span>}
                                    </th>
                                    <td className="max-w-60 min-w-36 p-3 break-words">
                                        <bdi>{row.patient_name}</bdi>
                                        <bdi dir="ltr" className="block text-xs text-muted-foreground">{row.patient_no}</bdi>
                                    </td>
                                    <td className="max-w-80 min-w-48 p-3 break-words">
                                        <bdi className="font-medium">{row.work_type}</bdi>
                                        {!!row.tooth_ids?.length && <span className="block">{t("Teeth")}: <bdi dir="ltr">{codes(row.tooth_ids)}</bdi></span>}
                                        {row.shade_code && <span className="block">{t("Shade")}: <bdi dir="ltr">{row.shade_code}</bdi></span>}
                                        {row.material_specification && <span className="block whitespace-pre-line text-muted-foreground" dir="auto" lang={row.authored_locale_code ?? undefined}>{row.material_specification}</span>}
                                        {row.notes && <span className="mt-1 block whitespace-pre-line text-xs" dir="auto">{t("Notes")}: {row.notes}</span>}
                                    </td>
                                    <td className="max-w-60 min-w-32 p-3 break-words">
                                        <bdi>{name(laboratories, row.laboratory_id)}</bdi>
                                        <bdi className="block text-xs text-muted-foreground">{name(dentists, row.dentist_id)}</bdi>
                                    </td>
                                    <td className="p-3 text-xs whitespace-nowrap">
                                        {([["Sent", row.sent_at], ["Expected back", row.expected_back_at?.replace("T", " ")], ["Received", row.received_at]] as const).map(([label, value]) => value && (
                                            <span key={label} className="block">{t(label)}: <bdi dir="ltr">{value}</bdi></span>
                                        ))}
                                    </td>
                                    <td className="p-3"><span className="rounded-md bg-muted px-2 py-1 text-xs whitespace-nowrap">{t(statusLabels[row.status])}</span></td>
                                    <td className="p-2">
                                        <div className="flex flex-wrap gap-1">
                                            {abilities.items && <Button variant="outline" size="sm" disabled={loading} onClick={() => router.get(`${base}/${row.id}/items`)}>{t("Case lines")}</Button>}
                                            {abilities.history && <Button variant="outline" size="sm" disabled={loading} onClick={() => router.get(`${base}/${row.id}/history`)}>{t("History")}</Button>}
                                            {abilities.update && caseActions(row.status, row.patient_closed).map((action) => {
                                                if (action === "edit") return <Button key={action} variant="outline" size="sm" disabled={loading} onClick={() => setEditor(row)}>{t("Edit")}</Button>;
                                                if (action === "remake") return abilities.create && <Button key={action} size="sm" variant="ghost" disabled={loading} onClick={() => setRemaking(row)}>{t("Request remake")}</Button>;
                                                return <Button key={action} size="sm" variant="ghost" disabled={loading} onClick={() => act(row, action)}>{t(actionLabels[action])}</Button>;
                                            })}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <p className="text-xs text-muted-foreground">{t("Times are in the branch time zone (:zone).", { zone: branch.time_zone })}</p>
            {cases.last_page > 1 && (
                <div className="module-pagination flex flex-wrap items-center justify-between gap-2 text-sm">
                    <Button variant="outline" disabled={loading || cases.current_page <= 1} onClick={() => visit({ page: cases.current_page - 1 })}>{t("Previous")}</Button>
                    <span>{t("Page :page of :pages", { page: cases.current_page, pages: cases.last_page })}</span>
                    <Button variant="outline" disabled={loading || cases.current_page >= cases.last_page} onClick={() => visit({ page: cases.current_page + 1 })}>{t("Next")}</Button>
                </div>
            )}
            {editor && <CaseForm row={editor === "new" ? null : editor} base={base} dentists={dentists} laboratories={laboratories} locales={locales} teeth={teeth} abilities={abilities} close={() => setEditor(null)} />}
            {remaking && <RemakeForm row={remaking} base={base} notes={abilities.notes} close={() => setRemaking(null)} />}
            {cancelling && <CancelForm row={cancelling} base={base} close={() => setCancelling(null)} />}
        </div>
    );
}

function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
    return (
        <label className="block space-y-1 text-sm">
            <span>{label}</span>
            {children}
            <InputError message={error} />
        </label>
    );
}

function TeethChooser({ teeth, chosen, locked, change, error }: { teeth: Tooth[]; chosen: number[]; locked: (id: number) => boolean; change: (ids: number[]) => void; error?: string }) {
    const { t } = useTrans();
    const picked = teeth.filter((tooth) => chosen.includes(tooth.id)).map((tooth) => tooth.code);

    return (
        <fieldset className="space-y-2 text-sm">
            <legend>{t("Teeth")}</legend>
            <p className="text-xs text-muted-foreground">{picked.length ? <bdi dir="ltr">{picked.join(", ")}</bdi> : t("No teeth chosen.")}</p>
            {([["permanent", "Permanent"], ["primary", "Primary"]] as const).map(([dentition, label]) => (
                <div key={dentition}>
                    <p className="text-xs font-medium">{t(label)}</p>
                    <div className="flex flex-wrap gap-1" dir="ltr">
                        {teeth.filter((tooth) => tooth.dentition === dentition).map((tooth) => (
                            <label key={tooth.id} title={tooth.name} className="flex items-center gap-1 rounded-md border px-2 py-1 text-xs has-checked:bg-muted has-disabled:opacity-60">
                                <input
                                    type="checkbox"
                                    name="tooth_ids"
                                    value={tooth.id}
                                    checked={chosen.includes(tooth.id)}
                                    disabled={locked(tooth.id)}
                                    onChange={(e) => change(e.target.checked ? [...chosen, tooth.id] : chosen.filter((id) => id !== tooth.id))}
                                />
                                {tooth.code}
                            </label>
                        ))}
                    </div>
                </div>
            ))}
            <InputError message={error} />
        </fieldset>
    );
}

function CaseForm({ row, base, dentists, laboratories, locales, teeth, abilities, close }: { row: Case | null; base: string; teeth: Tooth[]; close: () => void } & Pick<Props, "dentists" | "laboratories" | "locales" | "abilities">) {
    const { t, direction } = useTrans();
    const form = useForm({
        patient_id: row ? String(row.patient_id) : "",
        case_no: row?.case_no ?? "",
        dentist_id: row ? String(row.dentist_id) : "",
        laboratory_id: row ? String(row.laboratory_id) : "",
        plan_item_id: row?.plan_item_id ? String(row.plan_item_id) : "",
        work_type: row?.work_type ?? "",
        material_specification: row?.material_specification ?? "",
        shade_code: row?.shade_code ?? "",
        authored_locale_code: row?.authored_locale_code ?? "",
        expected_back_at: row?.expected_back_at ?? "",
        notes: row?.notes ?? "",
        tooth_ids: row?.tooth_ids ?? ([] as number[]),
    });
    // Once sent, the instructions stay as they were; only the expected date and notes change.
    const frozen = row !== null && row.status !== "ordered";
    const [search, setSearch] = useState("");
    const [term, setTerm] = useState("");
    const [choices, setChoices] = useState<Options>({ patients: [], plan_items: [] });
    const [state, setState] = useState<"loading" | "ready" | "failed">("loading");
    const patient = form.data.patient_id;
    // A new search replaces the list, so an earlier pick is cleared rather than left hidden.
    const find = () => {
        form.setData((data) => ({ ...data, patient_id: "", plan_item_id: "" }));
        setTerm(search);
    };

    useEffect(() => {
        if (frozen) return;
        const abort = new AbortController();
        setState("loading");
        fetch(`${base}/options?${new URLSearchParams({ q: term, ...(patient ? { patient_id: patient } : {}) })}`, {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
            signal: abort.signal,
        })
            .then((response) => (response.ok ? (response.json() as Promise<Options>) : Promise.reject(new Error())))
            .then((data) => {
                setChoices(data);
                setState("ready");
            })
            .catch(() => {
                if (!abort.signal.aborted) setState("failed");
            });
        return () => abort.abort();
    }, [base, term, patient, frozen]);

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        form.transform((data) => {
            const { patient_id, case_no, plan_item_id, notes, tooth_ids, ...rest } = data;
            const optional = {
                ...(abilities.notes ? { notes } : {}),
                ...(abilities.planItems ? { plan_item_id } : {}),
                ...(abilities.addTeeth || abilities.removeTeeth ? { tooth_ids } : {}),
            };
            if (!row) return { patient_id, case_no, ...rest, ...optional };
            if (frozen) return { expected_back_at: data.expected_back_at, ...(abilities.notes ? { notes } : {}) };
            return { ...rest, ...optional };
        });
        if (row) form.put(`${base}/${row.id}`, options);
        else form.post(base, options);
    }

    const set = (field: keyof typeof form.data) => (event: { target: { value: string } }) => form.setData(field, event.target.value);
    const errors = form.errors as Record<string, string | undefined>;
    const patients = choices.patients;

    return (
        <Dialog open onOpenChange={(open) => { if (!open && !form.processing) close(); }}>
            <DialogContent dir={direction} className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{row ? t("Edit case") : t("Create case")}</DialogTitle>
                    <DialogDescription>{frozen ? t("This case has been sent. Only the expected date and notes can change.") : t("Work sent to dental laboratories.")}</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <InputError message={errors.status} />
                    {!frozen && state === "loading" && <p role="status" className="text-sm">{t("Loading…")}</p>}
                    {!frozen && state === "failed" && <p role="alert" className="text-sm text-destructive">{t("The choices could not be loaded.")}</p>}
                    {!row && (
                        <>
                            <div className="flex gap-2">
                                <Input type="search" dir="auto" maxLength={80} value={search} aria-label={t("Search patients")} placeholder={t("Search patients")}
                                    onChange={(e) => setSearch(e.target.value)}
                                    onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); find(); } }} />
                                <Button type="button" variant="outline" onClick={find}>{t("Search")}</Button>
                            </div>
                            <Field label={t("Patient")} error={errors.patient_id}>
                                <select name="patient_id" className={`w-full ${selectClass}`} required value={patient} onChange={(e) => form.setData((data) => ({ ...data, patient_id: e.target.value, plan_item_id: "" }))}>
                                    <option value="">{state === "ready" && !patients.length ? t("No matching patients.") : t("Choose a patient")}</option>
                                    {patients.map((entry) => <option key={entry.id} value={entry.id}>{entry.name} ({entry.patient_no})</option>)}
                                </select>
                            </Field>
                            <Field label={t("Case number")} error={errors.case_no}>
                                <Input name="case_no" dir="ltr" maxLength={40} required value={form.data.case_no} onChange={set("case_no")} />
                            </Field>
                        </>
                    )}
                    {!frozen && (
                        <>
                            <Field label={t("Dentist")} error={errors.dentist_id}>
                                <select name="dentist_id" className={`w-full ${selectClass}`} required value={form.data.dentist_id} onChange={set("dentist_id")}>
                                    <option value="">{t("Choose a dentist")}</option>
                                    {dentists.filter((entry) => entry.selectable || entry.id === row?.dentist_id).map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
                                </select>
                            </Field>
                            <Field label={t("Laboratory")} error={errors.laboratory_id}>
                                <select name="laboratory_id" className={`w-full ${selectClass}`} required value={form.data.laboratory_id} onChange={set("laboratory_id")}>
                                    <option value="">{t("Choose a laboratory")}</option>
                                    {laboratories.filter((entry) => entry.selectable || entry.id === row?.laboratory_id).map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
                                </select>
                            </Field>
                            {abilities.planItems && (
                                <Field label={t("Treatment plan item (optional)")} error={errors.plan_item_id}>
                                    <select name="plan_item_id" className={`w-full ${selectClass}`} value={form.data.plan_item_id} onChange={set("plan_item_id")}>
                                        <option value="">{t("None")}</option>
                                        {row?.plan_item_id && !choices.plan_items.some((item) => item.id === row.plan_item_id) && <option value={row.plan_item_id}>#{row.plan_item_id}</option>}
                                        {choices.plan_items.map((item) => <option key={item.id} value={item.id}>{item.name} (#{item.id})</option>)}
                                    </select>
                                </Field>
                            )}
                            <Field label={t("Work type")} error={errors.work_type}>
                                <Input name="work_type" dir="auto" maxLength={40} required value={form.data.work_type} onChange={set("work_type")} />
                            </Field>
                            <Field label={t("Material specification")} error={errors.material_specification}>
                                <textarea name="material_specification" dir="auto" rows={3} maxLength={2000} className={textClass} value={form.data.material_specification} onChange={set("material_specification")} />
                            </Field>
                            <Field label={t("Language of the specification")} error={errors.authored_locale_code}>
                                <select name="authored_locale_code" className={`w-full ${selectClass}`} value={form.data.authored_locale_code} onChange={set("authored_locale_code")}>
                                    <option value="">{t("Not stated")}</option>
                                    {locales.map((locale) => <option key={locale.code} value={locale.code}>{locale.name}</option>)}
                                </select>
                            </Field>
                            <Field label={t("Shade code")} error={errors.shade_code}>
                                <Input name="shade_code" dir="ltr" maxLength={40} value={form.data.shade_code} onChange={set("shade_code")} />
                            </Field>
                        </>
                    )}
                    {abilities.teeth && (
                        <TeethChooser
                            teeth={teeth}
                            chosen={form.data.tooth_ids}
                            // A saved tooth needs the remove permission to untick; any other needs add.
                            locked={(id) => frozen || !(row?.tooth_ids?.includes(id) ? abilities.removeTeeth : abilities.addTeeth)}
                            change={(ids) => form.setData("tooth_ids", ids)}
                            error={errors.tooth_ids ?? Object.entries(errors).find(([key]) => key.startsWith("tooth_ids."))?.[1]}
                        />
                    )}
                    <Field label={t("Expected back")} error={errors.expected_back_at}>
                        <Input name="expected_back_at" type="datetime-local" dir="ltr" value={form.data.expected_back_at} onChange={set("expected_back_at")} />
                    </Field>
                    {abilities.notes && (
                        <Field label={t("Notes")} error={errors.notes}>
                            <textarea name="notes" dir="auto" rows={3} maxLength={2000} className={textClass} value={form.data.notes} onChange={set("notes")} />
                        </Field>
                    )}
                    <DialogFooter>
                        <Button type="button" variant="outline" disabled={form.processing} onClick={close}>{t("Cancel")}</Button>
                        <Button disabled={form.processing}>{t("Save")}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function NoteField({ value, error, change }: { value: string; error?: string; change: (value: string) => void }) {
    const { t } = useTrans();
    return (
        <Field label={t("Note for the history (optional)")} error={error}>
            <textarea name="note" dir="auto" rows={3} maxLength={500} className={textClass} value={value} onChange={(e) => change(e.target.value)} />
        </Field>
    );
}

function CancelForm({ row, base, close }: { row: Case; base: string; close: () => void }) {
    const { t, direction } = useTrans();
    const form = useForm({ note: "" });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <Dialog open onOpenChange={(open) => { if (!open && !form.processing) close(); }}>
            <DialogContent dir={direction}>
                <DialogHeader>
                    <DialogTitle>{t("Cancel case")}</DialogTitle>
                    <DialogDescription>{t(":action — :name?", { action: t("Cancel case"), name: row.case_no })}</DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.patch(`${base}/${row.id}/cancel`, { preserveScroll: true, onSuccess: close });
                    }}
                >
                    <InputError message={errors.status} />
                    <NoteField value={form.data.note} error={errors.note} change={(value) => form.setData("note", value)} />
                    <DialogFooter>
                        <Button type="button" variant="outline" disabled={form.processing} onClick={close}>{t("Keep case")}</Button>
                        <Button disabled={form.processing}>{t("Cancel case")}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RemakeForm({ row, base, notes, close }: { row: Case; base: string; notes: boolean; close: () => void }) {
    const { t, direction } = useTrans();
    const form = useForm({ case_no: "", note: "" });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <Dialog open onOpenChange={(open) => { if (!open && !form.processing) close(); }}>
            <DialogContent dir={direction}>
                <DialogHeader>
                    <DialogTitle>{t("Request remake")}</DialogTitle>
                    <DialogDescription>{t("Case :case is closed as a remake and a new order is created with the same instructions.", { case: row.case_no })}</DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(`${base}/${row.id}/remake`, { preserveScroll: true, onSuccess: close });
                    }}
                >
                    <InputError message={errors.status ?? errors.patient_id} />
                    <Field label={t("New case number")} error={errors.case_no}>
                        <Input name="case_no" dir="ltr" maxLength={40} required value={form.data.case_no} onChange={(e) => form.setData("case_no", e.target.value)} />
                    </Field>
                    {notes && <NoteField value={form.data.note} error={errors.note} change={(value) => form.setData("note", value)} />}
                    <DialogFooter>
                        <Button type="button" variant="outline" disabled={form.processing} onClick={close}>{t("Cancel")}</Button>
                        <Button disabled={form.processing}>{t("Request remake")}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
