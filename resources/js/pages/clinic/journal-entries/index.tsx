import { Head, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useTrans } from "@/lib/i18n";
import type { Paginated } from "@/types/currency";

type Entry = { id: number; legal_entity_id: number; branch_id: number | null; journal_no: string; accounting_date: string; currency_code: string; description: string | null; status: string; can_update: boolean; can_post: boolean; can_reverse: boolean; can_lines?: boolean };
type Entity = { id: number; legal_name: string; registration_status: string };
type Branch = { id: number; name: string; legal_entity_id: number | null; currency_code: string };
type Filters = { q: string; entity: number; branch: string; status: string; sort: "journal_no" | "accounting_date"; dir: "asc" | "desc" };
type Scope = { branches: number[]; whole: boolean };
type Access = { create: Scope; update: Scope; viewWhole: boolean };

const statusLabels: Record<string, string> = { draft: "Draft", posted: "Posted", reversed: "Reversed" };
const selectClass = "h-9 rounded-md border bg-background px-3 text-sm";

export default function JournalEntries({ clinic, entries, entities, branches, currencies, defaultCurrency, filters, access }: { clinic: { id: number; name: string }; entries: Paginated<Entry>; entities: Entity[]; branches: Branch[]; currencies: string[]; defaultCurrency: string | null; filters: Filters; access: Access }) {
    const { t, direction } = useTrans();
    const [editing, setEditing] = useState<Entry | null>(null);
    const [voiding, setVoiding] = useState<Entry | null>(null);
    const [reversalDate, setReversalDate] = useState("");
    const [reason, setReason] = useState("");
    const [loading, setLoading] = useState(false);
    const [actionError, setActionError] = useState("");
    const canCreate = access.create.whole || access.create.branches.length > 0;
    const registered = entities.filter((row) => row.registration_status === "registered");
    const blank = () => {
        const branch = access.create.whole ? undefined : branches.find((row) => access.create.branches.includes(row.id));
        return { legal_entity_id: branch?.legal_entity_id ?? (registered.length === 1 ? registered[0].id : 0), branch_id: branch?.id ?? (null as number | null), accounting_date: "", currency_code: branch?.currency_code ?? defaultCurrency ?? "", description: "" };
    };
    const form = useForm(blank());
    const base = `/clinic/${clinic.id}/journal-entries`;
    const visit = (changes: Partial<Filters>) => router.get(base, { ...filters, ...changes }, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    const openEditor = (entry?: Entry) => {
        setEditing(entry ?? null);
        setVoiding(null);
        setActionError("");
        form.setData(entry ? { legal_entity_id: entry.legal_entity_id, branch_id: entry.branch_id, accounting_date: entry.accounting_date, currency_code: entry.currency_code, description: entry.description ?? "" } : blank());
        form.clearErrors();
    };
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setActionError("");
        const options = { preserveScroll: true, onSuccess: () => openEditor(), onError: (errors: Record<string, string>) => setActionError(errors.entry ?? "") };
        if (editing) form.put(`${base}/${editing.id}`, options);
        else form.post(base, options);
    };
    const act = (entry: Entry, move: "void" | "post" | "reverse", data: Record<string, string> = {}) => {
        router.post(`${base}/${entry.id}/${move}`, data, {
            preserveScroll: true,
            onStart: () => { setActionError(""); setLoading(true); },
            onFinish: () => setLoading(false),
            onSuccess: () => { setVoiding(null); setReason(""); setReversalDate(""); },
            onError: (errors: Record<string, string>) => setActionError(Object.values(errors)[0] ?? ""),
        });
    };

    // A draft is voided; a posted entry is reversed by a new entry, which also needs a date.
    const reversing = voiding?.status === "posted";
    const askReason = (entry: Entry) => { openEditor(); setVoiding(entry); setReason(""); setReversalDate(""); };

    const entityName = (id: number) => entities.find((row) => row.id === id)?.legal_name ?? `#${id}`;
    const branchName = (id: number | null) => (id === null ? t("No branch") : (branches.find((row) => row.id === id)?.name ?? `#${id}`));
    const scope = editing ? access.update : access.create;
    const entityOptions = entities.filter((row) => row.registration_status === "registered" || row.id === editing?.legal_entity_id);
    const formBranches = branches.filter((row) => row.legal_entity_id === form.data.legal_entity_id && scope.branches.includes(row.id));
    const currencyOptions = editing && !currencies.includes(editing.currency_code) ? [editing.currency_code, ...currencies] : currencies;
    const sortable = (field: Filters["sort"], label: string) => (
        <th className="p-2 text-start" aria-sort={filters.sort === field ? (filters.dir === "asc" ? "ascending" : "descending") : undefined}>
            <button type="button" onClick={() => visit({ sort: field, dir: filters.sort === field && filters.dir === "asc" ? "desc" : "asc" })}>{t(label)}</button>
        </th>
    );

    return (
        <div dir={direction} aria-busy={loading} className="module-index space-y-5">
            <Head title={t("Journal entries")} />
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Heading title={t("Journal entries")} description={clinic.name} />
                {canCreate && <Button onClick={() => openEditor()}>{t("Add journal entry")}</Button>}
            </div>
            <form className="flex flex-wrap gap-2" onSubmit={(event) => { event.preventDefault(); const q = new FormData(event.currentTarget).get("q"); visit({ q: typeof q === "string" ? q : "" }); }}>
                <Input name="q" type="search" dir="auto" defaultValue={filters.q} aria-label={t("Search by number or description")} placeholder={t("Search by number or description")} />
                <Button type="submit" variant="outline">{t("Search")}</Button>
                <select className={selectClass} value={filters.entity} aria-label={t("Legal entity")} onChange={(event) => visit({ entity: Number(event.target.value) })}>
                    <option value={0}>{t("All legal entities")}</option>
                    {entities.map((entity) => <option key={entity.id} value={entity.id}>{entity.legal_name}</option>)}
                </select>
                <select className={selectClass} value={filters.branch} aria-label={t("Branch")} onChange={(event) => visit({ branch: event.target.value })}>
                    <option value="all">{t("All branches")}</option>
                    {access.viewWhole && <option value="none">{t("No branch")}</option>}
                    {branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
                </select>
                <select className={selectClass} value={filters.status} aria-label={t("Status")} onChange={(event) => visit({ status: event.target.value })}>
                    <option value="all">{t("All")}</option>
                    {Object.entries(statusLabels).map(([value, label]) => <option key={value} value={value}>{t(label)}</option>)}
                </select>
            </form>
            {loading && <p role="status">{t("Loading…")}</p>}
            <InputError message={actionError} />
            {entries.data.length === 0 ? (
                <p role="status" className="text-sm text-muted-foreground">{t("No journal entries found.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr>
                                {sortable("journal_no", "Number")}
                                {sortable("accounting_date", "Date")}
                                <th className="p-2 text-start">{t("Legal entity")}</th>
                                <th className="p-2 text-start">{t("Description")}</th>
                                <th className="p-2 text-start">{t("Status")}</th>
                                <th className="p-2 text-start">{t("Actions")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {entries.data.map((entry) => (
                                <tr key={entry.id} className="border-t align-top">
                                    <td className="p-2"><bdi dir="ltr" className="whitespace-nowrap">{entry.journal_no}</bdi></td>
                                    <td className="p-2">
                                        <bdi dir="ltr" className="whitespace-nowrap">{entry.accounting_date}</bdi>
                                        <div className="text-muted-foreground"><bdi dir="ltr">{entry.currency_code}</bdi></div>
                                    </td>
                                    <td className="p-2">
                                        <bdi>{entityName(entry.legal_entity_id)}</bdi>
                                        <div className="text-muted-foreground"><bdi>{branchName(entry.branch_id)}</bdi></div>
                                    </td>
                                    <td className="p-2"><bdi>{entry.description}</bdi></td>
                                    <td className="p-2">{t(statusLabels[entry.status])}</td>
                                    <td className="p-2">
                                        <div className="flex flex-wrap gap-2">
                                            {entry.can_lines && <Button size="sm" variant="outline" onClick={() => router.get(`${base}/${entry.id}/lines`)}>{t("Lines")}</Button>}
                                            {entry.status === "draft" && entry.can_update && <Button size="sm" variant="outline" onClick={() => openEditor(entry)}>{t("Edit")}</Button>}
                                            {entry.status === "draft" && entry.can_post && <Button size="sm" disabled={loading} onClick={() => act(entry, "post")}>{t("Post")}</Button>}
                                            {entry.status === "draft" && entry.can_reverse && <Button size="sm" variant="ghost" onClick={() => askReason(entry)}>{t("Void")}</Button>}
                                            {entry.status === "posted" && entry.can_reverse && <Button size="sm" variant="outline" disabled={loading} onClick={() => askReason(entry)}>{t("Reverse")}</Button>}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {(entries.prev_page_url || entries.next_page_url) && (
                <nav aria-label={t("Pagination")} className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" disabled={!entries.prev_page_url} onClick={() => entries.prev_page_url && router.get(entries.prev_page_url, {}, { preserveScroll: true })}>{t("Previous")}</Button>
                    <span className="self-center text-sm" dir="ltr">{entries.current_page} / {entries.last_page}</span>
                    <Button size="sm" variant="outline" disabled={!entries.next_page_url} onClick={() => entries.next_page_url && router.get(entries.next_page_url, {}, { preserveScroll: true })}>{t("Next")}</Button>
                </nav>
            )}
            {voiding && (
                <form className="space-y-3 rounded-lg border p-4" onSubmit={(event) => { event.preventDefault(); if (reversing) act(voiding, "reverse", { reason, accounting_date: reversalDate }); else act(voiding, "void", { reason }); }}>
                    <h2 className="font-semibold">{t(reversing ? "Reverse" : "Void")} <bdi dir="ltr">{voiding.journal_no}</bdi></h2>
                    {reversing && (
                        <label className="block space-y-1 text-sm">
                            {t("Date")}
                            <Input name="reversal_date" type="date" dir="ltr" required value={reversalDate} onChange={(event) => setReversalDate(event.target.value)} />
                        </label>
                    )}
                    <label className="block space-y-1 text-sm">
                        {t("Reason")}
                        <Input name="reason" dir="auto" required maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} />
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={loading}>{t(reversing ? "Reverse" : "Void")}</Button>
                        <Button type="button" variant="outline" onClick={() => setVoiding(null)}>{t("Cancel")}</Button>
                    </div>
                </form>
            )}
            {!voiding && (editing || canCreate) && (
                <form onSubmit={save} className="space-y-3 rounded-lg border p-4">
                    <h2 className="font-semibold">{editing ? <>{t("Edit journal entry")} <bdi dir="ltr">{editing.journal_no}</bdi></> : t("Add journal entry")}</h2>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="block space-y-1 text-sm">
                            {t("Legal entity")}
                            <select name="legal_entity_id" className={`w-full ${selectClass}`} required value={form.data.legal_entity_id || ""} onChange={(event) => form.setData({ ...form.data, legal_entity_id: Number(event.target.value), branch_id: null })}>
                                <option value="">{t("Select a legal entity")}</option>
                                {entityOptions.map((entity) => <option key={entity.id} value={entity.id}>{entity.legal_name}</option>)}
                            </select>
                            <InputError message={form.errors.legal_entity_id} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Branch")}
                            <select name="branch_id" className={`w-full ${selectClass}`} required={!scope.whole} value={form.data.branch_id ?? ""} onChange={(event) => {
                                const branch = formBranches.find((row) => row.id === Number(event.target.value));
                                form.setData({ ...form.data, branch_id: branch?.id ?? null, currency_code: editing ? form.data.currency_code : (branch?.currency_code ?? defaultCurrency ?? "") });
                            }}>
                                <option value="">{scope.whole ? t("No branch") : t("Select a branch")}</option>
                                {formBranches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
                            </select>
                            <InputError message={form.errors.branch_id} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Date")}
                            <Input name="accounting_date" type="date" dir="ltr" required value={form.data.accounting_date} onChange={(event) => form.setData("accounting_date", event.target.value)} />
                            <InputError message={form.errors.accounting_date} />
                        </label>
                        <label className="block space-y-1 text-sm">
                            {t("Currency")}
                            <select name="currency_code" dir="ltr" className={`w-full ${selectClass}`} required value={form.data.currency_code} onChange={(event) => form.setData("currency_code", event.target.value)}>
                                {currencyOptions.map((code) => <option key={code} value={code}>{code}</option>)}
                            </select>
                            <InputError message={form.errors.currency_code} />
                        </label>
                    </div>
                    <label className="block space-y-1 text-sm">
                        {t("Description")}
                        <Input name="description" dir="auto" maxLength={1000} value={form.data.description} onChange={(event) => form.setData("description", event.target.value)} />
                        <InputError message={form.errors.description} />
                    </label>
                    <div className="flex gap-2">
                        <Button disabled={form.processing}>{t("Save")}</Button>
                        {editing && <Button type="button" variant="outline" onClick={() => openEditor()}>{t("Cancel")}</Button>}
                    </div>
                </form>
            )}
        </div>
    );
}
